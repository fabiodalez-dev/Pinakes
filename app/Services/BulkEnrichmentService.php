<?php
declare(strict_types=1);

namespace App\Services;

use mysqli;
use App\Support\SecureLogger;
use App\Support\ScrapingService;

/**
 * Service for bulk ISBN enrichment of books.
 *
 * Finds books that have an ISBN/EAN but are missing cover images or descriptions,
 * then uses the scraping infrastructure to fill in the gaps.
 */
class BulkEnrichmentService
{
    private mysqli $db;

    // Only these constants can contribute column names to SQL.
    public const TARGETS = [
        'standard' => '',
        'image' => 'copertina_url',
        'description' => 'descrizione',
        'publisher' => 'editore_id',
        'pages' => 'numero_pagine',
        'year' => 'anno_pubblicazione',
        'language' => 'lingua',
        'keywords' => 'parole_chiave',
        'series' => 'collana',
    ];

    private function condition(string $target): string
    {
        $column = self::TARGETS[$target];
        return match ($target) {
            'standard' => "(copertina_url IS NULL OR copertina_url = '' OR descrizione IS NULL OR descrizione = '')",
            'pages', 'year', 'publisher' => "($column IS NULL OR $column = 0)",
            default => "($column IS NULL OR $column = '')",
        };
    }

    /** @return array<string,int> */
    public function pendingCounts(): array
    {
        $parts = [];
        foreach (array_keys(self::TARGETS) as $target) {
            $parts[] = 'COUNT(CASE WHEN ' . $this->condition($target) . ' THEN 1 END) AS `' . $target . '`';
        }
        $result = $this->db->query('SELECT ' . implode(', ', $parts) . " FROM libri
            WHERE deleted_at IS NULL AND (NULLIF(TRIM(isbn13), '') IS NOT NULL
            OR NULLIF(TRIM(isbn10), '') IS NOT NULL OR NULLIF(TRIM(ean), '') IS NOT NULL)");
        return array_map('intval', $result->fetch_assoc() ?? []);
    }

    private function cursorKey(): string
    {
        return $this->target === 'standard' ? 'cursor' : 'cursor_' . $this->target;
    }

    /** @var (callable(string): string)|null remote cover URL -> stored local path */
    private $coverDownloader;

    /** @var (callable(string): array<string,mixed>)|null ISBN -> scraped data */
    private $scraper;

    /**
     * @param (callable(string): string)|null $coverDownloader Downloads a remote
     *        cover and returns the local path to store (throws on failure).
     *        Null = the application's own downloader (CoverController).
     * @param (callable(string): array<string,mixed>)|null $scraper Scrapes an
     *        ISBN (tests). Null = ScrapingService, or the E2E stub when enabled.
     */
    public function __construct(mysqli $db, ?callable $coverDownloader = null, ?callable $scraper = null, private readonly string $target = 'standard')
    {
        if (!isset(self::TARGETS[$target])) {
            throw new \InvalidArgumentException('Invalid enrichment field');
        }
        $this->db = $db;
        $this->coverDownloader = $coverDownloader;
        $this->scraper = $scraper;
    }

    /**
     * Remove a cover file this enrichment attempt downloaded and then could
     * not save (the transaction rolled back): nothing points at it. Only a
     * file under /uploads/copertine/, by its base name. Never called after a
     * commit, when the row references the file.
     */
    private function discardDownloadedCover(?string $fileUrl): void
    {
        if ($fileUrl === null || !str_starts_with($fileUrl, '/uploads/copertine/')) {
            return;
        }
        $name = basename($fileUrl);
        if ($name === '' || $name === '.' || $name === '..') {
            return;
        }
        $path = dirname(__DIR__, 2) . '/public/uploads/copertine/' . $name;
        if (is_file($path) && !@unlink($path)) {
            SecureLogger::warning('[BulkEnrichment] Could not remove an unused cover file', ['file' => $name]);
        }
    }

    /**
     * The value to store for a scraped cover: the path of the downloaded
     * local file, or null when it could not be fetched. A remote URL is never
     * stored — it would hot-link a third party from every catalogue page and
     * break the day that host changes — exactly like the CSV import and the
     * book form, which download too.
     */
    private function localCover(string $remoteUrl): ?string
    {
        $download = $this->coverDownloader;
        if ($download === null) {
            if ($this->isE2eScraperStub()) {
                // The stub's cover URL is not a real file: keep the network-free
                // E2E seam (see e2eScraperStub()) and store it as it is.
                return $remoteUrl;
            }
            $download = static function (string $url): string {
                $cover = (new \App\Controllers\CoverController())->downloadFromUrl($url);
                return $cover['file_url'];
            };
        }
        try {
            $local = $download($remoteUrl);
            return $local !== '' ? $local : null;
        } catch (\Throwable $e) {
            SecureLogger::warning('[BulkEnrichment] Cover download failed', ['error' => $e->getMessage()]);
            return null;
        }
    }

    /**
     * Where the previous batch stopped: the id of the last book it tried.
     * Kept in system_settings so the walk continues across cron runs, admin
     * clicks and Mobile API calls; 0 when never run (or on a pre-settings DB).
     */
    private function readCursor(): int
    {
        try {
            $stmt = $this->db->prepare(
                "SELECT setting_value FROM system_settings WHERE category = 'bulk_enrich' AND setting_key = ? LIMIT 1"
            );
            $key = $this->cursorKey();
            $stmt->bind_param('s', $key);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            return max(0, (int) ($row['setting_value'] ?? 0));
        } catch (\Throwable $e) {
            return 0;
        }
    }

    private function writeCursor(int $bookId): void
    {
        try {
            $value = (string) $bookId;
            $stmt = $this->db->prepare("
                INSERT INTO system_settings (category, setting_key, setting_value)
                VALUES ('bulk_enrich', ?, ?)
                ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)
            ");
            $key = $this->cursorKey();
            $stmt->bind_param('ss', $key, $value);
            $stmt->execute();
            $stmt->close();
        } catch (\Throwable $e) {
            // Losing the position only means the next batch starts earlier.
            SecureLogger::warning('[BulkEnrichment] Could not store the batch cursor', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Whether the deterministic E2E scraper stub is active.
     *
     * Gated by the PINAKES_E2E_SCRAPER_STUB env flag, read from $_ENV (where
     * vlucas/phpdotenv loads .env) with a getenv() fallback — the same pattern
     * RateLimitMiddleware uses for PINAKES_E2E_BYPASS_RATE_LIMIT. The flag is
     * NEVER set in a production .env; absent/empty/any-other-value disables it,
     * so production always performs real scraping. Only '1'/'true' enables it.
     */
    private function isE2eScraperStub(): bool
    {
        $flag = $_ENV['PINAKES_E2E_SCRAPER_STUB']
            ?? getenv('PINAKES_E2E_SCRAPER_STUB')
            ?: '';
        return $flag === '1' || strtolower((string) $flag) === 'true';
    }

    /**
     * Deterministic, network-free scraped-data fixture for E2E runs.
     *
     * Returns only title + cover + description so enrichBook touches exactly the
     * two fields the bulk-enrich tests assert on, and never fabricates
     * publishers/authors/years (which would create junk rows and defeat the
     * no-overwrite / field-preservation assertions). The reserved "not found"
     * ISBN 9999999999999 returns an empty array, so enrichBook reports
     * status='not_found' deterministically.
     *
     * @return array<string,string>
     */
    private function e2eScraperStub(string $isbn): array
    {
        if ($isbn === '9999999999999') {
            return [];
        }
        return [
            'title'       => 'E2E Stub Title ' . $isbn,
            'image'       => 'https://example.test/cover-' . $isbn . '.jpg',
            'description' => 'E2E deterministic description for ' . $isbn . '.',
        ];
    }

    /**
     * Get statistics about books eligible for enrichment.
     *
     * @return array{total_with_isbn: int, missing_cover: int, missing_description: int, pending: int}
     */
    public function getStats(): array
    {
        $totalWithIsbn = 0;
        $missingCover = 0;
        $missingDescription = 0;
        $pending = 0;

        // Note: identifier columns are checked via NULLIF(TRIM(col), '')
        // because legacy imports sometimes wrote empty strings rather than
        // NULL. Without NULLIF, an isbn13='' would count as "has ISBN" here
        // and then $book['isbn13'] ?? would pick '' over a populated isbn10.
        $hasIdentifier = '(NULLIF(TRIM(isbn13), \'\') IS NOT NULL'
                       . ' OR NULLIF(TRIM(isbn10), \'\') IS NOT NULL'
                       . ' OR NULLIF(TRIM(ean), \'\') IS NOT NULL)';

        // Total books with at least one ISBN identifier
        $result = $this->db->query("
            SELECT COUNT(*) AS cnt FROM libri
            WHERE {$hasIdentifier}
              AND deleted_at IS NULL
        ");
        if ($result) {
            $totalWithIsbn = (int) ($result->fetch_assoc()['cnt'] ?? 0);
            $result->free();
        }

        // Books missing cover
        $result = $this->db->query("
            SELECT COUNT(*) AS cnt FROM libri
            WHERE {$hasIdentifier}
              AND deleted_at IS NULL
              AND (copertina_url IS NULL OR copertina_url = '')
        ");
        if ($result) {
            $missingCover = (int) ($result->fetch_assoc()['cnt'] ?? 0);
            $result->free();
        }

        // Books missing description
        $result = $this->db->query("
            SELECT COUNT(*) AS cnt FROM libri
            WHERE {$hasIdentifier}
              AND deleted_at IS NULL
              AND (descrizione IS NULL OR descrizione = '')
        ");
        if ($result) {
            $missingDescription = (int) ($result->fetch_assoc()['cnt'] ?? 0);
            $result->free();
        }

        // Books pending enrichment (missing cover OR description)
        $result = $this->db->query("
            SELECT COUNT(*) AS cnt FROM libri
            WHERE {$hasIdentifier}
              AND deleted_at IS NULL
              AND {$this->condition($this->target)}
        ");
        if ($result) {
            $pending = (int) ($result->fetch_assoc()['cnt'] ?? 0);
            $result->free();
        }

        return [
            'total_with_isbn' => $totalWithIsbn,
            'missing_cover' => $missingCover,
            'missing_description' => $missingDescription,
            'pending' => $pending,
        ];
    }

    /**
     * Find books that need enrichment.
     *
     * Priority for ISBN selection: isbn13 > isbn10 > ean.
     *
     * @param int|null $limit Maximum number of books to return (default 20)
     * @return array<int, array{id: int, isbn: string}>
     */
    public function findPending(?int $limit = 20): array
    {
        $limitVal = max(1, $limit ?? 20);
        $cursor = $this->readCursor();

        // Books the sources do not know never leave the pending set. Always
        // taking the lowest ids would hand every batch the same unfindable
        // books and starve the rest of the catalogue: start after the last
        // book the previous batch tried, and wrap around at the end.
        $books = $this->pendingSlice('id > ?', $cursor, $limitVal);
        if (count($books) < $limitVal && $cursor > 0) {
            $books = array_merge($books, $this->pendingSlice('id <= ?', $cursor, $limitVal - count($books)));
        }

        return $books;
    }

    /**
     * @return array<int, array{id: int, isbn: string}>
     */
    private function pendingSlice(string $idCondition, int $cursor, int $limit): array
    {
        $stmt = $this->db->prepare("
            SELECT id, isbn13, isbn10, ean
            FROM libri
            WHERE (NULLIF(TRIM(isbn13), '') IS NOT NULL
                   OR NULLIF(TRIM(isbn10), '') IS NOT NULL
                   OR NULLIF(TRIM(ean), '') IS NOT NULL)
              AND deleted_at IS NULL
              AND {$this->condition($this->target)}
              AND {$idCondition}
            ORDER BY id ASC
            LIMIT ?
        ");
        if ($stmt === false) {
            SecureLogger::error('[BulkEnrichment] Failed to prepare findPending query', [
                'error' => $this->db->error,
            ]);
            return [];
        }

        $stmt->bind_param('ii', $cursor, $limit);
        $stmt->execute();
        $result = $stmt->get_result();

        $books = [];
        while ($row = $result->fetch_assoc()) {
            // Priority: isbn13 > isbn10 > ean, treating empty/whitespace as
            // missing (so a blank isbn13 doesn't win over a populated isbn10).
            $isbn = $this->firstNonEmpty([$row['isbn13'] ?? null, $row['isbn10'] ?? null, $row['ean'] ?? null]);
            if ($isbn !== '') {
                $books[] = [
                    'id' => (int) $row['id'],
                    'isbn' => $isbn,
                ];
            }
        }

        $stmt->close();

        return $books;
    }

    /**
     * Return the first value in the list that is not null and not
     * whitespace-only. Empty string when nothing qualifies.
     *
     * @param array<int, string|null> $values
     */
    private function firstNonEmpty(array $values): string
    {
        foreach ($values as $v) {
            if ($v === null) {
                continue;
            }
            $trimmed = trim($v);
            if ($trimmed !== '') {
                return $trimmed;
            }
        }
        return '';
    }

    /**
     * Enrich a single book by scraping missing data.
     *
     * Only fills in fields that are currently NULL or empty — never overwrites existing data.
     *
     * @param int $bookId The book ID to enrich
     * @return array{status: string, fields_updated: list<string>, book_id: int}
     */
    public function enrichBook(int $bookId): array
    {
        $result = [
            'status' => 'error',
            'fields_updated' => [],
            'book_id' => $bookId,
        ];
        // A cover file this attempt downloaded, until the row that points at
        // it is committed: removed on every failure before that.
        $downloadedCover = null;

        try {
            // Load book from DB
            $stmt = $this->db->prepare("
                SELECT isbn13, isbn10, ean, copertina_url, descrizione,
                       editore_id, anno_pubblicazione, lingua, numero_pagine,
                       parole_chiave, collana, numero_serie
                FROM libri
                WHERE id = ? AND deleted_at IS NULL
            ");
            if ($stmt === false) {
                SecureLogger::error('[BulkEnrichment] Failed to prepare book query', [
                    'book_id' => $bookId,
                    'error' => $this->db->error,
                ]);
                return $result;
            }

            $stmt->bind_param('i', $bookId);
            $stmt->execute();
            $bookResult = $stmt->get_result();
            $book = $bookResult->fetch_assoc();
            $stmt->close();

            if ($book === null) {
                $result['status'] = 'not_found';
                return $result;
            }
            $activityBefore = \App\Support\ActivityLog::loadBookSnapshot($this->db, $bookId);

            // Determine ISBN to scrape (priority: isbn13 > isbn10 > ean).
            // Empty/whitespace values are treated as missing so a blank
            // isbn13 doesn't shadow a populated isbn10.
            $isbn = $this->firstNonEmpty([
                $book['isbn13'] ?? null,
                $book['isbn10'] ?? null,
                $book['ean'] ?? null,
            ]);
            if ($isbn === '') {
                $result['status'] = 'skipped';
                return $result;
            }

            // Check if book actually needs enrichment
            $needsCover = empty($book['copertina_url']);
            $needsDescription = empty($book['descrizione']);
            if ($this->target === 'standard'
                ? (!$needsCover && !$needsDescription)
                : !empty($book[self::TARGETS[$this->target]])) {
                $result['status'] = 'skipped';
                return $result;
            }

            // Scrape using the existing ScrapingService.
            // In the E2E test environment the scraper is replaced by a
            // deterministic, network-free stub (see self::isE2eScraperStub()):
            // real ISBN→external-API calls are slow and non-deterministic, and
            // an abandoned long request can starve PHP-FPM workers, which is the
            // exact cause of the bulk-enrich flakiness this seam removes.
            if ($this->scraper !== null) {
                $scraped = ($this->scraper)($isbn);
            } else {
                $scraped = $this->isE2eScraperStub()
                    ? $this->e2eScraperStub($isbn)
                    : ScrapingService::scrapeBookData($isbn, 3, 'BulkEnrichment');
            }

            if (empty($scraped) || empty($scraped['title'])) {
                $result['status'] = 'not_found';
                return $result;
            }

            if ($this->target !== 'standard') {
                $keys = $this->target === 'series' ? ['series', 'collana', 'numero_serie'] : [$this->target];
                $scraped = array_intersect_key($scraped, array_flip($keys));
            }

            // Build UPDATE sets for missing fields only
            $sets = [];
            $types = '';
            $values = [];
            $fieldsUpdated = [];

            // Cover image
            if ($needsCover && !empty($scraped['image'])) {
                $cover = $this->localCover((string) $scraped['image']);
                if ($cover !== null && $cover !== (string) $scraped['image']) {
                    $downloadedCover = $cover; // a new local file (not the E2E stub's URL)
                }
                if ($cover !== null) {
                    $sets[] = 'copertina_url = ?';
                    $types .= 's';
                    $values[] = $cover;
                    $fieldsUpdated[] = 'copertina_url';
                }
            }

            // Description
            if ($needsDescription && !empty($scraped['description'])) {
                $sets[] = 'descrizione = ?';
                $types .= 's';
                $values[] = $scraped['description'];
                $fieldsUpdated[] = 'descrizione';

                // Also generate plain-text description
                $plain = strip_tags($scraped['description']);
                $sets[] = 'descrizione_plain = ?';
                $types .= 's';
                $values[] = $plain;
            }

            // Publisher (editore_id) — only if currently NULL/0
            if (empty($book['editore_id']) && !empty($scraped['publisher'])) {
                $publisherId = $this->findOrCreatePublisher($scraped['publisher']);
                if ($publisherId !== null) {
                    $sets[] = 'editore_id = ?';
                    $types .= 'i';
                    $values[] = $publisherId;
                    $fieldsUpdated[] = 'editore_id';
                }
            }

            // Year
            if (empty($book['anno_pubblicazione']) && !empty($scraped['year'])) {
                $year = (int) $scraped['year'];
                if ($year > 0 && $year <= (int) date('Y') + 2) {
                    $sets[] = 'anno_pubblicazione = ?';
                    $types .= 'i';
                    $values[] = $year;
                    $fieldsUpdated[] = 'anno_pubblicazione';
                }
            }

            // Language
            if (empty($book['lingua']) && !empty($scraped['language'])) {
                $sets[] = 'lingua = ?';
                $types .= 's';
                $values[] = $scraped['language'];
                $fieldsUpdated[] = 'lingua';
            }

            // Pages
            if (empty($book['numero_pagine']) && !empty($scraped['pages'])) {
                $pages = (int) preg_replace('/[^0-9]/', '', (string) $scraped['pages']);
                if ($pages > 0) {
                    $sets[] = 'numero_pagine = ?';
                    $types .= 'i';
                    $values[] = $pages;
                    $fieldsUpdated[] = 'numero_pagine';
                }
            }

            // Keywords
            if (empty($book['parole_chiave']) && !empty($scraped['keywords'])) {
                $sets[] = 'parole_chiave = ?';
                $types .= 's';
                $values[] = $scraped['keywords'];
                $fieldsUpdated[] = 'parole_chiave';
            }

            // Series / collection
            $series = '';
            $seriesNumber = trim((string) ($book['numero_serie'] ?? ''));
            if (empty($book['collana']) && !empty($scraped['series'] ?? $scraped['collana'] ?? '')) {
                $series = (string) ($scraped['series'] ?? $scraped['collana'] ?? '');
                $sets[] = 'collana = ?';
                $types .= 's';
                $values[] = $series;
                $fieldsUpdated[] = 'collana';

                // The number says nothing without its series: only the two together.
                $scrapedNumber = $scraped['numero_serie'] ?? null;
                $scrapedNumber = is_string($scrapedNumber) || is_int($scrapedNumber) ? trim((string) $scrapedNumber) : '';
                if ($seriesNumber === '' && $scrapedNumber !== '' && mb_strlen($scrapedNumber) <= 50) {
                    $seriesNumber = $scrapedNumber;
                    $sets[] = 'numero_serie = ?';
                    $types .= 's';
                    $values[] = $seriesNumber;
                    $fieldsUpdated[] = 'numero_serie';
                }
            }

            $scrapedAuthors = (!empty($scraped['authors']) && is_array($scraped['authors'])) ? $scraped['authors'] : [];
            if (empty($sets)) {
                // No column of the book can be filled (e.g. only the cover was
                // missing and its host failed), but the scraped authors can:
                // they are saved on their own instead of being dropped.
                if ($scrapedAuthors === [] || $this->enrichAuthorsIfEmpty($bookId, $scrapedAuthors) === 0) {
                    $result['status'] = 'skipped';
                    return $result;
                }
                $scrapedAuthors = [];
                $fieldsUpdated[] = 'autori';
            } else {

            // CR R8 #1: wrap UPDATE + series sync in a single transaction so a
            // sync failure rolls back the libri.collana write — otherwise we
            // commit the legacy varchar but leave libri_collane orphaned.
            $this->db->begin_transaction();
            try {
                // The sources take seconds to answer: what a cataloguer saved
                // meanwhile stays, so the row is read again, locked this time.
                $lockStmt = $this->db->prepare('
                    SELECT isbn13, isbn10, ean, copertina_url, descrizione, editore_id, anno_pubblicazione, lingua,
                           numero_pagine, parole_chiave, collana, numero_serie
                    FROM libri
                    WHERE id = ? AND deleted_at IS NULL
                    FOR UPDATE
                ');
                if ($lockStmt === false) {
                    throw new \RuntimeException('Failed to prepare the locking read: ' . $this->db->error);
                }
                $lockStmt->bind_param('i', $bookId);
                $lockStmt->execute();
                $current = $lockStmt->get_result()->fetch_assoc();
                $lockStmt->close();
                if (!$current) {
                    $this->db->rollback();
                    $this->discardDownloadedCover($downloadedCover);
                    $result['status'] = 'not_found';
                    return $result;
                }
                if ($this->firstNonEmpty([$current['isbn13'], $current['isbn10'], $current['ean']]) !== $isbn) {
                    $this->db->rollback();
                    $this->discardDownloadedCover($downloadedCover);
                    $result['status'] = 'skipped';
                    return $result;
                }
                $currentNumber = trim((string) ($current['numero_serie'] ?? ''));
                $keptTypes = '';
                foreach ($sets as $i => $set) {
                    $column = strstr($set, ' ', true);
                    $filled = match ($column) {
                        'descrizione_plain' => !empty($current['descrizione']),
                        // the number belongs to the series it came with
                        'numero_serie' => $currentNumber !== '' || !empty($current['collana']),
                        default => !empty($current[$column]),
                    };
                    if ($filled) {
                        unset($sets[$i], $values[$i]);
                        $fieldsUpdated = array_values(array_diff($fieldsUpdated, [$column]));
                    } else {
                        $keptTypes .= $types[$i];
                    }
                }
                if (!in_array('numero_serie', $fieldsUpdated, true)) {
                    $seriesNumber = $currentNumber;
                }
                if (!in_array('copertina_url', $fieldsUpdated, true)) {
                    $this->discardDownloadedCover($downloadedCover);
                    $downloadedCover = null;
                }

                if ($sets !== []) {
                $sql = 'UPDATE libri SET ' . implode(', ', $sets) . ' WHERE id = ? AND deleted_at IS NULL';
                $types = $keptTypes . 'i';
                $values = [...array_values($values), $bookId];
                $updateStmt = $this->db->prepare($sql);
                if ($updateStmt === false) {
                    $this->db->rollback();
                    $this->discardDownloadedCover($downloadedCover);
                    SecureLogger::error('[BulkEnrichment] Failed to prepare update query', [
                        'book_id' => $bookId,
                        'error' => $this->db->error,
                    ]);
                    return $result;
                }

                $updateStmt->bind_param($types, ...$values);
                if (!$updateStmt->execute()) {
                    SecureLogger::error('[BulkEnrichment] UPDATE execute failed', [
                        'book_id' => $bookId,
                        'error'   => $updateStmt->error,
                        'fields'  => $fieldsUpdated,
                    ]);
                    $updateStmt->close();
                    $this->db->rollback();
                    $this->discardDownloadedCover($downloadedCover);
                    return $result; // status stays 'error'
                }
                $updateStmt->close();
                } // end of the UPDATE (some column still empty)

                // REG-1 (review): if we just populated a series name, sync the
                // collane / libri_collane rows so admin views and detail-page
                // hierarchy queries find the book. Pre-fix, bulk-enrich landed
                // orphan series invisible to /admin/series.
                if (in_array('collana', $fieldsUpdated, true) && !empty($series)) {
                    (new \App\Models\SeriesRepository($this->db))->syncBookMemberships(
                        $bookId,
                        $series,
                        $seriesNumber !== '' ? $seriesNumber : null,
                        null
                    );
                }

                // issue #143: mirror the primary publisher we just set into the
                // multi-publisher junction so junction-only consumers (OAI-PMH,
                // BIBFRAME) don't lose the publisher of enriched books.
                if (in_array('editore_id', $fieldsUpdated, true) && isset($publisherId) && (int) $publisherId > 0) {
                    $this->syncPrimaryPublisherJunction($this->db, $bookId, (int) $publisherId);
                }

                $this->db->commit();
                $downloadedCover = null; // the committed row points at it now
            } catch (\Throwable $e) {
                $this->db->rollback();
                $this->discardDownloadedCover($downloadedCover);
                SecureLogger::error('[BulkEnrichment] enrichment transaction failed', [
                    'book_id' => $bookId,
                    'series' => $series,
                    'error' => $e->getMessage(),
                ]);
                return $result;
            }

            } // end of the book UPDATE (some column to fill)

            // Handle authors (via libri_autori junction table) — only if book has no authors
            if ($scrapedAuthors !== [] && $this->enrichAuthorsIfEmpty($bookId, $scrapedAuthors) > 0) {
                $fieldsUpdated[] = 'autori';
            }
            if ($fieldsUpdated === []) {
                $result['status'] = 'skipped'; // everything was filled in meanwhile
                return $result;
            }

            // Rebuild the denormalized FULLTEXT search_index now that both the
            // enriched content (committed above) and any added authors are
            // persisted.
            \App\Support\SearchIndexBuilder::rebuild($this->db, (int) $bookId);
            \App\Support\ContentCache::deferBooksChanged();

            $activityAfter = \App\Support\ActivityLog::loadBookSnapshot($this->db, $bookId);
            \App\Support\ActivityLog::recordBookEvent(
                $this->db,
                $bookId,
                'aggiornamento',
                'enrich',
                'enrich.updated',
                $activityBefore,
                $activityAfter,
                bookTitle: (string) ($activityAfter['titolo'] ?? ''),
                source: 'bulk_enrichment'
            );

            $result['status'] = 'enriched';
            $result['fields_updated'] = $fieldsUpdated;

            SecureLogger::info('[BulkEnrichment] Book enriched', [
                'book_id' => $bookId,
                'isbn' => $isbn,
                'fields' => $fieldsUpdated,
            ]);

        } catch (\Throwable $e) {
            // Before the commit (e.g. the publisher lookup threw): the file
            // is unreferenced. After it, $downloadedCover is already null.
            $this->discardDownloadedCover($downloadedCover);
            SecureLogger::error('[BulkEnrichment] Exception enriching book', [
                'book_id' => $bookId,
                'error' => $e->getMessage(),
            ]);
            $result['status'] = 'error';
        }

        return $result;
    }

    /**
     * Enrich a batch of books.
     *
     * @param int $limit Maximum number of books to process
     * @param callable|null $onProgress Callback: function(int $current, int $total, array $result): void
     * @return array{processed: int, enriched: int, not_found: int, errors: int, details: list<array>}
     */
    /**
     * Keep libri_editori in sync with a book's primary publisher (issue #143).
     *
     * Import/enrichment paths write libri.editore_id directly without going
     * through BookRepository::syncPublishers(), which would otherwise leave the
     * multi-publisher junction missing the primary row — so junction-only
     * consumers (OAI-PMH, BIBFRAME) would export no publisher for the book.
     * Additive only (INSERT IGNORE at ordine 0): never removes co-publisher
     * rows, safe to call repeatedly, and a no-op on pre-migration installs.
     */
    /**
     * Keep libri_editori's primary slot (ordine 0) in step with libri.editore_id
     * after bulk enrichment rewrites a book's publisher (issue #143).
     *
     * Enrichment always resolves a concrete publisher (it never clears one), so
     * a non-positive id is a no-op that leaves the existing junction untouched.
     * For a real publisher it replaces the primary slot: drop the old ordine-0
     * row and force the resolved publisher to ordine 0 (promoting it if it was
     * already a co-publisher). Co-publishers (ordine > 0) are preserved, and a
     * failed prepare aborts before the DELETE so the rows are never wiped.
     */
    private function syncPrimaryPublisherJunction(\mysqli $db, int $bookId, int $editoreId): void
    {
        if ($bookId <= 0 || $editoreId <= 0) {
            return;
        }
        if (!\App\Support\SchemaInfo::hasLibriEditori($db)) {
            return;
        }

        $insert = $db->prepare('INSERT INTO libri_editori (libro_id, editore_id, ordine) VALUES (?, ?, 0) ON DUPLICATE KEY UPDATE ordine = 0');
        if ($insert === false) {
            return;
        }
        $del = $db->prepare('DELETE FROM libri_editori WHERE libro_id = ? AND ordine = 0');
        if ($del === false) {
            $insert->close();
            return;
        }
        $del->bind_param('i', $bookId);
        $del->execute();
        $del->close();

        $insert->bind_param('ii', $bookId, $editoreId);
        $insert->execute();
        $insert->close();
    }

    /** Checkpoints contain only IDs, status and changed field names. */
    public static function checkpoints(mysqli $db, int $operator): array
    {
        if ($operator < 1 || !\App\Support\SchemaInfo::hasTable($db, 'enrichment_progress')) {
            return [];
        }
        $stmt = $db->prepare('SELECT target, COUNT(*) AS done FROM enrichment_progress WHERE utente_id = ? GROUP BY target');
        $stmt->execute([$operator]);
        return array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'done', 'target');
    }

    private function resumeBatch(int $limit, int $operator, int $after): array
    {
        $stmt = $this->db->prepare('SELECT result FROM enrichment_progress
            WHERE utente_id = ? AND target = ? AND libro_id > ? ORDER BY libro_id LIMIT 200');
        $stmt->execute([$operator, $this->target, $after]);
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        // Replay acknowledged and interrupted work into the browser CSV
        // before asking a provider for another book.
        if ($rows) {
            $details = array_map(static fn(array $row) => json_decode($row['result'], true, 8, JSON_THROW_ON_ERROR), $rows);
            $counts = array_count_values(array_column($details, 'status'));
            return ['processed' => count($rows), 'details' => $details, 'more' => true,
                'enriched' => $counts['enriched'] ?? 0, 'not_found' => $counts['not_found'] ?? 0,
                'errors' => $counts['error'] ?? 0, 'skipped' => $counts['skipped'] ?? 0];
        }
        $save = $this->db->prepare('INSERT INTO enrichment_progress (utente_id, target, libro_id, result) VALUES (?, ?, ?, ?)');
        $progress = function (int $index, int $total, array $result) use ($save, $operator): void {
            $safe = array_intersect_key($result, array_flip(['book_id', 'status', 'fields_updated']));
            $save->execute([$operator, $this->target, $result['book_id'], json_encode($safe, JSON_THROW_ON_ERROR)]);
        };
        $batch = $this->processBatch($limit, $progress, $after);
        // Only clear after the browser acknowledged the last nonempty response.
        $batch['more'] = $batch['processed'] > 0;
        if (!$batch['more']) {
            $this->db->prepare('DELETE FROM enrichment_progress WHERE utente_id = ? AND target = ?')
                ->execute([$operator, $this->target]);
        }
        return $batch;
    }

    /** Server-wide lock of the enrichment batches of this database (at most 64 characters). */
    public static function lockName(mysqli $db): string
    {
        return 'enrich:' . md5((string) $db->query('SELECT DATABASE()')->fetch_row()[0]);
    }

    public function enrichBatch(int $limit = 20, ?callable $onProgress = null, ?int $after = null, int $operator = 0): array
    {
        // Cron and manual passes share providers and cursors. A second
        // process must not start another batch on the same records.
        // Hashed here, not in SQL: MySQL 9 no longer ships MD5().
        $key = "'" . self::lockName($this->db) . "'";
        $locked = $this->db->query("SELECT GET_LOCK($key, 0)")->fetch_row()[0];
        if ($locked === null) {
            throw new \RuntimeException('Could not acquire enrichment lock');
        }
        if ((int) $locked !== 1) {
            throw new EnrichmentBusy('Enrichment already running');
        }
        try {
            if ($after !== null && $operator > 0 && \App\Support\SchemaInfo::hasTable($this->db, 'enrichment_progress')) {
                return $this->resumeBatch($limit, $operator, $after);
            }
            return $this->processBatch($limit, $onProgress, $after);
        } finally {
            $this->db->query("SELECT RELEASE_LOCK($key)");
        }
    }

    private function processBatch(int $limit, ?callable $onProgress, ?int $after): array
    {
        $summary = [
            'processed' => 0,
            'enriched' => 0,
            'not_found' => 0,
            'skipped' => 0,
            'errors' => 0,
            'details' => [],
        ];

        // Explicit full scans never wrap back to unresolved records.
        $pending = $after === null ? $this->findPending($limit) : $this->pendingSlice('id > ?', $after, $limit);
        $total = count($pending);

        if ($total === 0) {
            return $summary;
        }

        $started = microtime(true);
        foreach ($pending as $index => $book) {
            $bookResult = $this->enrichBook($book['id']);
            $summary['processed']++;
            // After every book, not once per batch: a batch cut short by a
            // timeout must not start over from the same book next time.
            if ($after === null) {
                $this->writeCursor((int) $book['id']);
            }

            switch ($bookResult['status']) {
                case 'enriched':
                    $summary['enriched']++;
                    break;
                case 'not_found':
                    $summary['not_found']++;
                    break;
                case 'error':
                    $summary['errors']++;
                    break;
                case 'skipped':
                    $summary['skipped']++;
                    break;
            }

            $summary['details'][] = $bookResult;

            if ($onProgress !== null) {
                $onProgress($index + 1, $total, $bookResult);
                if ($after !== null && microtime(true) - $started >= 18) {
                    break;
                }
            }

            // Rate-limit: 1 second between requests to avoid hammering scraping
            // APIs. Skipped under the E2E stub (no external API to protect),
            // so a 20-book batch returns in milliseconds instead of ~20s.
            if ($index < $total - 1 && !$this->isE2eScraperStub()) {
                sleep(1);
            }
        }

        SecureLogger::info('[BulkEnrichment] Batch completed', [
            'processed' => $summary['processed'],
            'enriched' => $summary['enriched'],
            'not_found' => $summary['not_found'],
            'errors' => $summary['errors'],
        ]);

        return $summary;
    }

    /**
     * Check if bulk enrichment is enabled in system settings.
     *
     * @return bool
     */
    public function isEnabled(): bool
    {
        try {
            // Check if system_settings table exists
            $tableCheck = $this->db->query("SHOW TABLES LIKE 'system_settings'");
            if ($tableCheck === false || $tableCheck->num_rows === 0) {
                return false;
            }
            if ($tableCheck instanceof \mysqli_result) {
                $tableCheck->free();
            }

            $stmt = $this->db->prepare(
                "SELECT setting_value FROM system_settings WHERE category = 'bulk_enrich' AND setting_key = 'enabled' LIMIT 1"
            );
            if ($stmt === false) {
                return false;
            }

            $stmt->execute();
            $result = $stmt->get_result();
            $row = $result->fetch_assoc();
            $stmt->close();

            return $row !== null && $row['setting_value'] === '1';
        } catch (\Throwable $e) {
            SecureLogger::error('[BulkEnrichment] Failed to check enabled status', [
                'error' => $e->getMessage(),
            ]);
            return false;
        }
    }

    /**
     * Enable or disable bulk enrichment.
     * @return bool true on success, false on prepare/execute failure
     */
    public function setEnabled(bool $enabled): bool
    {
        $value = $enabled ? '1' : '0';
        $category = 'bulk_enrich';
        $key = 'enabled';

        $stmt = $this->db->prepare("
            INSERT INTO system_settings (category, setting_key, setting_value)
            VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)
        ");
        if ($stmt === false) {
            SecureLogger::error('[BulkEnrichment] Failed to prepare setEnabled query', [
                'error' => $this->db->error,
            ]);
            return false;
        }

        $stmt->bind_param('sss', $category, $key, $value);
        $ok = $stmt->execute();
        if (!$ok) {
            SecureLogger::error('[BulkEnrichment] setEnabled execute failed', [
                'error' => $stmt->error,
            ]);
        }
        $stmt->close();
        return $ok;
    }

    /**
     * Find or create a publisher by name.
     *
     * @param string $name Publisher name
     * @return int|null Publisher ID or null if creation failed
     */
    private function findOrCreatePublisher(string $name): ?int
    {
        $name = trim($name);
        if ($name === '') {
            return null;
        }

        // Try to find existing publisher
        // Exact spelling first when the collation also admits "Haffner" for "Häffner" (#501).
        $stmt = $this->db->prepare("SELECT id FROM editori WHERE nome = ? ORDER BY " . \App\Support\ExactSearch::exactFirstSql('nome') . ", id LIMIT 1");
        if ($stmt === false) {
            return null;
        }

        $stmt->bind_param('ss', $name, $name);
        $stmt->execute();
        $result = $stmt->get_result();
        $row = $result->fetch_assoc();
        $stmt->close();

        if ($row !== null) {
            return (int) $row['id'];
        }

        // Create new publisher
        $stmt = $this->db->prepare("INSERT INTO editori (nome) VALUES (?)");
        if ($stmt === false) {
            return null;
        }

        $stmt->bind_param('s', $name);
        $stmt->execute();
        $id = $stmt->insert_id;
        $stmt->close();

        return $id > 0 ? (int) $id : null;
    }

    /**
     * Add authors to a book only if it currently has none.
     *
     * @param int $bookId Book ID
     * @param list<string> $authors Author names from scraping
     */
    /** @return int how many author links were added (0: none, or the book already had authors) */
    private function enrichAuthorsIfEmpty(int $bookId, array $authors): int
    {
        // Check if book already has authors
        $stmt = $this->db->prepare(
            "SELECT COUNT(*) AS cnt FROM libri_autori
             WHERE libro_id = ? AND ruolo IN ('principale', 'co-autore')"
        );
        if ($stmt === false) {
            return 0;
        }

        $stmt->bind_param('i', $bookId);
        $stmt->execute();
        $result = $stmt->get_result();
        $count = (int) ($result->fetch_assoc()['cnt'] ?? 0);
        $stmt->close();

        if ($count > 0) {
            return 0; // Already has authors, do not overwrite
        }

        $added = 0;
        $order = 1;
        foreach ($authors as $authorName) {
            $authorName = trim($authorName);
            if ($authorName === '') {
                continue;
            }

            $authorId = $this->findOrCreateAuthor($authorName);
            if ($authorId === null) {
                continue;
            }

            $stmt = $this->db->prepare("
                INSERT IGNORE INTO libri_autori (libro_id, autore_id, ruolo, ordine_credito)
                VALUES (?, ?, 'principale', ?)
            ");
            if ($stmt === false) {
                continue;
            }

            $stmt->bind_param('iii', $bookId, $authorId, $order);
            $stmt->execute();
            $added += max(0, $stmt->affected_rows);
            $stmt->close();
            $order++;
        }
        return $added;
    }

    /**
     * Find or create an author by name.
     *
     * @param string $name Author name
     * @return int|null Author ID or null if creation failed
     */
    private function findOrCreateAuthor(string $name): ?int
    {
        $name = trim($name);
        if ($name === '') {
            return null;
        }

        // Same resolver as the CSV and LibraryThing imports: "Levi, Primo"
        // and "Primo Levi" are one author, and a new one is stored in the
        // canonical form (AuthorRepository::create() normalizes the name).
        $authors = new \App\Models\AuthorRepository($this->db);
        $existingId = $authors->findByCanonicalName($name);
        if ($existingId) {
            return $existingId;
        }

        $id = $authors->create([
            'nome' => $name,
            'pseudonimo' => '',
            'data_nascita' => null,
            'data_morte' => null,
            'nazionalita' => '',
            'biografia' => '',
            'sito_web' => '',
        ]);

        return $id > 0 ? $id : null;
    }
}
