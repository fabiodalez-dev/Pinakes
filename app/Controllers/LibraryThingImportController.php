<?php
declare(strict_types=1);

namespace App\Controllers;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use App\Support\LibraryThingInstaller;
use App\Support\Csv;
use League\Csv\Statement;

/**
 * LibraryThing Import/Export Plugin
 *
 * Provides import and export functionality for LibraryThing TSV format.
 * This is an optional plugin that extends the base CSV import/export functionality
 * without affecting the existing import system.
 *
 * Features:
 * - Import LibraryThing TSV exports (tab-separated values)
 * - Export to LibraryThing-compatible format
 * - Flexible column mapping (supports English and Italian column names)
 * - Integration with existing scraping system
 * - Support for multiple authors, ISBN variants, and complex metadata
 *
 * @see https://www.librarything.com
 */
class LibraryThingImportController
{
    use \App\Support\ImportBookIdentity;

    /**
     * Number of LibraryThing rows to process per chunk
     * LibraryThing imports are typically larger and more complex than CSV
     * Recommended: 5-10 rows per chunk for LibraryThing TSV files
     */
    private const CHUNK_SIZE = 5;

    /** @var bool|null Cached result of descrizione_plain column existence check */
    private ?bool $cachedHasDescPlain = null;

    /** @var bool|null Cached result of tipo_media column existence check */
    private ?bool $cachedHasTipoMedia = null;

    /** @var array<int, true> Books written by the import in progress, all its chunks included */
    private array $writtenBookIds = [];

    /** Column of `libri` => the columns of a LibraryThing file it is read from. */
    private const FILE_COLUMNS = [
        // Only in our own exports
        'sottotitolo' => ['Subtitle'],
        // The format has no column for it
        'edizione' => [],
        'ean' => ['Barcode'],
        'anno_pubblicazione' => ['Date'],
        'lingua' => ['Languages'],
        'numero_pagine' => ['Page Count'],
        'genere_id' => ['Subjects'],
        'descrizione' => ['Summary'],
        'descrizione_plain' => ['Summary'],
        'formato' => ['Media'],
        'tipo_media' => ['Media'],
        'prezzo' => ['List Price', 'Purchase Price'],
        'editore_id' => ['Publication'],
        'collana' => ['Series'],
        'numero_serie' => ['Series'],
        'traduttore' => ['Secondary Author'],
        'parole_chiave' => ['Tags'],
        'classificazione_dewey' => ['Dewey Decimal'],
        'dewey_wording' => ['Dewey Wording'],
        'peso' => ['Weight'],
        'dimensioni' => ['Height', 'Thickness', 'Length', 'Dimensions'],
        'data_acquisizione' => ['Acquired'],
        'review' => ['Review'],
        'rating' => ['Rating'],
        'comment' => ['Comment'],
        'private_comment' => ['Private Comment'],
        'physical_description' => ['Physical Description'],
        'lccn' => ['LCCN'],
        'lc_classification' => ['LC Classification'],
        'other_call_number' => ['Other Call Number'],
        'date_started' => ['Date Started'],
        'date_read' => ['Date Read'],
        'bcid' => ['BCID'],
        'oclc' => ['OCLC'],
        'work_id' => ['Work id'],
        'issn' => ['ISSN'],
        'original_languages' => ['Original Languages'],
        'source' => ['Source'],
        'from_where' => ['From Where'],
        'lending_patron' => ['Lending Patron'],
        'lending_status' => ['Lending Status'],
        'lending_start' => ['Lending Start'],
        'lending_end' => ['Lending End'],
        'value' => ['Value'],
        'condition_lt' => ['Condition'],
        'entry_date' => ['Entry Date'],
    ];

    /**
     * Check if tipo_media column exists (cached per controller instance).
     */
    private function hasTipoMediaColumn(\mysqli $db): bool
    {
        if ($this->cachedHasTipoMedia === null) {
            try {
                $checkCol = $db->query("SHOW COLUMNS FROM libri LIKE 'tipo_media'");
                $this->cachedHasTipoMedia = $checkCol !== false && $checkCol->num_rows > 0;
                if ($checkCol instanceof \mysqli_result) {
                    $checkCol->free();
                }
            } catch (\Throwable $e) {
                $this->cachedHasTipoMedia = false;
            }
        }
        return $this->cachedHasTipoMedia;
    }

    /**
     * Check if descrizione_plain column exists (cached per controller instance).
     */
    private function hasDescrizionePlainColumn(\mysqli $db): bool
    {
        if ($this->cachedHasDescPlain === null) {
            try {
                $checkCol = $db->query("SHOW COLUMNS FROM libri LIKE 'descrizione_plain'");
                $this->cachedHasDescPlain = $checkCol !== false && $checkCol->num_rows > 0;
                if ($checkCol instanceof \mysqli_result) {
                    $checkCol->free();
                }
            } catch (\Throwable $e) {
                $this->cachedHasDescPlain = false;
            }
        }
        return $this->cachedHasDescPlain;
    }

    /**
     * Route LibraryThing import diagnostics through SecureLogger so PII
     * redaction + retention apply (CR R7). The previous flat-file sink
     * logged raw ISBNs, titles, and stack traces with no rotation.
     */
    private function log(string $message): void
    {
        // Sanitize message to prevent log injection (strip newlines/control chars)
        $message = str_replace(["\r", "\n", "\t"], ' ', $message);
        \App\Support\SecureLogger::info('[LT] ' . $message);
    }

    /**
     * Delete a saved import temp file, but only when it really resolves inside
     * the import temp directory. The paths here are server-generated (uniqid),
     * but this realpath-containment guard makes path traversal impossible and
     * documents the unlink target as confined to the import scratch area.
     */
    private function safeUnlinkImportTmp(string $path): void
    {
        $allowed = realpath(self::stagingDirectory());
        $real = realpath($path);
        if ($allowed !== false && $real !== false && str_starts_with($real, $allowed . DIRECTORY_SEPARATOR)) {
            // $real is realpath-confined to the import scratch dir above; path is server-generated (uniqid).
            @unlink($real); // nosemgrep
        }
    }

    /**
     * Where uploaded LibraryThing files wait between the prepare request and the
     * last chunk. It is inside the install (storage/tmp), never the host-shared
     * sys_get_temp_dir(): there a co-tenant could read the upload, or swap it
     * between two chunk requests and rewrite existing catalogue records.
     */
    public static function stagingDirectory(): string
    {
        return dirname(__DIR__, 2) . '/storage/tmp/librarything_imports';
    }

    /**
     * Create (0700) or verify the staging directory. Returns its path, or null
     * when it is a symlink, not a directory, or owned by another OS user.
     */
    private static function ensureStagingDirectory(): ?string
    {
        $dir = self::stagingDirectory();
        if (!is_dir($dir) && !is_link($dir)) {
            @mkdir($dir, 0700, true);
        }
        if (is_link($dir) || !is_dir($dir)) {
            return null;
        }
        if (function_exists('posix_geteuid')) {
            $owner = @fileowner($dir);
            if ($owner === false || $owner !== posix_geteuid()) {
                return null;
            }
        }
        $perms = @fileperms($dir);
        if ($perms !== false && ($perms & 0077) !== 0) {
            @chmod($dir, 0700);
        }
        return $dir;
    }

    /**
     * True when $path is still the exact file prepareImport() staged: a regular
     * file (not a link) inside the staging directory whose SHA-256 matches the
     * digest recorded in the session at upload time.
     */
    public static function stagedFileIsIntact(string $path, string $expectedSha256): bool
    {
        if ($path === '' || $expectedSha256 === '' || is_link($path) || !is_file($path)) {
            return false;
        }
        $dir = realpath(self::stagingDirectory());
        $real = realpath($path);
        if ($dir === false || $real === false || !str_starts_with($real, $dir . DIRECTORY_SEPARATOR)) {
            return false;
        }
        $actual = @hash_file('sha256', $real);
        return is_string($actual) && hash_equals($expectedSha256, $actual);
    }

    /**
     * Show LibraryThing import page
     */
    public function showImportPage(Request $request, Response $response): Response
    {

        ob_start();
        $title = "Import LibraryThing";
        require __DIR__ . '/../Views/libri/import_librarything.php';
        $content = ob_get_clean();

        // Wrap content in admin layout
        ob_start();
        require __DIR__ . '/../Views/layout.php';
        $html = ob_get_clean();

        $response->getBody()->write($html);
        return $response->withHeader('Content-Type', 'text/html');
    }

    /**
     * Installing or removing the plugin adds or DROPS the LibraryThing columns
     * of `libri`: administrators only, like the other plugin actions
     * (PluginController). Importing and exporting stay open to staff.
     */
    private function denyUnlessAdmin(Response $response): ?Response
    {
        if (($_SESSION['user']['tipo_utente'] ?? null) === 'admin') {
            return null;
        }
        $response->getBody()->write(__('Non autorizzato.'));
        return $response->withStatus(403);
    }

    /**
     * Show plugin administration page
     */
    public function showAdminPage(Request $request, Response $response, \mysqli $db): Response
    {
        if (($denied = $this->denyUnlessAdmin($response)) !== null) {
            return $denied;
        }
        $installer = new LibraryThingInstaller($db);
        $status = $installer->getStatus();

        ob_start();
        $data = ['status' => $status];
        include __DIR__ . '/../Views/plugins/librarything_admin.php';
        $content = ob_get_clean();

        $response->getBody()->write($content);
        return $response->withHeader('Content-Type', 'text/html');
    }

    /**
     * Install plugin
     */
    public function install(Request $request, Response $response, \mysqli $db): Response
    {
        if (($denied = $this->denyUnlessAdmin($response)) !== null) {
            return $denied;
        }
        $installer = new LibraryThingInstaller($db);
        $result = $installer->install();

        if ($result['success']) {
            $_SESSION['success'] = $result['message'];
        } else {
            $_SESSION['error'] = $result['message'];
        }

        return $response->withHeader('Location', url('/admin/plugins/librarything'))->withStatus(303);
    }

    /**
     * Uninstall plugin
     */
    public function uninstall(Request $request, Response $response, \mysqli $db): Response
    {
        if (($denied = $this->denyUnlessAdmin($response)) !== null) {
            return $denied;
        }
        $installer = new LibraryThingInstaller($db);
        $result = $installer->uninstall();

        if ($result['success']) {
            $_SESSION['success'] = $result['message'];
        } else {
            $_SESSION['error'] = $result['message'];
        }

        return $response->withHeader('Location', url('/admin/plugins/librarything'))->withStatus(303);
    }

    /**
     * Prepare LibraryThing import (chunked processing)
     * Step 1: Validate and save file, return metadata
     */
    public function prepareImport(Request $request, Response $response): Response
    {
        // Set timeout to 5 minutes for file upload and preparation
        set_time_limit(300);
        // JSON endpoint: keep PHP warnings out of the response body (they would
        // corrupt the JSON → client "Risposta non valida"). Errors still log.
        @ini_set('display_errors', '0');

        $data = (array) $request->getParsedBody();
        $uploadedFiles = $request->getUploadedFiles();

        if (!isset($uploadedFiles['tsv_file'])) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'error' => __('Nessun file caricato')
            ], JSON_THROW_ON_ERROR));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
        }

        $uploadedFile = $uploadedFiles['tsv_file'];

        if ($uploadedFile->getError() !== UPLOAD_ERR_OK) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'error' => __('Errore nel caricamento del file')
            ], JSON_THROW_ON_ERROR));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
        }

        // Validazione estensione file
        $filename = $uploadedFile->getClientFilename();
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if (!in_array($extension, ['tsv', 'csv', 'txt'], true)) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'error' => __('Il file deve avere estensione .tsv, .csv o .txt')
            ], JSON_THROW_ON_ERROR));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
        }

        // Save to the install-owned staging directory (0700, files 0600)
        $tmpDir = self::ensureStagingDirectory();
        if ($tmpDir === null) {
            \App\Support\SecureLogger::error('[LT][prepare] staging directory missing, a symlink or not owned by the PHP user', ['dir' => self::stagingDirectory()]);
            $response->getBody()->write(json_encode([
                'success' => false,
                'error' => __('Impossibile preparare il file LibraryThing')
            ], JSON_THROW_ON_ERROR));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(500);
        }

        $importId = uniqid('lt_', true);
        $savedPath = $tmpDir . '/' . $importId . '.tsv';
        $uploadedFile->moveTo($savedPath);
        @chmod($savedPath, 0600);

        // Validate format and count rows
        try {
            try {
                $reader = Csv::readerFromPath($savedPath, "\t");
            } catch (\Throwable $e) {
                throw new \Exception(__('Impossibile aprire il file'));
            }

            // Read and validate headers (league skips the input BOM automatically)
            $headers = $reader->nth(0);
            if (!$headers || !$this->isLibraryThingFormat($headers)) {
                $this->safeUnlinkImportTmp($savedPath);
                throw new \Exception(__('Il file non sembra essere in formato LibraryThing'));
            }

            // Count rows (header excluded; trailing empty line is not counted)
            $totalRows = max(0, count($reader) - 1);

            // Bind the staged file to this session: every chunk re-checks the
            // digest, so a file replaced between requests is never imported.
            $fileSha256 = hash_file('sha256', $savedPath);
            if (!is_string($fileSha256)) {
                throw new \RuntimeException('Cannot hash the staged LibraryThing file');
            }

            // Initialize session data
            $_SESSION['librarything_import'] = [
                'import_id' => $importId,
                'file_path' => $savedPath,
                'file_sha256' => $fileSha256,
                'original_filename' => $filename,
                'total_rows' => $totalRows,
                'enable_scraping' => !empty($data['enable_scraping']),
                'imported' => 0,
                'updated' => 0,
                'authors_created' => 0,
                'publishers_created' => 0,
                'scraped' => 0,
                'errors' => [],
                'current_row' => 0
            ];

            $response->getBody()->write(json_encode([
                'success' => true,
                'import_id' => $importId,
                'total_rows' => $totalRows,
                // With scraping every row does an external lookup; shrink the
                // chunk to 1 so a single /chunk request can't exceed the timeout.
                'chunk_size' => !empty($data['enable_scraping']) ? 1 : self::CHUNK_SIZE
            ], JSON_THROW_ON_ERROR));
            return $response->withHeader('Content-Type', 'application/json');

        } catch (\Throwable $e) {
            if (file_exists($savedPath)) {
                $this->safeUnlinkImportTmp($savedPath);
            }
            $this->log(sprintf(
                '[LT][prepare] FATAL %s: %s @ %s:%d',
                get_class($e),
                $e->getMessage(),
                $e->getFile(),
                $e->getLine()
            ));
            $response->getBody()->write(json_encode([
                'success' => false,
                // Generic client-facing message: the full exception (incl. any
                // server file paths from Reader/filesystem errors) is logged
                // above via $this->log(), never echoed to the client.
                'error' => __('Impossibile preparare il file LibraryThing')
            ], JSON_THROW_ON_ERROR));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(500);
        }
    }

    /**
     * Process a chunk of LibraryThing import
     * Step 2: Process rows in chunks to avoid timeout
     */
    public function processChunk(Request $request, Response $response, \mysqli $db): Response
    {
        // Set timeout to 10 minutes for import processing (reset for EACH chunk request)
        // This ensures each chunk gets the full timeout, not cumulative
        @set_time_limit(600);
        @ini_set('max_execution_time', '600');
        // JSON endpoint: keep PHP warnings out of the response body so they
        // can't corrupt the JSON (client "Risposta non valida"). They still
        // reach the PHP error log.
        @ini_set('display_errors', '0');

        $data = json_decode((string) $request->getBody(), true);

        // Validate JSON decode result before accessing array keys
        if (!is_array($data)) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'error' => __('Payload JSON non valido')
            ], JSON_THROW_ON_ERROR));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
        }

        $importId = $data['import_id'] ?? '';
        $chunkStart = (int) ($data['start'] ?? 0);
        $chunkSize = (int) ($data['size'] ?? self::CHUNK_SIZE);

        // Validate and cap chunk parameters to prevent DoS
        $chunkStart = max(0, $chunkStart); // Must be >= 0
        $chunkSize = max(1, min($chunkSize, self::CHUNK_SIZE)); // Capped at CHUNK_SIZE

        // Keep session alive during long imports by updating last_regeneration timestamp
        $_SESSION['last_regeneration'] = time();

        if (!isset($_SESSION['librarything_import']) || $_SESSION['librarything_import']['import_id'] !== $importId) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'error' => __('Sessione import non valida')
            ], JSON_THROW_ON_ERROR));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
        }

        $importData = &$_SESSION['librarything_import'];
        $filePath = (string) ($importData['file_path'] ?? '');
        $enableScraping = $importData['enable_scraping'];
        $this->writtenBookIds = $importData['written_ids'] ?? [];

        // The staged file must be the one uploaded in prepareImport(): same
        // place, not a symlink, same SHA-256. Anything else is refused before a
        // single row reaches the catalogue.
        if (!self::stagedFileIsIntact($filePath, (string) ($importData['file_sha256'] ?? ''))) {
            \App\Support\SecureLogger::warning('[LT][processChunk] staged file failed the integrity check', ['import_id' => $importId]);
            $response->getBody()->write(json_encode([
                'success' => false,
                'error' => __('Il file da importare è stato modificato o non è più disponibile. Caricalo di nuovo.')
            ], JSON_THROW_ON_ERROR));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(409);
        }

        // Scraping is slow (one external lookup per row): force a single row per
        // chunk so the request stays well under the fetch/server timeout.
        if ($enableScraping) {
            $chunkSize = 1;
        }


        try {
            try {
                $reader = Csv::readerFromPath($filePath, "\t");
            } catch (\Throwable $e) {
                throw new \Exception(__('Impossibile aprire il file'));
            }

            // Read headers (first record; league skips the input BOM automatically)
            $headers = $reader->nth(0);
            if (!$headers) {
                throw new \Exception(__('File vuoto o formato non valido'));
            }

            // Process chunk: window the data rows (offset 1 skips the header)
            // with an offset/limit Statement so only the chunk is materialized.
            $processed = 0;
            $lineNumber = $chunkStart + 2; // +2 because of header and 1-indexed

            $chunkRecords = (new Statement())->offset(1 + $chunkStart)->limit($chunkSize)->process($reader);
            foreach ($chunkRecords as $rawData) {
                $parsedData = [];
                $setLock = null;
                try {
                    // Validate column count
                    if (count($rawData) !== count($headers)) {
                        throw new \RuntimeException(__('Numero colonne non valido'));
                    }

                    // Map headers to data (PHPStan verified: count check guarantees success)
                    $row = array_combine($headers, $rawData);

                    $parsedData = $this->parseLibraryThingRow($row);

                    if (empty($parsedData['titolo'])) {
                        throw new \Exception(__('Titolo mancante'));
                    }

                    $setLock = $this->beginRow($db, $parsedData);

                    // What this row creates is counted only once its
                    // transaction commits: a row refused after the publisher /
                    // author INSERT (e.g. upsertBook()'s Book Id / title
                    // refusal) is rolled back whole, and the report and the
                    // import history must not announce rows that do not exist.
                    $rowPublishersCreated = 0;
                    $rowAuthorsCreated = 0;

                    // Get or create publisher
                    $editorId = null;
                    if (!empty($parsedData['editore'])) {
                        $publisherResult = $this->getOrCreatePublisher($db, trim($parsedData['editore']));
                        $editorId = $publisherResult['id'];
                        if ($publisherResult['created']) {
                            $rowPublishersCreated++;
                        }
                    }

                    // Get genre ID
                    $genreId = $this->getGenreId($db, $parsedData['genere'] ?? '');

                    // Upsert book
                    $upsertResult = $this->upsertBook($db, $parsedData, $editorId, $genreId);
                    $bookId = $upsertResult['id'];
                    $action = $upsertResult['action'];
                    // The ISBN of a set is no longer an identifier of this row:
                    // what a source or a listener knows by it is not this volume.
                    foreach ($upsertResult['moved'] as $column) {
                        $parsedData[$column] = null;
                    }

                    // Remove old PRINCIPAL author links only — scoped to
                    // ruolo='principale' so a re-import re-writes the authors
                    // LibraryThing owns without wiping illustrator/translator/
                    // curator/colorist ENTITY links (#237). A blanket delete-all
                    // silently lost every contributor entity on each re-import;
                    // the role-aware synchronization below owns only links
                    // explicitly represented by LibraryThing's role columns.
                    // Only rewrite the principal links when the row carries an
                    // author. An EMPTY author cell must NOT wipe the existing
                    // principal authors, which left the book permanently
                    // authorless on a re-import that omitted the author (#22).
                    if ($action === 'updated' && !empty($parsedData['autori'])) {
                        $stmt = $db->prepare("DELETE FROM libri_autori WHERE libro_id = ? AND ruolo = 'principale'");
                        $stmt->bind_param('i', $bookId);
                        $stmt->execute();
                        $stmt->close();
                    }

                    // Handle authors
                    if (!empty($parsedData['autori'])) {
                        $authors = array_map('trim', explode('|', $parsedData['autori']));
                        $authorOrder = 1;

                        foreach ($authors as $authorName) {
                            if (empty($authorName)) continue;

                            $authorResult = $this->getOrCreateAuthor($db, $authorName);
                            $authorId = $authorResult['id'];
                            if ($authorResult['created']) {
                                $rowAuthorsCreated++;
                            }

                            \App\Support\ContributorSync::persistImportedPrincipal(
                                $db,
                                $bookId,
                                $authorId,
                                $authorOrder
                            );
                            $authorOrder++;
                        }
                    }

                    // LibraryThing's parallel secondary-author/role columns map
                    // back to the canonical relational roles. Only roles that
                    // actually occur in the row are authoritative; unrelated
                    // manually curated contributors remain untouched.
                    $contributorValues = [];
                    foreach ([
                        'co-autore' => 'co_autori',
                        'traduttore' => 'traduttore',
                        'illustratore' => 'illustratore',
                        'curatore' => 'curatore',
                        'colorista' => 'colorista',
                    ] as $role => $field) {
                        if (array_key_exists($field, $parsedData)) {
                            $contributorValues[$role] = $parsedData[$field];
                        }
                    }
                    if ($contributorValues !== []) {
                        $rowAuthorsCreated += \App\Support\ContributorSync::syncImportedLegacyValues(
                            $db,
                            $bookId,
                            $contributorValues,
                            'librarything'
                        );
                    }

                    $db->commit();
                    \App\Support\SetVolumeRow::unlock($db, $setLock);
                    $setLock = null;
                    \App\Support\ContentCache::deferBooksChanged();

                    $importData['publishers_created'] += $rowPublishersCreated;
                    $importData['authors_created'] += $rowAuthorsCreated;

                    $this->writtenBookIds[(int) $bookId] = true;
                    $importData['written_ids'] = $this->writtenBookIds;

                    if ($action === 'created') {
                        $importData['imported']++;
                    } else {
                        $importData['updated']++;
                    }

                    // Plugin hook: after book save. Fired OUTSIDE the per-row
                    // transaction (just committed) — listeners like the book-club
                    // external-proposal reconciler open their own transaction, and
                    // nesting begin_transaction() would implicitly commit. Mirrors
                    // LibriController so a LibraryThing-imported book that matches
                    // an outstanding club proposal is reconciled at import time.
                    // Isolated in its own try/catch: the row is already committed
                    // and counted, so a throwing listener must NOT reach the
                    // per-row catch below (which would rollback — a no-op here —
                    // and additionally record the committed row as a failed
                    // import, double-counting it).
                    try {
                        \App\Support\Hooks::do('book.save.after', [$bookId, $parsedData]);
                    } catch (\Throwable $hookError) {
                        \App\Support\SecureLogger::warning('[LibraryThingImport] book.save.after listener failed (row already committed)', ['book_id' => $bookId, 'error' => $hookError->getMessage()]);
                    }

                    // NOTE: Cover download disabled during import to avoid timeout on shared hosting
                    // Users can download covers later via the standard enrichment system
                    // if (!empty($parsedData['isbn13']) || !empty($parsedData['isbn10'])) {
                    //     try {
                    //         $isbn = $parsedData['isbn13'] ?? $parsedData['isbn10'];
                    //         $this->downloadCoverIfMissing($db, $bookId, $isbn);
                    //     } catch (\Exception $coverError) {
                    //         $this->writeLog("[LibraryThing Import] Cover download failed: " . $coverError->getMessage());
                    //     }
                    // }

                    // Scraping integration for additional metadata
                    if ($enableScraping && !empty($parsedData['isbn13'])) {
                        try {
                            $scrapedData = $this->scrapeBookData($parsedData['isbn13']);
                            if (!empty($scrapedData)) {
                                $this->enrichBookWithScrapedData($db, $bookId, $parsedData, $scrapedData);
                                $importData['scraped']++;
                            }
                        } catch (\Throwable $scrapeError) {
                            $this->log("[processChunk] Scraping failed for ISBN {$parsedData['isbn13']}: " . $scrapeError->getMessage());
                            $importData['errors'][] = [
                                'line' => $lineNumber,
                                'title' => $parsedData['titolo'],
                                'message' => 'Scraping fallito - ' . $scrapeError->getMessage(),
                                'type' => 'scraping',
                            ];
                        }
                    }

                    // Rebuild the denormalized FULLTEXT search_index. Runs
                    // post-commit (autocommit) so it captures both the base import
                    // and any ISBN scraping enrichment (content + authors) above.
                    \App\Support\SearchIndexBuilder::rebuild($db, (int) $bookId);

                } catch (\Throwable $e) {
                    $db->rollback();
                    \App\Support\SetVolumeRow::unlock($db, $setLock);
                    $title = $parsedData['titolo'] ?? ($rawData[1] ?? '');
                    $importData['errors'][] = [
                        'line' => $lineNumber,
                        'title' => $title,
                        'message' => $e->getMessage(),
                        'type' => 'validation',
                    ];
                    $this->log("[processChunk] ERROR Riga $lineNumber ($title): " . $e->getMessage());
                    $this->log("[processChunk] ERROR Class: " . get_class($e));
                    $this->log("[processChunk] ERROR Trace: " . $e->getTraceAsString());
                }

                $processed++;
                $lineNumber++;
            }

            $importData['current_row'] = $chunkStart + $processed;
            $isComplete = $importData['current_row'] >= $importData['total_rows'];

            // Persist import history to database when complete
            if ($isComplete) {
                $persisted = false;
                try {
                    $userId = isset($_SESSION['user']) && is_array($_SESSION['user']) && isset($_SESSION['user']['id'])
                        ? (int)$_SESSION['user']['id']
                        : null;
                    $fileName = $importData['original_filename'] ?? basename($filePath);

                    $importLogger = new \App\Support\ImportLogger($db, 'librarything', $fileName, $userId);

                    // Calculate failed count: only non-scraping errors (using type field)
                    $failedCount = 0;
                    foreach ($importData['errors'] as $err) {
                        $type = is_array($err) ? ($err['type'] ?? 'validation') : 'validation';
                        if ($type !== 'scraping') {
                            $failedCount++;
                        }
                    }

                    // Transfer stats from session to logger (efficient batch update)
                    $importLogger->setStats([
                        'imported' => $importData['imported'],
                        'updated' => $importData['updated'],
                        'failed' => $failedCount,
                        'authors_created' => $importData['authors_created'],
                        'publishers_created' => $importData['publishers_created'],
                        'scraped' => $importData['scraped'],
                    ]);

                    // Transfer errors — consume structured arrays directly
                    foreach ($importData['errors'] as $err) {
                        if (is_array($err)) {
                            $importLogger->addError(
                                $err['line'] ?? 0,
                                $err['title'] ?? 'LibraryThing',
                                $err['message'] ?? '',
                                $err['type'] ?? 'validation',
                                false
                            );
                        } else {
                            // Legacy string format fallback
                            $importLogger->addError(0, 'LibraryThing', (string)$err, 'validation', false);
                        }
                    }

                    // Complete and persist
                    $persisted = $importLogger->complete($importData['total_rows']);
                    if (!$persisted) {
                        \App\Support\SecureLogger::error('[LibraryThingImportController] Failed to persist import history to database');
                        // Mark as failed so the record doesn't stay stuck in 'processing'
                        $importLogger->fail('Failed to persist import history', $importData['total_rows']);
                    }
                } catch (\Throwable $e) {
                    // Log error but don't fail the import (already completed)
                    // Catches \Error/TypeError too (strict_types=1 can throw TypeError)
                    \App\Support\SecureLogger::error('[LibraryThingImportController] Failed to persist import history', ['exception' => get_class($e), 'error' => $e->getMessage()]);
                    // Mark as failed so the record doesn't stay stuck in 'processing'
                    if (isset($importLogger)) {
                        try {
                            $importLogger->fail($e->getMessage(), $importData['total_rows']);
                        } catch (\Throwable $inner) {
                            \App\Support\SecureLogger::error('[LibraryThingImportController] Also failed to mark import as failed', ['error' => $inner->getMessage()]);
                        }
                    }
                }

                // Cleanup file only after successful persistence
                if ($persisted && file_exists($filePath)) {
                    $this->safeUnlinkImportTmp($filePath);
                }
            }

            $response->getBody()->write(json_encode([
                'success' => true,
                'processed' => $processed,
                'current' => $importData['current_row'],
                'total' => $importData['total_rows'],
                'imported' => $importData['imported'],
                'updated' => $importData['updated'],
                'authors_created' => $importData['authors_created'],
                'publishers_created' => $importData['publishers_created'],
                'scraped' => $importData['scraped'],
                'errors' => count($importData['errors']),
                'complete' => $isComplete
            ], JSON_THROW_ON_ERROR));
            return $response->withHeader('Content-Type', 'application/json');

        } catch (\Throwable $e) {
            // Log full detail server-side; keep the client-facing strings
            // generic so server file paths from filesystem/DB exceptions are
            // never disclosed in the import error report or JSON response.
            $this->log(sprintf(
                '[LT][processChunk] FATAL %s: %s @ %s:%d',
                get_class($e),
                $e->getMessage(),
                $e->getFile(),
                $e->getLine()
            ));
            $importData['errors'][] = [
                'line' => 0,
                'title' => 'LibraryThing',
                'message' => __('Errore di sistema durante l\'importazione'),
                'type' => 'system',
            ];
            $response->getBody()->write(json_encode([
                'success' => false,
                'error' => __('Errore di sistema durante l\'importazione')
            ], JSON_THROW_ON_ERROR));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(500);
        }
    }

    /**
     * Get final import results
     */
    public function getImportResults(Request $request, Response $response): Response
    {
        if (!isset($_SESSION['librarything_import'])) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'error' => __('Nessun import in corso')
            ], JSON_THROW_ON_ERROR));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
        }

        $importData = $_SESSION['librarything_import'];

        $message = sprintf(
            __('Import LibraryThing completato: %d libri nuovi, %d libri aggiornati, %d autori creati, %d editori creati'),
            $importData['imported'],
            $importData['updated'],
            $importData['authors_created'],
            $importData['publishers_created']
        );

        if ($importData['enable_scraping'] && $importData['scraped'] > 0) {
            $message .= sprintf(__(', %d libri arricchiti con scraping'), $importData['scraped']);
        }

        if (!empty($importData['errors'])) {
            $message .= sprintf(__(', %d errori'), count($importData['errors']));
        }

        $_SESSION['success'] = $message;
        if (!empty($importData['errors'])) {
            // Convert structured errors to display strings for the view.
            // Plain text: the view escapes each line when it prints it.
            $_SESSION['import_errors'] = array_map(function ($err) {
                if (is_array($err)) {
                    return sprintf(
                        'Riga %d (%s): %s',
                        $err['line'] ?? 0,
                        (string) ($err['title'] ?? 'LibraryThing'),
                        (string) ($err['message'] ?? '')
                    );
                }
                return (string) $err;
            }, $importData['errors']);
        }

        // Clear import session
        unset($_SESSION['librarything_import']);

        $response->getBody()->write(json_encode([
            'success' => true,
            'message' => $message,
            'redirect' => url('/admin/books/import/librarything')
        ], JSON_THROW_ON_ERROR));
        return $response->withHeader('Content-Type', 'application/json');
    }

    /**
     * Legacy process import (kept for backwards compatibility)
     * @deprecated Use prepareImport + processChunk instead
     */
    public function processImport(Request $request, Response $response, \mysqli $db): Response
    {
        // Redirect to new chunked processing
        return $this->prepareImport($request, $response);
    }

    /**
     * Detect if file is in LibraryThing format
     * Validates that all required columns used by the importer are present
     */
    private function isLibraryThingFormat(array $headers): bool
    {
        // Required columns that the importer expects
        $required = ['Book Id', 'Title', 'ISBNs', 'Primary Author'];

        // Normalize headers for case-insensitive comparison
        $normalizedHeaders = array_map(function($h) {
            return strtolower(trim($h));
        }, $headers);

        // Check that all required columns exist
        foreach ($required as $col) {
            $found = false;
            $normalizedCol = strtolower($col);

            foreach ($normalizedHeaders as $header) {
                if ($header === $normalizedCol) {
                    $found = true;
                    break;
                }
            }

            if (!$found) {
                return false;
            }
        }

        return true;
    }

    /**
     * Fix common UTF-8 encoding issues from LibraryThing export
     * Converts corrupted characters back to their correct form
     */
    private function fixUtf8Encoding(string $text): string
    {
        if (empty($text)) {
            return $text;
        }

        // Common replacements for double-encoded or corrupted UTF-8
        $replacements = [
            // ©♭ → é (e with acute accent)
            "\xC2\xA9\xE2\x99\xAD" => "\xC3\xA9",  // Pappé
            // ©¨ → è (e with grave accent)
            "\xC2\xA9\xC2\xA8" => "\xC3\xA8",
            // ©† → à (a with grave)
            "\xC2\xA9\xE2\x80\xA0" => "\xC3\xA0",
            // More common double-encoded patterns
            "Ã©" => "é",
            "Ã¨" => "è",
            "Ã " => "à",
            "Ã¹" => "ù",
            "Ã²" => "ò",
            "Ã¬" => "ì",
        ];

        $fixed = str_replace(array_keys($replacements), array_values($replacements), $text);

        // Ensure valid UTF-8
        if (!mb_check_encoding($fixed, 'UTF-8')) {
            $fixed = mb_convert_encoding($fixed, 'UTF-8', 'UTF-8');
        }

        return $fixed;
    }

    /**
     * Parse LibraryThing row to standard format
     */
    private function splitContributorList(string $value, string $pattern = '/\s*;\s*/u'): array
    {
        $parts = preg_split($pattern, trim($value)) ?: [];
        $parts = array_map(static fn(string $part): string => trim($part), $parts);
        return array_values(array_filter($parts, static fn(string $part): bool => $part !== ''));
    }

    /**
     * @return array{
     *   authors: list<string>,
     *   coauthors: list<string>,
     *   translators: list<string>,
     *   illustrators: list<string>,
     *   curators: list<string>,
     *   colorists: list<string>
     * }
     */
    private function classifySecondaryAuthors(string $authorsValue, string $rolesValue): array
    {
        $classified = [
            'authors' => [],
            'coauthors' => [],
            'translators' => [],
            'illustrators' => [],
            'curators' => [],
            'colorists' => [],
        ];
        $secondaryAuthors = $this->splitContributorList($authorsValue);
        $secondaryRoles = preg_split('/\s*;\s*/u', trim($rolesValue)) ?: [];

        foreach ($secondaryAuthors as $index => $rawSecondaryAuthor) {
            $secondaryAuthor = \App\Support\AuthorNormalizer::normalize($rawSecondaryAuthor);
            if ($secondaryAuthor === '') {
                continue;
            }

            $secondaryRole = mb_strtolower(trim((string) ($secondaryRoles[$index] ?? '')), 'UTF-8');
            $bucket = 'authors';
            if (str_contains($secondaryRole, 'co-author')
                || str_contains($secondaryRole, 'coauthor')
                || str_contains($secondaryRole, 'co-autore')
            ) {
                $bucket = 'coauthors';
            } elseif (str_contains($secondaryRole, 'translator') || str_contains($secondaryRole, 'traduttore')) {
                $bucket = 'translators';
            } elseif (str_contains($secondaryRole, 'illustrator') || str_contains($secondaryRole, 'illustratore')) {
                $bucket = 'illustrators';
            } elseif (str_contains($secondaryRole, 'colorist')
                || str_contains($secondaryRole, 'colourist')
                || str_contains($secondaryRole, 'colorista')
            ) {
                $bucket = 'colorists';
            } elseif (str_contains($secondaryRole, 'editor')
                || str_contains($secondaryRole, 'curator')
                || str_contains($secondaryRole, 'curatore')
            ) {
                $bucket = 'curators';
            }

            if (!in_array($secondaryAuthor, $classified[$bucket], true)) {
                $classified[$bucket][] = $secondaryAuthor;
            }
        }

        return $classified;
    }

    private function normalizeContributorField(?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        $normalized = [];
        foreach ($this->splitContributorList($value, '/\s*[;|]\s*/u') as $part) {
            // Written to the libri.* display cache only: whole-name quotes mean
            // exact spelling (#501) and stay on the value ContributorSync gets
            // from parseLibraryThingRow(), never in the stored text.
            $name = \App\Support\AuthorNormalizer::normalizeStored($part);
            if ($name !== '' && !in_array($name, $normalized, true)) {
                $normalized[] = $name;
            }
        }

        // Return ALL normalized names joined with '; ' — the legacy contributor
        // cache columns (libri.traduttore/illustratore/curatore) hold a '; '-joined
        // list of every role entity (the same separator ContributorSync and
        // BookRepository use). Returning only the first name dropped every
        // translator after the first, contradicting the full multi-name string
        // this same import hands to ContributorSync::syncImportedLegacyValues (#8).
        return $normalized === [] ? null : implode('; ', $normalized);
    }

    /**
     * Reverse the formula-injection escaping both LibraryThing exports apply
     * (a leading "'" so spreadsheets do not evaluate the cell). Without this,
     * an export->import round-trip stores that apostrophe in the title,
     * author and notes.
     */
    private static function unescapeFormula(string $value): string
    {
        return Csv::unescapeFormula($value);
    }

    private function parseLibraryThingRow(array $data): array
    {
        // Fix UTF-8 encoding issues in all string values, then undo the
        // export-side formula escaping (the exported file stays escaped).
        $data = array_map(function ($value) {
            return is_string($value) ? self::unescapeFormula($this->fixUtf8Encoding($value)) : $value;
        }, $data);

        $result = [];

        // Book ID
        $result['id'] = !empty($data['Book Id']) ? trim($data['Book Id']) : '';

        // Title
        $result['titolo'] = !empty($data['Title']) ? trim($data['Title']) : '';

        // Authors (combine primary and secondary, normalize names)
        $authors = [];
        if (!empty($data['Primary Author'])) {
            $authors[] = \App\Support\AuthorNormalizer::normalize(trim($data['Primary Author']));
        }
        if (!empty($data['Secondary Author'])) {
            $secondaryContributors = $this->classifySecondaryAuthors(
                (string) $data['Secondary Author'],
                (string) ($data['Secondary Author Roles'] ?? '')
            );
            foreach ($secondaryContributors['authors'] as $secondaryAuthor) {
                if (!in_array($secondaryAuthor, $authors, true)) {
                    $authors[] = $secondaryAuthor;
                }
            }
            foreach ([
                'coauthors' => 'co_autori',
                'translators' => 'traduttore',
                'illustrators' => 'illustratore',
                'curators' => 'curatore',
                'colorists' => 'colorista',
            ] as $bucket => $field) {
                if ($secondaryContributors[$bucket] !== []) {
                    $result[$field] = implode('; ', $secondaryContributors[$bucket]);
                }
            }
        }
        $result['autori'] = !empty($authors) ? implode('|', $authors) : '';

        // Publisher (parse from Publication field)
        if (!empty($data['Publication'])) {
            $result['editore'] = self::publisherFromPublication((string) $data['Publication']);
        }

        // Year - extract year (supports negative/BCE dates like "-500" and ISO dates like "2020-05-01")
        if (!empty($data['Date']) || (isset($data['Date']) && $data['Date'] === '0')) {
            $dateStr = trim((string) $data['Date']);
            if (preg_match('/^-?\d+$/', $dateStr)) {
                // Plain year (positive or negative)
                $result['anno_pubblicazione'] = (int) $dateStr;
            } elseif (preg_match('/(-?\d{1,4})/', $dateStr, $matches)) {
                // Extract year from date string
                $result['anno_pubblicazione'] = (int) $matches[1];
            }
        }

        // ISBNs
        $isbnField = !empty($data['ISBNs']) ? $data['ISBNs'] : ($data['ISBN'] ?? '');
        if (!empty($isbnField)) {
            $isbnField = trim($isbnField, '[]');
            $isbns = preg_split('/[,\s]+/', $isbnField);

            foreach ($isbns as $isbn) {
                $isbn = strtoupper(preg_replace('/[^0-9Xx]/', '', trim($isbn)));
                if (empty($isbn)) continue;

                if (strlen($isbn) === 13) {
                    if (empty($result['isbn13'])) {
                        $result['isbn13'] = $isbn;
                    }
                } elseif (strlen($isbn) === 10) {
                    if (empty($result['isbn10'])) {
                        $result['isbn10'] = $isbn;
                    }
                }
            }
        }

        // EAN/Barcode
        $result['ean'] = !empty($data['Barcode']) ? trim($data['Barcode']) : '';

        // Language (supports multi-language: "English, German" → "English, Deutsch")
        if (!empty($data['Languages'])) {
            $langMap = [
                'italian' => 'Italiano', 'english' => 'English', 'french' => 'Français',
                'german' => 'Deutsch', 'spanish' => 'Español', 'portuguese' => 'Português',
                'russian' => 'Русский', 'chinese' => '中文', 'japanese' => '日本語',
                'arabic' => 'العربية', 'dutch' => 'Nederlands', 'swedish' => 'Svenska',
                'norwegian' => 'Norsk', 'danish' => 'Dansk', 'finnish' => 'Suomi',
                'polish' => 'Polski', 'czech' => 'Čeština', 'hungarian' => 'Magyar',
                'romanian' => 'Română', 'greek' => 'Ελληνικά', 'turkish' => 'Türkçe',
                'hebrew' => 'עברית', 'hindi' => 'हिन्दी', 'korean' => '한국어',
                'thai' => 'ไทย', 'latin' => 'Latina',
            ];
            $parts = array_map('trim', explode(',', $data['Languages']));
            $mapped = [];
            foreach ($parts as $part) {
                if ($part === '') {
                    continue;
                }
                $lower = strtolower($part);
                $mapped[] = $langMap[$lower] ?? $lower;
            }
            $result['lingua'] = implode(', ', array_unique($mapped)) ?: null;
        }

        // Pages
        $result['numero_pagine'] = !empty($data['Page Count']) ? preg_replace('/[^0-9]/', '', $data['Page Count']) : '';

        // Description/Summary
        $result['descrizione'] = !empty($data['Summary']) ? trim($data['Summary']) : '';
        if (!empty($result['descrizione'])) {
            $plain = preg_replace('/<[^>]+>/', ' ', $result['descrizione']) ?? $result['descrizione'];
            $plain = html_entity_decode($plain, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $result['descrizione_plain'] = trim(preg_replace('/\s+/u', ' ', $plain) ?? $plain);
        }

        // Format/Media
        if (!empty($data['Media'])) {
            $mediaMap = [
                'libro cartaceo' => 'cartaceo',
                'copertina rigida' => 'cartaceo',
                'brossura' => 'cartaceo',
                'hardcover' => 'cartaceo',
                'paperback' => 'cartaceo',
                'ebook' => 'ebook',
                'audiobook' => 'audiolibro',
            ];
            $media = strtolower($data['Media']);
            foreach ($mediaMap as $key => $value) {
                if (str_contains($media, $key)) {
                    $result['formato'] = $value;
                    break;
                }
            }
            if (empty($result['formato'])) {
                $result['formato'] = 'cartaceo';
            }
        }

        // Infer tipo_media from Media field (null when empty to avoid overwriting)
        $mediaRaw = trim((string) ($data['Media'] ?? ''));
        $result['tipo_media'] = $mediaRaw !== '' ? \App\Support\MediaLabels::inferTipoMedia($mediaRaw) : null;

        // Genre/Subjects
        $result['genere'] = !empty($data['Subjects']) ? trim(explode(',', $data['Subjects'])[0]) : '';

        // Tags/Keywords
        $result['parole_chiave'] = !empty($data['Tags']) ? trim($data['Tags']) : '';

        // Subtitle: a column of our own exports. Sort Character is a position in the
        // title, never text to import.
        $result['sottotitolo'] = trim((string) ($data['Subtitle'] ?? ''));

        // Series → collana + numero_serie. Read only when the file has
        // the column.
        if (array_key_exists('Series', $data)) {
            $series = \App\Support\LibraryThingSeries::parse((string) $data['Series']);
            $result['collana'] = $series['name'];
            $result['numero_serie'] = $series['number'];
        }

        // Collections (LibraryThing categories, not actual book series - ignore or append to keywords)
        // Note: Collections like "Your library" are not useful, so we skip this field
        // If you want to import Collections, uncomment and map to parole_chiave:
        // if (!empty($data['Collections'])) {
        //     $result['parole_chiave'] .= (!empty($result['parole_chiave']) ? ', ' : '') . trim($data['Collections']);
        // }

        // Dewey Decimal and Description
        $result['classificazione_dewey'] = !empty($data['Dewey Decimal']) ? trim($data['Dewey Decimal']) : '';
        $result['dewey_wording'] = !empty($data['Dewey Wording']) ? trim($data['Dewey Wording']) : '';

        // Price
        if (!empty($data['List Price']) || !empty($data['Purchase Price'])) {
            $price = !empty($data['List Price']) ? $data['List Price'] : $data['Purchase Price'];
            $price = self::parseAmount($price);
            if ($price !== null) {
                $result['prezzo'] = $price;
            }
        }

        // Copies
        $result['copie_totali'] = !empty($data['Copies']) && is_numeric($data['Copies']) ? (int)$data['Copies'] : '1';

        // === LibraryThing Extended Fields (29 additional fields) ===

        // Review and Rating
        $result['review'] = !empty($data['Review']) ? trim($data['Review']) : '';
        $rating = !empty($data['Rating']) && is_numeric($data['Rating']) ? (int) $data['Rating'] : null;
        $result['rating'] = ($rating !== null && $rating >= 1 && $rating <= 5) ? $rating : null;
        $result['comment'] = !empty($data['Comment']) ? trim($data['Comment']) : '';
        $result['private_comment'] = !empty($data['Private Comment']) ? trim($data['Private Comment']) : '';

        // Physical Description
        $result['physical_description'] = !empty($data['Physical Description']) ? trim($data['Physical Description']) : '';

        // Weight → peso (native field)
        if (!empty($data['Weight'])) {
            $weight = trim($data['Weight']);
            // Try to extract numeric value (e.g., "1.2 kg" → 1.2)
            if (preg_match('/([0-9.]+)/', $weight, $matches)) {
                $result['peso'] = (float)$matches[1];
            }
        }

        // Dimensions → dimensioni (native field, combine height/thickness/length).
        // LibraryThing emits absurd precision (e.g. "8.267716527 inches"); round
        // each number to 2 decimals for readability, then hard-cap the combined
        // string to the column width (libri.dimensioni is varchar(50)) so an
        // over-long value can never abort the whole row with "Data too long".
        $roundDim = static function (string $v): string {
            return trim((string) preg_replace_callback(
                '/\d+\.\d+/',
                static fn(array $m): string => (string) round((float) $m[0], 2),
                $v
            ));
        };
        $dimensions = [];
        if (!empty($data['Height'])) $dimensions[] = 'H: ' . $roundDim((string) $data['Height']);
        if (!empty($data['Thickness'])) $dimensions[] = 'T: ' . $roundDim((string) $data['Thickness']);
        if (!empty($data['Length'])) $dimensions[] = 'L: ' . $roundDim((string) $data['Length']);
        // Our own exports write the whole text in Dimensions and leave the three
        // measures empty; LibraryThing repeats there the measures it has.
        if ($dimensions === [] && !empty($data['Dimensions'])) {
            $dimensions[] = trim($roundDim((string) $data['Dimensions']));
        }
        if (!empty($dimensions)) {
            $result['dimensioni'] = mb_substr(implode(' × ', $dimensions), 0, 50);
        }

        // Library Classifications
        $result['lccn'] = !empty($data['LCCN']) ? trim($data['LCCN']) : '';
        $result['lc_classification'] = !empty($data['LC Classification']) ? trim($data['LC Classification']) : '';
        $result['other_call_number'] = !empty($data['Other Call Number']) ? trim($data['Other Call Number']) : '';

        // Date Acquired → data_acquisizione (native field)
        if (!empty($data['Acquired'])) {
            $result['data_acquisizione'] = $this->parseDate($data['Acquired']);
        }

        // LibraryThing Entry Date
        $result['entry_date'] = !empty($data['Entry Date']) ? $this->parseDate($data['Entry Date']) : '';

        // Reading Date Tracking (LibraryThing only)
        $result['date_started'] = !empty($data['Date Started']) ? $this->parseDate($data['Date Started']) : '';
        $result['date_read'] = !empty($data['Date Read']) ? $this->parseDate($data['Date Read']) : '';

        // Catalog Identifiers
        $result['bcid'] = !empty($data['BCID']) ? trim($data['BCID']) : '';
        $result['oclc'] = !empty($data['OCLC']) ? trim($data['OCLC']) : '';
        $result['work_id'] = !empty($data['Work id']) ? trim($data['Work id']) : '';
        $result['issn'] = !empty($data['ISSN']) ? trim($data['ISSN']) : '';
        // Normalize ISSN to canonical XXXX-XXXX format or discard if malformed
        if (!empty($result['issn'])) {
            $issnCompact = strtoupper(str_replace('-', '', preg_replace('/\s+/', '', $result['issn'])));
            if (preg_match('/^\d{7}[\dX]$/', $issnCompact)) {
                $result['issn'] = substr($issnCompact, 0, 4) . '-' . substr($issnCompact, 4, 4);
            } else {
                $result['issn'] = null; // Don't expose malformed ISSN in JSON-LD/API
            }
        }

        // Languages
        $result['original_languages'] = !empty($data['Original Languages']) ? trim($data['Original Languages']) : '';

        // Acquisition Info
        $result['source'] = !empty($data['Source']) ? trim($data['Source']) : '';
        $result['from_where'] = !empty($data['From Where']) ? trim($data['From Where']) : '';

        // Lending Tracking
        $result['lending_patron'] = !empty($data['Lending Patron']) ? trim($data['Lending Patron']) : '';
        $result['lending_status'] = !empty($data['Lending Status']) ? trim($data['Lending Status']) : '';
        $result['lending_start'] = !empty($data['Lending Start']) ? $this->parseDate($data['Lending Start']) : '';
        $result['lending_end'] = !empty($data['Lending End']) ? $this->parseDate($data['Lending End']) : '';

        // Financial and Condition Fields
        // Note: Purchase Price already handled above in 'prezzo' field (native)

        // Current Value (LibraryThing only - different from purchase price)
        if (!empty($data['Value'])) {
            $value = self::parseAmount($data['Value']);
            if ($value !== null) {
                $result['value'] = $value;
            }
        }

        // Physical Condition
        $result['condition_lt'] = !empty($data['Condition']) ? trim($data['Condition']) : '';

        // What the file says nothing about: see keepingStoredColumns()
        $result['_keep_columns'] = [];
        foreach (self::FILE_COLUMNS as $column => $headers) {
            if (array_intersect_key(array_flip($headers), $data) === []) {
                $result['_keep_columns'][] = $column;
            }
        }
        // Nor does a date that is not one day ("2019", "03/04/2021"): the complete
        // date a book already has is better than none.
        foreach (['data_acquisizione', 'entry_date', 'date_started', 'date_read', 'lending_start', 'lending_end'] as $column) {
            if (array_key_exists($column, $result) && $result[$column] === null) {
                $result['_keep_columns'][] = $column;
            }
        }

        // Nor does an amount that is not a number ("gift")
        if (!isset($result['prezzo']) && (!empty($data['List Price']) || !empty($data['Purchase Price']))) {
            $result['_keep_columns'][] = 'prezzo';
        }
        if (!isset($result['value']) && !empty($data['Value'])) {
            $result['_keep_columns'][] = 'value';
        }

        return $result;
    }

    /**
     * The publisher in a Publication cell: "Publisher (Year), ...",
     * "City, Publisher, Year" or "Publisher, Year", the year also as "[2000]".
     * Anything else is taken whole.
     */
    private static function publisherFromPublication(string $publication): string
    {
        $publication = trim($publication);
        $year = '\[?\d{4}\]?(?!\d)';
        if (preg_match('/^(.+?)\s*\(' . $year . '\)/u', $publication, $m) && !preg_match('/,\s*' . $year . '\z/', $m[1])) {
            return trim($m[1]);
        }
        // The part before the first year, without the city when there is one
        if (preg_match('/,\s*(?!' . $year . '\s*,)([^,]+),\s*' . $year . '/u', $publication, $m)
            || preg_match('/^([^,]+),\s*' . $year . '/u', $publication, $m)) {
            return trim($m[1], " \t[]");
        }

        return $publication;
    }

    /**
     * A price as LibraryThing writes it, as a plain decimal number, or null.
     *
     * With both separators the last one is the decimal one ("1,234.56",
     * "1.234,56"), as in CsvImportController::validatePrice(). Commas followed by
     * groups of three digits are thousands ("1,234"): no price has three decimals.
     */
    private static function parseAmount(string $amount): ?string
    {
        // A currency abbreviation goes with its full stop: "Rs. 500" is not .500
        $amount = (string) preg_replace('/\p{L}+\.?/u', '', $amount);
        $amount = (string) preg_replace('/[^0-9,.]/', '', $amount);
        $lastComma = strrpos($amount, ',');
        $lastDot = strrpos($amount, '.');
        if ($lastComma !== false && $lastDot !== false) {
            $amount = $lastComma > $lastDot
                ? str_replace(',', '.', str_replace('.', '', $amount))
                : str_replace(',', '', $amount);
        } elseif (preg_match('/^[1-9]\d{0,2}(?:,\d{3})+\z/', $amount) || preg_match('/^[1-9]\d{0,2}(?:\.\d{3}){2,}\z/', $amount)) {
            $amount = str_replace([',', '.'], '', $amount);
        } else {
            $amount = str_replace(',', '.', $amount);
        }

        return is_numeric($amount) ? $amount : null;
    }

    /**
     * Parse date from LibraryThing format to MySQL DATE format
     *
     * Only a complete day is a date. A year, a year and a month, or a day and a
     * month that can be read in two orders ("03/04/2021") give null: strtotime()
     * would complete or choose, and store a day nobody wrote ("2019" is 20:19 of
     * today to it). LibraryThing exports ISO days, in brackets for Entry Date.
     *
     * @param string|int|float|null $dateString Date string in various formats
     * @return string|null MySQL DATE format (YYYY-MM-DD) or null
     */
    private function parseDate(string|int|float|null $dateString): ?string
    {
        $dateString = trim((string) ($dateString ?? ''), " \t\n\r\0\x0B[]");
        $day = static fn (int $year, int $month, int $day): ?string => checkdate($month, $day, $year)
            ? sprintf('%04d-%02d-%02d', $year, $month, $day)
            : null;

        // The whole cell: the first day of "2021/03/04 - 2021/05/06" is not its date.
        $time = '(?:[T\s]+\d{1,2}:\d{2}(?::\d{2}(?:\.\d+)?)?\s*(?:Z|[AP]M|[+-]\d{2}:?\d{2})?)?\z~i';

        // Year first: 2019-05-12, 2019/5/12 (a time may follow), 20190512
        if (preg_match('~^(\d{4})[-/.](\d{1,2})[-/.](\d{1,2})' . $time, $dateString, $m)
            || preg_match('/^(\d{4})(\d{2})(\d{2})\z/', $dateString, $m)) {
            return $day((int) $m[1], (int) $m[2], (int) $m[3]);
        }

        // Year last: only when day and month cannot be exchanged. With dots the
        // day comes first everywhere.
        if (preg_match('~^(\d{1,2})([-/.])(\d{1,2})\2(\d{4}|\d{2})' . $time, $dateString, $m)) {
            $year = (int) $m[4];
            if (strlen($m[4]) === 2) {
                $year += $year < 70 ? 2000 : 1900;
            }
            $dayFirst = $day($year, (int) $m[3], (int) $m[1]);
            $monthFirst = $m[2] === '.' ? null : $day($year, (int) $m[1], (int) $m[3]);
            if ($dayFirst !== null && $monthFirst !== null && $dayFirst !== $monthFirst) {
                return null;
            }
            return $dayFirst ?? $monthFirst;
        }

        // Month by name, with its day and its year: "May 12, 2019", "12 May 2019"
        if (preg_match('/\p{L}{3}/u', $dateString)
            && preg_match('/(?<!\d)\d{4}(?!\d)/', $dateString)
            && preg_match('/(?<![\d:])\d{1,2}(?![\d:])/', $dateString)) {
            $parts = date_parse($dateString);
            if ($parts['error_count'] === 0 && is_int($parts['year']) && is_int($parts['month']) && is_int($parts['day'])) {
                return $day($parts['year'], $parts['month'], $parts['day']);
            }
        }

        return null;
    }

    // Reuse methods from CsvImportController
    private function getOrCreatePublisher(\mysqli $db, string $name): array
    {
        // Same lookup as the book form: the exact spelling wins, and a name in
        // quotes reuses only that spelling (#501). The quotes are not stored.
        $existingId = (new \App\Models\PublisherRepository($db))->findByName($name);
        if ($existingId !== null) {
            return ['id' => $existingId, 'created' => false];
        }
        $name = \App\Support\ExactSearch::quotedValue($name) ?? $name;

        $stmt = $db->prepare("INSERT INTO editori (nome, created_at) VALUES (?, NOW())");
        $stmt->bind_param('s', $name);
        $stmt->execute();
        $insertId = $db->insert_id;
        $stmt->close();

        return ['id' => $insertId, 'created' => true];
    }

    private function getOrCreateAuthor(\mysqli $db, string $name): array
    {
        $authRepo = new \App\Models\AuthorRepository($db);
        // LibraryThing supplies a canonical author name, never a pseudonym key.
        $existingId = $authRepo->findByCanonicalName($name);
        if ($existingId) {
            return ['id' => $existingId, 'created' => false];
        }

        $newId = $authRepo->create([
            'nome' => $name,
            'pseudonimo' => '',
            'data_nascita' => null,
            'data_morte' => null,
            'nazionalita' => '',
            'biografia' => '',
            'sito_web' => ''
        ]);

        return ['id' => $newId, 'created' => true];
    }

    /**
     * The genre with this name. Under two parents it can exist twice, and the file
     * does not say which: the one the book already has wins, then the top-level
     * one, then the one under the oldest parent, so the choice never changes.
     */
    private function getGenreId(\mysqli $db, string $name, ?int $bookId = null): ?int
    {
        if (empty($name)) return null;

        $stmt = $db->prepare("
            SELECT g.id
            FROM generi g
            LEFT JOIN libri l ON l.genere_id = g.id AND l.id = ? AND l.deleted_at IS NULL
            WHERE g.nome = ?
            ORDER BY l.id IS NULL, g.parent_id, g.id
            LIMIT 1
        ");
        $stmt->bind_param('is', $bookId, $name);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return $row ? (int) $row['id'] : null;
    }

    /**
     * The catalogue book a row of the file refers to, or null for a new one.
     *
     * Identifiers first — ISBN-13, ISBN-10, EAN, then the ISBN in its other
     * form — because they say which book it is. The file's "Book Id" comes
     * after them and only counts together with the title: it is Pinakes' own
     * libri.id when the file is one of our exports (the round trip), but
     * in a real LibraryThing export it is LibraryThing's number, and one that
     * happens to equal a local id must not make the import overwrite an
     * unrelated book. A row still without a book is looked up by title and
     * first author.
     */
    private function findExistingBook(\mysqli $db, array $data): ?int
    {
        $this->log("[findExistingBook] Searching for book: " . json_encode([
            'id' => $data['id'] ?? null,
            'isbn13' => $data['isbn13'] ?? null,
            'isbn10' => $data['isbn10'] ?? null,
            'titolo' => $data['titolo'] ?? null
        ]));

        foreach (['isbn13', 'isbn10', 'ean'] as $column) {
            $value = trim((string) ($data[$column] ?? ''));
            if ($value === '') {
                continue;
            }
            $stmt = $db->prepare("SELECT id FROM libri WHERE {$column} = ? AND deleted_at IS NULL LIMIT 1");
            $stmt->bind_param('s', $value);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if ($row) {
                $this->log("[findExistingBook] Found by {$column}: {$row['id']}");
                return (int) $row['id'];
            }
        }

        $byOtherForm = $this->bookIdByOtherIsbnForm($db, $data);
        if ($byOtherForm !== null) {
            $this->log("[findExistingBook] Found by the other form of the ISBN: {$byOtherForm}");
            return $byOtherForm;
        }

        if (!empty($data['id']) && is_numeric($data['id'])) {
            $stmt = $db->prepare("SELECT id, titolo, isbn13, isbn10, ean FROM libri WHERE id = ? AND deleted_at IS NULL LIMIT 1");
            $id = (int) $data['id'];
            $stmt->bind_param('i', $id);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if ($row && self::sameTitle((string) $row['titolo'], (string) ($data['titolo'] ?? ''))
                && !self::conflictingIdentifiers($row, $data)) {
                $this->log("[findExistingBook] Found by ID + title: {$row['id']}");
                return (int) $row['id'];
            }
        }

        // Title and first author, as in the CSV import: without them a book that has
        // no identifier is inserted again every time its file is imported.
        // Not one that this same import has just written: two rows are two books.
        // Nor, for a row without identifiers, one that has them: it can be another
        // edition, and the update would write over it.
        $byTitle = $this->bookIdByTitleAndAuthor($db, $data, explode('|', (string) ($data['autori'] ?? ''))[0], false, $this->writtenBookIds);
        if ($byTitle !== null) {
            $this->log("[findExistingBook] Found by title + author: {$byTitle}");
        }
        return $byTitle;
    }

    /**
     * The id of another live book that already carries one of the row's
     * identifiers in the same column, or null. isbn13, isbn10 and ean are
     * UNIQUE: such a row cannot be stored as it is.
     */
    private function identifierOwnedByAnotherBook(\mysqli $db, array $data, ?int $ownBookId): ?int
    {
        foreach (['isbn13', 'isbn10', 'ean'] as $column) {
            $value = trim((string) ($data[$column] ?? ''));
            if ($value === '') {
                continue;
            }
            $stmt = $db->prepare("SELECT id FROM libri WHERE {$column} = ? AND id <> ? AND deleted_at IS NULL LIMIT 1");
            $exclude = $ownBookId ?? 0;
            $stmt->bind_param('si', $value, $exclude);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if ($row) {
                return (int) $row['id'];
            }
        }
        return null;
    }

    /**
     * The row's Book Id when the row carries no ISBN/EAN at all and that id is
     * a live book whose title differs from the row's, otherwise null. A row
     * WITH identifiers that match nothing is a different book (a LibraryThing
     * id that happens to equal a local one) and is created as usual.
     */
    private function bookIdWithAnotherTitle(\mysqli $db, array $data): ?int
    {
        foreach (['isbn13', 'isbn10', 'ean'] as $column) {
            if (trim((string) ($data[$column] ?? '')) !== '') {
                return null;
            }
        }
        if (empty($data['id']) || !is_numeric($data['id'])) {
            return null;
        }
        $id = (int) $data['id'];
        $stmt = $db->prepare("SELECT titolo FROM libri WHERE id = ? AND deleted_at IS NULL LIMIT 1");
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!is_array($row) || self::sameTitle((string) $row['titolo'], (string) ($data['titolo'] ?? ''))) {
            return null;
        }
        return $id;
    }

    /**
     * Start the transaction of a row, holding the lock of the set it belongs to.
     * The lock is taken first, so that what another import has just committed is
     * seen; the code is then read again in the transaction, whose first read fixes
     * what upsertBook() sees: a set recorded in between would be written unlocked.
     *
     * @param array<string, mixed> $data
     * @return string|null the lock, for SetVolumeRow::unlock()
     */
    private function beginRow(\mysqli $db, array $data): ?string
    {
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $code = $this->setCodeOfRow($db, $data, $this->writtenBookIds);
            $lock = $code !== null ? \App\Support\SetVolumeRow::lock($db, $code) : null;
            try {
                $db->begin_transaction();
                if ($this->setCodeOfRow($db, $data, $this->writtenBookIds) === $code) {
                    return $lock;
                }
                $db->rollback();
            } catch (\Throwable $e) {
                \App\Support\SetVolumeRow::unlock($db, $lock);
                throw $e;
            }
            \App\Support\SetVolumeRow::unlock($db, $lock);
        }
        throw new \RuntimeException('The multi-volume set of the row keeps changing.');
    }

    /**
     * @param array<string, mixed> $data
     * @return array{id: int, action: string, moved: list<string>} moved: the
     *         columns whose code turned out to be the ISBN of a set
     */
    private function upsertBook(\mysqli $db, array $data, ?int $editorId, ?int $genreId): array
    {
        // A row with the ISBN of a multi-volume set (#427): title and series
        // number say which volume it is, and the code goes to isbn_set.
        $setCode = $this->setCodeOfRow($db, $data, $this->writtenBookIds);
        $existingBookId = $setCode !== null
            ? $this->findVolume($db, $data, $setCode, true, $this->writtenBookIds)
            : $this->findExistingBook($db, $data);
        $moved = [];
        if ($setCode !== null) {
            [$data, $moved] = \App\Support\SetVolumeRow::withSharedCode($db, $data, $setCode, $existingBookId);
            // Where the volume has an ISBN of its own, that one stays.
            if (empty($data['isbn13']) && empty($data['isbn10']) && array_intersect($moved, ['isbn13', 'isbn10']) !== []) {
                $data['_keep_columns'][] = 'isbn13';
                $data['_keep_columns'][] = 'isbn10';
            }
            if (in_array('ean', $moved, true)) {
                $data['_keep_columns'][] = 'ean';
            }
        }

        // The row names an identifier another book already has (e.g. its
        // ISBN-13 is one title and its ISBN-10 another). The file is not
        // allowed to settle that by blanking the other book's identifier:
        // the row is refused and reported, the operator fixes the data.
        $ownerId = $this->identifierOwnedByAnotherBook($db, $data, $existingBookId);
        if ($ownerId !== null) {
            throw new \RuntimeException(sprintf(
                __('Riga non importata: ISBN o EAN già assegnato a un altro libro del catalogo (ID %d).'),
                $ownerId
            ));
        }

        // A row with no ISBN/EAN whose Book Id is a live book with another
        // title: the Book Id is its only key and the title does not confirm
        // it. Updating could overwrite an unrelated book, inserting would
        // silently duplicate this one (an export re-imported after fixing a
        // typo in the title). Refused and reported, like the case above.
        if ($existingBookId === null && $moved === []) {
            $conflictId = $this->bookIdWithAnotherTitle($db, $data);
            if ($conflictId !== null) {
                throw new \RuntimeException(sprintf(
                    __('Riga non importata: il Book Id %d corrisponde a un libro del catalogo con un altro titolo.'),
                    $conflictId
                ));
            }
        }

        if ($existingBookId !== null) {
            $this->log("[upsertBook] UPDATING existing book ID: $existingBookId");
            if ($genreId !== null) {
                $genreId = $this->getGenreId($db, (string) ($data['genere'] ?? ''), $existingBookId) ?? $genreId;
            } elseif (!empty($data['genere'])) {
                // A subject that is no genre of the catalogue says nothing about
                // the genre the book has.
                $data['_keep_columns'][] = 'genere_id';
            }
            $data = $this->withStoredSeriesNumber($db, $existingBookId, $data);
            $this->updateBook($db, $existingBookId, $data, $editorId, $genreId, $moved !== [] ? $setCode : null);
            // REG-2 (review): keep collane / libri_collane in sync the same
            // way CsvImportController::syncImportedSeries does, so LT-imported
            // books appear in /admin/series and getBookMemberships finds them.
            $this->syncSeriesAfterImport($db, $existingBookId, $data);
            return ['id' => $existingBookId, 'action' => 'updated', 'moved' => $moved];
        }

        $this->log("[upsertBook] INSERTING new book: {$data['titolo']}");
        $newBookId = $this->insertBook($db, $data, $editorId, $genreId);
        $this->syncSeriesAfterImport($db, $newBookId, $data);
        return ['id' => $newBookId, 'action' => 'created', 'moved' => $moved];
    }

    /**
     * An export leaves out a series number that could not be told from the name
     * ("speciale"). When the row is exactly what the export writes for this book,
     * the number it has stays.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function withStoredSeriesNumber(\mysqli $db, int $bookId, array $data): array
    {
        $name = trim((string) ($data['collana'] ?? ''));
        if ($name === '' || trim((string) ($data['numero_serie'] ?? '')) !== '') {
            return $data;
        }
        $stmt = $db->prepare('SELECT collana, numero_serie FROM libri WHERE id = ? AND deleted_at IS NULL LIMIT 1');
        $stmt->bind_param('i', $bookId);
        $stmt->execute();
        $stored = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $number = trim((string) ($stored['numero_serie'] ?? ''));
        if ($number !== '' && trim((string) ($stored['collana'] ?? '')) === $name
            && \App\Support\LibraryThingSeries::format($name, $number) === \App\Support\LibraryThingSeries::format($name, '')) {
            $data['numero_serie'] = $stored['numero_serie'];
        }
        return $data;
    }

    /**
     * REG-2 (review): mirror CsvImportController::syncImportedSeries — when
     * an import sets `libri.collana`, also create the matching collane row +
     * libri_collane membership. Keeps the legacy varchar and the M:N table
     * consistent so admin views surface the import.
     */
    private function syncSeriesAfterImport(\mysqli $db, int $bookId, array $data): void
    {
        if ($bookId <= 0) {
            return;
        }
        // A file without the column says nothing about the series; an empty cell
        // clears the main one.
        if (!array_key_exists('collana', $data)) {
            return;
        }
        $collana = trim((string) $data['collana']);
        $numeroSerie = trim((string) ($data['numero_serie'] ?? ''));
        // CR R8 #3: skip the membership sync when the book has been soft-
        // deleted concurrently (updateBook can land on a row with a non-NULL
        // deleted_at without raising). Without this guard we'd write
        // libri_collane rows for a tombstone, surfacing the book in series
        // listings even though it's hidden from the catalog.
        $stmtAlive = $db->prepare('SELECT 1 FROM libri WHERE id = ? AND deleted_at IS NULL LIMIT 1');
        if ($stmtAlive) {
            $stmtAlive->bind_param('i', $bookId);
            $stmtAlive->execute();
            $alive = (bool) $stmtAlive->get_result()->fetch_assoc();
            $stmtAlive->close();
            if (!$alive) {
                return;
            }
        }
        try {
            (new \App\Models\SeriesRepository($db))->syncBookMemberships(
                $bookId,
                $collana,
                $numeroSerie !== '' ? $numeroSerie : null,
                null // the file has one series: the others of the book stay
            );
        } catch (\Throwable $e) {
            \App\Support\SecureLogger::warning('[LT] series sync after import failed', [
                'book_id' => $bookId,
                'collana' => $collana,
                'error' => $e->getMessage(),
            ]);
            // As in the CSV import: the row is undone and reported, not left with
            // the book and its series in disagreement.
            throw $e;
        }
    }

    /**
     * Keep libri_editori in sync with a book's primary publisher (issue #143).
     *
     * LibraryThing import writes libri.editore_id directly (not via
     * BookRepository::syncPublishers()), which would otherwise leave the
     * multi-publisher junction out of step with the primary column.
     *
     * Replaces the primary slot (ordine 0) so the junction never disagrees with
     * libri.editore_id, while preserving co-publishers curated in the admin form
     * (ordine > 0). The previous additive INSERT IGNORE left three drifts behind
     * on an UPDATE: a changed publisher kept the old primary stale, a cleared
     * publisher kept the old primary forever, and a publisher that already
     * existed as a co-publisher was never promoted to ordine 0. Non-destructive
     * on error (INSERT prepared before the DELETE) and a no-op on pre-migration
     * installs.
     */
    private function syncPrimaryPublisherJunction(\mysqli $db, int $bookId, ?int $editoreId): void
    {
        $editoreId = (int) $editoreId;
        if ($bookId <= 0) {
            return;
        }
        if (!\App\Support\SchemaInfo::hasLibriEditori($db)) {
            return;
        }

        // Prepare the upsert BEFORE the DELETE so a prepare failure can never
        // leave the primary slot wiped (mirrors BookRepository::syncPublishers()).
        $insert = null;
        if ($editoreId > 0) {
            $insert = $db->prepare('INSERT INTO libri_editori (libro_id, editore_id, ordine) VALUES (?, ?, 0) ON DUPLICATE KEY UPDATE ordine = 0');
            if ($insert === false) {
                return;
            }
        }

        $del = $db->prepare('DELETE FROM libri_editori WHERE libro_id = ? AND ordine = 0');
        if ($del === false) {
            if ($insert !== null) {
                $insert->close();
            }
            return;
        }
        $del->bind_param('i', $bookId);
        $del->execute();
        $del->close();

        if ($insert === null) {
            return; // publisher cleared — primary slot emptied, co-publishers kept
        }
        $insert->bind_param('ii', $bookId, $editoreId);
        $insert->execute();
        $insert->close();
    }

    /**
     * The UPDATE with the columns the file does not carry assigned to themselves:
     * an update must not erase what the file cannot say. The placeholders stay
     * where they are, so the list of parameters does not change.
     *
     * @param array<string, mixed> $data
     */
    private static function keepingStoredColumns(string $sql, array $data): string
    {
        foreach ($data['_keep_columns'] ?? [] as $column) {
            $sql = (string) preg_replace('/\b' . $column . ' = (COALESCE\([^)]*\)|\?)/', "{$column} = IF(TRUE, {$column}, $1)", $sql);
        }
        return $sql;
    }

    private function updateBook(\mysqli $db, int $bookId, array $data, ?int $editorId, ?int $genreId, ?string $setCode = null): void
    {
        $activityBefore = \App\Support\ActivityLog::loadBookSnapshot($db, $bookId);
        $stmt = $db->prepare('SELECT isbn10, isbn13 FROM libri WHERE id = ? AND deleted_at IS NULL LIMIT 1');
        $stmt->bind_param('i', $bookId);
        $stmt->execute();
        $stored = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        [$data['isbn10'], $data['isbn13']] = self::withStoredIsbnForm(
            !empty($data['isbn10']) ? (string) $data['isbn10'] : null,
            !empty($data['isbn13']) ? (string) $data['isbn13'] : null,
            is_array($stored) ? $stored : []
        );
        // Check if LibraryThing plugin is installed
        $hasLTFields = \App\Support\LibraryThingInstaller::isInstalled($db);

        // Check if descrizione_plain column exists (cached per controller instance)
        $hasDescPlain = $this->hasDescrizionePlainColumn($db);
        $descPlainSet = $hasDescPlain ? ', descrizione_plain = ?' : '';

        // Check if tipo_media column exists (cached per controller instance)
        $hasTipoMedia = $this->hasTipoMediaColumn($db);
        $tipoMediaSet = $hasTipoMedia ? ', tipo_media = COALESCE(?, tipo_media)' : '';

        if ($hasLTFields) {
            // Full update with all LibraryThing fields
            $stmt = $db->prepare(self::keepingStoredColumns("
                UPDATE libri SET
                    isbn10 = ?, isbn13 = ?, ean = ?, titolo = ?, sottotitolo = ?,
                    anno_pubblicazione = ?, lingua = ?, edizione = ?, numero_pagine = ?,
                    genere_id = ?, descrizione = ?{$descPlainSet}, formato = ?{$tipoMediaSet}, prezzo = ?, editore_id = ?,
                    collana = ?, numero_serie = ?, traduttore = ?, parole_chiave = ?,
                    classificazione_dewey = ?, peso = ?, dimensioni = ?, data_acquisizione = ?,
                    review = ?, rating = ?, comment = ?, private_comment = ?,
                    physical_description = ?,
                    dewey_wording = ?, lccn = ?, lc_classification = ?, other_call_number = ?,
                    date_started = ?, date_read = ?,
                    bcid = ?, oclc = ?, work_id = ?, issn = ?,
                    original_languages = ?, source = ?, from_where = ?,
                    lending_patron = ?, lending_status = ?, lending_start = ?, lending_end = ?,
                    value = ?, condition_lt = ?, entry_date = ?,
                    updated_at = NOW()
                WHERE id = ? AND deleted_at IS NULL
            ", $data));

            $traduttore = $this->normalizeContributorField($data['traduttore'] ?? null);

            $params = [
                !empty($data['isbn10']) ? $data['isbn10'] : null,
                !empty($data['isbn13']) ? $data['isbn13'] : null,
                !empty($data['ean']) ? $data['ean'] : null,
                $data['titolo'],
                !empty($data['sottotitolo']) ? $data['sottotitolo'] : null,
                !empty($data['anno_pubblicazione']) ? (int) $data['anno_pubblicazione'] : null,
                !empty($data['lingua']) ? $data['lingua'] : 'italiano',
                !empty($data['edizione']) ? $data['edizione'] : null,
                !empty($data['numero_pagine']) ? (int) $data['numero_pagine'] : null,
                $genreId,
                !empty($data['descrizione']) ? $data['descrizione'] : null,
            ];
            if ($hasDescPlain) {
                $params[] = !empty($data['descrizione_plain']) ? $data['descrizione_plain'] : null;
            }
            $tipoMedia = $hasTipoMedia ? \App\Support\MediaLabels::normalizeTipoMedia($data['tipo_media'] ?? null) : null;
            $params[] = !empty($data['formato']) ? $data['formato'] : (empty($tipoMedia) || $tipoMedia === 'libro' ? 'cartaceo' : null);
            if ($hasTipoMedia) {
                $params[] = $tipoMedia;
            }
            $params = array_merge($params, [
                !empty($data['prezzo']) ? (float) str_replace(',', '.', $data['prezzo']) : null,
                $editorId,
                !empty($data['collana']) ? $data['collana'] : null,
                trim((string) ($data['numero_serie'] ?? '')) !== '' ? $data['numero_serie'] : null,
                $traduttore,
                !empty($data['parole_chiave']) ? $data['parole_chiave'] : null,
                !empty($data['classificazione_dewey']) ? $data['classificazione_dewey'] : null,
                // Native fields from LibraryThing mapping
                !empty($data['peso']) ? (float) $data['peso'] : null,
                !empty($data['dimensioni']) ? $data['dimensioni'] : null,
                !empty($data['data_acquisizione']) ? $data['data_acquisizione'] : null,
                // LibraryThing-specific fields (25 unique fields)
                !empty($data['review']) ? $data['review'] : null,
                !empty($data['rating']) ? (int) $data['rating'] : null,
                !empty($data['comment']) ? $data['comment'] : null,
                !empty($data['private_comment']) ? $data['private_comment'] : null,
                !empty($data['physical_description']) ? $data['physical_description'] : null,
                !empty($data['dewey_wording']) ? $data['dewey_wording'] : null,
                !empty($data['lccn']) ? $data['lccn'] : null,
                !empty($data['lc_classification']) ? $data['lc_classification'] : null,
                !empty($data['other_call_number']) ? $data['other_call_number'] : null,
                !empty($data['date_started']) ? $data['date_started'] : null,
                !empty($data['date_read']) ? $data['date_read'] : null,
                !empty($data['bcid']) ? $data['bcid'] : null,
                !empty($data['oclc']) ? $data['oclc'] : null,
                !empty($data['work_id']) ? $data['work_id'] : null,
                !empty($data['issn']) ? $data['issn'] : null,
                !empty($data['original_languages']) ? $data['original_languages'] : null,
                !empty($data['source']) ? $data['source'] : null,
                !empty($data['from_where']) ? $data['from_where'] : null,
                !empty($data['lending_patron']) ? $data['lending_patron'] : null,
                !empty($data['lending_status']) ? $data['lending_status'] : null,
                !empty($data['lending_start']) ? $data['lending_start'] : null,
                !empty($data['lending_end']) ? $data['lending_end'] : null,
                !empty($data['value']) ? (float) str_replace(',', '.', $data['value']) : null,
                !empty($data['condition_lt']) ? $data['condition_lt'] : null,
                !empty($data['entry_date']) ? $data['entry_date'] : null,
                $bookId
            ]);

            $stmt->bind_param($this->inferBindTypes($params), ...$params);
        } else {
            // Basic update without LibraryThing fields (plugin not installed)
            $stmt = $db->prepare(self::keepingStoredColumns("
                UPDATE libri SET
                    isbn10 = ?, isbn13 = ?, ean = ?, titolo = ?, sottotitolo = ?,
                    anno_pubblicazione = ?, lingua = ?, edizione = ?, numero_pagine = ?,
                    genere_id = ?, descrizione = ?{$descPlainSet}, formato = ?{$tipoMediaSet}, prezzo = ?, editore_id = ?,
                    collana = ?, numero_serie = ?, traduttore = ?, parole_chiave = ?,
                    classificazione_dewey = ?, updated_at = NOW()
                WHERE id = ? AND deleted_at IS NULL
            ", $data));

            $traduttore = $this->normalizeContributorField($data['traduttore'] ?? null);

            $params = [
                !empty($data['isbn10']) ? $data['isbn10'] : null,
                !empty($data['isbn13']) ? $data['isbn13'] : null,
                !empty($data['ean']) ? $data['ean'] : null,
                $data['titolo'],
                !empty($data['sottotitolo']) ? $data['sottotitolo'] : null,
                !empty($data['anno_pubblicazione']) ? (int) $data['anno_pubblicazione'] : null,
                !empty($data['lingua']) ? $data['lingua'] : 'italiano',
                !empty($data['edizione']) ? $data['edizione'] : null,
                !empty($data['numero_pagine']) ? (int) $data['numero_pagine'] : null,
                $genreId,
                !empty($data['descrizione']) ? $data['descrizione'] : null,
            ];
            if ($hasDescPlain) {
                $params[] = !empty($data['descrizione_plain']) ? $data['descrizione_plain'] : null;
            }
            $tipoMedia = $hasTipoMedia ? \App\Support\MediaLabels::normalizeTipoMedia($data['tipo_media'] ?? null) : null;
            $params[] = !empty($data['formato']) ? $data['formato'] : (empty($tipoMedia) || $tipoMedia === 'libro' ? 'cartaceo' : null);
            if ($hasTipoMedia) {
                $params[] = $tipoMedia;
            }
            $params = array_merge($params, [
                !empty($data['prezzo']) ? (float) str_replace(',', '.', $data['prezzo']) : null,
                $editorId,
                !empty($data['collana']) ? $data['collana'] : null,
                trim((string) ($data['numero_serie'] ?? '')) !== '' ? $data['numero_serie'] : null,
                $traduttore,
                !empty($data['parole_chiave']) ? $data['parole_chiave'] : null,
                !empty($data['classificazione_dewey']) ? $data['classificazione_dewey'] : null,
                $bookId
            ]);

            $stmt->bind_param($this->inferBindTypes($params), ...$params);
        }

        $stmt->execute();
        $affectedRows = $stmt->affected_rows;
        $stmt->close();
        if (!in_array('editore_id', $data['_keep_columns'] ?? [], true)) {
            $this->syncPrimaryPublisherJunction($db, $bookId, $editorId);
        }

        // affected_rows=0 can mean unchanged data OR soft-deleted row — check explicitly
        if ($affectedRows === 0) {
            $checkStmt = $db->prepare("SELECT 1 FROM libri WHERE id = ? AND deleted_at IS NULL LIMIT 1");
            if ($checkStmt) {
                $checkStmt->bind_param('i', $bookId);
                $checkStmt->execute();
                $checkStmt->store_result();
                $stillExists = $checkStmt->num_rows === 1;
                $checkStmt->close();

                if (!$stillExists) {
                    // Soft-deleted mid-import — previously this raised a
                    // RuntimeException, which tore down the whole batch on
                    // any concurrent admin delete. The UPDATE already
                    // filtered `deleted_at IS NULL`, so there are no side
                    // effects on the target row; log and skip so the rest
                    // of the batch continues.
                    \App\Support\SecureLogger::debug(
                        '[LibraryThingImport] Book soft-deleted during import — update skipped',
                        ['book_id' => $bookId]
                    );
                    return;
                }
            }
            // If row exists but unchanged, that's fine — continue
        }
        if ($setCode !== null) {
            \App\Support\SetVolumeRow::store($db, $bookId, $setCode);
        }

        $activityAfter = \App\Support\ActivityLog::loadBookSnapshot($db, $bookId);
        \App\Support\ActivityLog::recordBookEvent(
            $db,
            $bookId,
            'aggiornamento',
            'import',
            'import.updated',
            $activityBefore,
            $activityAfter,
            bookTitle: (string) ($activityAfter['titolo'] ?? $activityBefore['titolo'] ?? ''),
            source: 'librarything'
        );
    }

    private function insertBook(\mysqli $db, array $data, ?int $editorId, ?int $genreId): int
    {
        // Check if LibraryThing plugin is installed
        $hasLTFields = \App\Support\LibraryThingInstaller::isInstalled($db);

        // Check if descrizione_plain column exists (cached per controller instance)
        $hasDescPlain = $this->hasDescrizionePlainColumn($db);
        $descPlainCol = $hasDescPlain ? ', descrizione_plain' : '';
        $descPlainVal = $hasDescPlain ? ', ?' : '';

        // Check if tipo_media column exists (cached per controller instance)
        $hasTipoMedia = $this->hasTipoMediaColumn($db);
        $tipoMediaCol = $hasTipoMedia ? ', tipo_media' : '';
        $tipoMediaVal = $hasTipoMedia ? ', ?' : '';

        // A LibraryThing import is always an owned holding — this controller
        // has no notion of a request — so both statements below stamp
        // catalogued_at unconditionally. See BookVisibility::catalogueBirth().
        [$cataloguedCol, $cataloguedVal] = \App\Support\BookVisibility::catalogueBirth($db);

        $copie = !empty($data['copie_totali']) ? (int) $data['copie_totali'] : 1;
        if ($copie < 1) {
            $copie = 1;
        } elseif ($copie > 100) {
            $copie = 100;
        }

        if ($hasLTFields) {
            // Full insert with all LibraryThing fields (25 unique LT + native fields)
            $stmt = $db->prepare("
                INSERT INTO libri (
                    isbn10, isbn13, ean, titolo, sottotitolo, anno_pubblicazione,
                    lingua, edizione, numero_pagine, genere_id, descrizione{$descPlainCol}, formato{$tipoMediaCol},
                    prezzo, copie_totali, copie_disponibili, editore_id, collana,
                    numero_serie, traduttore, parole_chiave, classificazione_dewey,
                    peso, dimensioni, data_acquisizione,
                    review, rating, comment, private_comment,
                    physical_description,
                    dewey_wording, lccn, lc_classification, other_call_number,
                    date_started, date_read,
                    bcid, oclc, work_id, issn,
                    original_languages, source, from_where,
                    lending_patron, lending_status, lending_start, lending_end,
                    value, condition_lt, entry_date,
                    stato, created_at{$cataloguedCol}
                ) VALUES (
                    ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?{$descPlainVal}, ?{$tipoMediaVal}, ?, ?, ?, ?, ?, ?, ?, ?, ?,
                    ?, ?, ?,
                    ?, ?, ?, ?,
                    ?,
                    ?, ?, ?, ?,
                    ?, ?,
                    ?, ?, ?, ?,
                    ?, ?, ?,
                    ?, ?, ?, ?,
                    ?, ?, ?,
                    'disponibile', NOW(){$cataloguedVal}
                )
            ");

            $traduttore = $this->normalizeContributorField($data['traduttore'] ?? null);

            $params = [
                !empty($data['isbn10']) ? $data['isbn10'] : null,
                !empty($data['isbn13']) ? $data['isbn13'] : null,
                !empty($data['ean']) ? $data['ean'] : null,
                $data['titolo'],
                !empty($data['sottotitolo']) ? $data['sottotitolo'] : null,
                !empty($data['anno_pubblicazione']) ? (int) $data['anno_pubblicazione'] : null,
                !empty($data['lingua']) ? $data['lingua'] : 'italiano',
                !empty($data['edizione']) ? $data['edizione'] : null,
                !empty($data['numero_pagine']) ? (int) $data['numero_pagine'] : null,
                $genreId,
                !empty($data['descrizione']) ? $data['descrizione'] : null,
            ];
            if ($hasDescPlain) {
                $params[] = !empty($data['descrizione_plain']) ? $data['descrizione_plain'] : null;
            }
            $tipoMedia = $hasTipoMedia ? \App\Support\MediaLabels::resolveTipoMedia($data['formato'] ?? null, $data['tipo_media'] ?? null) : null;
            $formato = !empty($data['formato']) ? $data['formato'] : (empty($tipoMedia) || $tipoMedia === 'libro' ? 'cartaceo' : null);
            $params[] = $formato;
            if ($hasTipoMedia) {
                $params[] = $tipoMedia;
            }
            $params = array_merge($params, [
                !empty($data['prezzo']) ? (float) str_replace(',', '.', $data['prezzo']) : null,
                $copie,
                $copie,
                $editorId,
                !empty($data['collana']) ? $data['collana'] : null,
                trim((string) ($data['numero_serie'] ?? '')) !== '' ? $data['numero_serie'] : null,
                $traduttore,
                !empty($data['parole_chiave']) ? $data['parole_chiave'] : null,
                !empty($data['classificazione_dewey']) ? $data['classificazione_dewey'] : null,
                // Native fields from LibraryThing mapping
                !empty($data['peso']) ? (float) $data['peso'] : null,
                !empty($data['dimensioni']) ? $data['dimensioni'] : null,
                !empty($data['data_acquisizione']) ? $data['data_acquisizione'] : null,
                // LibraryThing unique fields (25)
                !empty($data['review']) ? $data['review'] : null,
                !empty($data['rating']) ? (int) $data['rating'] : null,
                !empty($data['comment']) ? $data['comment'] : null,
                !empty($data['private_comment']) ? $data['private_comment'] : null,
                !empty($data['physical_description']) ? $data['physical_description'] : null,
                !empty($data['dewey_wording']) ? $data['dewey_wording'] : null,
                !empty($data['lccn']) ? $data['lccn'] : null,
                !empty($data['lc_classification']) ? $data['lc_classification'] : null,
                !empty($data['other_call_number']) ? $data['other_call_number'] : null,
                !empty($data['date_started']) ? $data['date_started'] : null,
                !empty($data['date_read']) ? $data['date_read'] : null,
                !empty($data['bcid']) ? $data['bcid'] : null,
                !empty($data['oclc']) ? $data['oclc'] : null,
                !empty($data['work_id']) ? $data['work_id'] : null,
                !empty($data['issn']) ? $data['issn'] : null,
                !empty($data['original_languages']) ? $data['original_languages'] : null,
                !empty($data['source']) ? $data['source'] : null,
                !empty($data['from_where']) ? $data['from_where'] : null,
                !empty($data['lending_patron']) ? $data['lending_patron'] : null,
                !empty($data['lending_status']) ? $data['lending_status'] : null,
                !empty($data['lending_start']) ? $data['lending_start'] : null,
                !empty($data['lending_end']) ? $data['lending_end'] : null,
                !empty($data['value']) ? (float) str_replace(',', '.', $data['value']) : null,
                !empty($data['condition_lt']) ? $data['condition_lt'] : null,
                !empty($data['entry_date']) ? $data['entry_date'] : null
            ]);

            $stmt->bind_param($this->inferBindTypes($params), ...$params);
        } else {
            // Basic insert without LibraryThing fields (plugin not installed)
            $stmt = $db->prepare("
                INSERT INTO libri (
                    isbn10, isbn13, ean, titolo, sottotitolo, anno_pubblicazione,
                    lingua, edizione, numero_pagine, genere_id, descrizione{$descPlainCol}, formato{$tipoMediaCol},
                    prezzo, copie_totali, copie_disponibili, editore_id, collana,
                    numero_serie, traduttore, parole_chiave, classificazione_dewey,
                    stato, created_at{$cataloguedCol}
                ) VALUES (
                    ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?{$descPlainVal}, ?{$tipoMediaVal}, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'disponibile', NOW(){$cataloguedVal}
                )
            ");

            $traduttore = $this->normalizeContributorField($data['traduttore'] ?? null);

            $params = [
                !empty($data['isbn10']) ? $data['isbn10'] : null,
                !empty($data['isbn13']) ? $data['isbn13'] : null,
                !empty($data['ean']) ? $data['ean'] : null,
                $data['titolo'],
                !empty($data['sottotitolo']) ? $data['sottotitolo'] : null,
                !empty($data['anno_pubblicazione']) ? (int) $data['anno_pubblicazione'] : null,
                !empty($data['lingua']) ? $data['lingua'] : 'italiano',
                !empty($data['edizione']) ? $data['edizione'] : null,
                !empty($data['numero_pagine']) ? (int) $data['numero_pagine'] : null,
                $genreId,
                !empty($data['descrizione']) ? $data['descrizione'] : null,
            ];
            if ($hasDescPlain) {
                $params[] = !empty($data['descrizione_plain']) ? $data['descrizione_plain'] : null;
            }
            $tipoMedia = $hasTipoMedia ? \App\Support\MediaLabels::resolveTipoMedia($data['formato'] ?? null, $data['tipo_media'] ?? null) : null;
            $formato = !empty($data['formato']) ? $data['formato'] : (empty($tipoMedia) || $tipoMedia === 'libro' ? 'cartaceo' : null);
            $params[] = $formato;
            if ($hasTipoMedia) {
                $params[] = $tipoMedia;
            }
            $params = array_merge($params, [
                !empty($data['prezzo']) ? (float) str_replace(',', '.', $data['prezzo']) : null,
                $copie,
                $copie,
                $editorId,
                !empty($data['collana']) ? $data['collana'] : null,
                trim((string) ($data['numero_serie'] ?? '')) !== '' ? $data['numero_serie'] : null,
                $traduttore,
                !empty($data['parole_chiave']) ? $data['parole_chiave'] : null,
                !empty($data['classificazione_dewey']) ? $data['classificazione_dewey'] : null
            ]);

            $stmt->bind_param($this->inferBindTypes($params), ...$params);
        }

        $stmt->execute();
        $bookId = $db->insert_id;
        $stmt->close();
        if (!empty($data['isbn_set'])) {
            \App\Support\SetVolumeRow::store($db, (int) $bookId, (string) $data['isbn_set']);
        }
        $this->syncPrimaryPublisherJunction($db, $bookId, $editorId);

        // Create physical copies
        $copyRepo = new \App\Models\CopyRepository($db);
        $isbn13 = !empty($data['isbn13']) ? $data['isbn13'] : null;
        $isbn10 = !empty($data['isbn10']) ? $data['isbn10'] : null;
        $baseInventario = $isbn13 ?: ($isbn10 ?: "LIB-{$bookId}");

        for ($i = 1; $i <= $copie; $i++) {
            $candidato = $copie > 1 ? "{$baseInventario}-C{$i}" : $baseInventario;

            // Ensure unique numero_inventario (may collide with previous imports)
            $numeroInventario = $candidato;
            $suffix = 2;
            $maxAttempts = 1000;
            while ($this->inventoryNumberExists($db, $numeroInventario) && $suffix <= $maxAttempts) {
                $numeroInventario = "{$candidato}-{$suffix}";
                $suffix++;
            }
            if ($suffix > $maxAttempts) {
                throw new \RuntimeException("Impossibile generare numero inventario unico per: {$candidato}");
            }

            $note = $copie > 1 ? sprintf(__("Copia %d di %d"), $i, $copie) : null;
            $copyRepo->create($bookId, $numeroInventario, 'disponibile', $note);
        }

        $integrity = new \App\Support\DataIntegrity($db);
        if (!$integrity->recalculateBookAvailability($bookId, insideTransaction: true)) {
            throw new \RuntimeException(__('Impossibile ricalcolare la disponibilità del libro importato'));
        }

        $activityAfter = \App\Support\ActivityLog::loadBookSnapshot($db, $bookId);
        \App\Support\ActivityLog::recordBookEvent(
            $db,
            $bookId,
            'inserimento',
            'import',
            'import.created',
            [],
            $activityAfter,
            bookTitle: (string) ($activityAfter['titolo'] ?? $data['titolo'] ?? ''),
            source: 'librarything'
        );

        return $bookId;
    }

    /**
     * Check if a numero_inventario already exists in the copie table.
     */
    private function inventoryNumberExists(\mysqli $db, string $numero): bool
    {
        $stmt = $db->prepare("SELECT 1 FROM copie WHERE numero_inventario = ? LIMIT 1");
        $stmt->bind_param('s', $numero);
        $stmt->execute();
        $stmt->store_result();
        $exists = $stmt->num_rows > 0;
        $stmt->close();
        return $exists;
    }

    /**
     * Infer mysqli bind types from runtime values to keep bind_param strings in sync.
     *
     * @param array<int, mixed> $params
     */
    private function inferBindTypes(array $params): string
    {
        $types = '';

        foreach ($params as $param) {
            if (is_int($param)) {
                $types .= 'i';
            } elseif (is_float($param)) {
                $types .= 'd';
            } else {
                $types .= 's';
            }
        }

        return $types;
    }

    private function scrapeBookData(string $isbn): array
    {
        // Single attempt during bulk import: retries with exponential backoff
        // (up to ~24s/book) are what pushed chunk requests past the timeout.
        return \App\Support\ScrapingService::scrapeBookData($isbn, 1, 'LibraryThing Import');
    }

    /** The local URL of a scraped cover once downloaded. Separate so a test can stand in for the network. */
    protected function downloadScrapedCover(string $imageUrl): string
    {
        return (new \App\Controllers\CoverController())->downloadFromUrl($imageUrl)['file_url'];
    }

    /** Fill the cover and the description a scraped record has and the book lacks. */
    private function enrichBookWithScrapedData(\mysqli $db, int $bookId, array $csvData, array $scrapedData): void
    {
        $activityBefore = \App\Support\ActivityLog::loadBookSnapshot($db, $bookId);
        $updates = [];
        $params = [];
        $types = '';

        // Scraping only fills what is missing. The file never carries a cover and
        // may have no Summary column, so the stored values are what says whether
        // they are missing: a book the import updated may already have them.
        $storedStmt = $db->prepare("SELECT copertina_url, descrizione FROM libri WHERE id = ? AND deleted_at IS NULL LIMIT 1");
        $storedStmt->bind_param('i', $bookId);
        $storedStmt->execute();
        $stored = $storedStmt->get_result()->fetch_assoc() ?: [];
        $storedStmt->close();
        $hasCover = (string) ($stored['copertina_url'] ?? '') !== '';

        // Download and save cover image if available
        if (!$hasCover && !empty($scrapedData['image'])) {
            try {
                $coverUrl = $this->downloadScrapedCover((string) $scrapedData['image']);

                if ($coverUrl !== '') {
                    $updates[] = 'copertina_url = ?';
                    $params[] = $coverUrl;
                    $types .= 's';
                }
            } catch (\Throwable $e) {
                \App\Support\SecureLogger::error('[LT Import] Cover download failed', ['book_id' => $bookId, 'error' => $e->getMessage()]);
            }
        }

        if (empty($csvData['descrizione']) && empty($stored['descrizione']) && !empty($scrapedData['description'])) {
            $description = $scrapedData['description'];
            $updates[] = 'descrizione = ?';
            $params[] = $description;
            $types .= 's';

            // Also generate descrizione_plain for the new LIKE search paths
            if ($this->hasDescrizionePlainColumn($db)) {
                $plain = preg_replace('/<[^>]+>/', ' ', $description) ?? $description;
                $plain = html_entity_decode($plain, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $updates[] = 'descrizione_plain = ?';
                $params[] = trim(preg_replace('/\s+/u', ' ', $plain) ?? $plain);
                $types .= 's';
            }
        }

        if (!empty($updates)) {
            $sql = "UPDATE libri SET " . implode(', ', $updates) . " WHERE id = ? AND deleted_at IS NULL";
            $params[] = $bookId;
            $types .= 'i';

            $stmt = $db->prepare($sql);
            $stmt->bind_param($types, ...$params);
            $stmt->execute();
            $stmt->close();
        }

        $activityAfter = \App\Support\ActivityLog::loadBookSnapshot($db, $bookId);
        if ($activityBefore !== $activityAfter) {
            \App\Support\ActivityLog::recordBookEvent(
                $db,
                $bookId,
                'aggiornamento',
                'enrich',
                'enrich.updated',
                $activityBefore,
                $activityAfter,
                bookTitle: (string) ($activityAfter['titolo'] ?? $activityBefore['titolo'] ?? ''),
                source: 'librarything_scraping'
            );
        }
    }

    /**
     * Get import progress (AJAX endpoint)
     */
    public function getProgress(Request $request, Response $response): Response
    {
        $progress = $_SESSION['librarything_import'] ?? [
            'status' => 'idle',
            'current_row' => 0,
            'total_rows' => 0,
            'imported' => 0,
            'updated' => 0
        ];

        $response->getBody()->write(json_encode($progress, JSON_THROW_ON_ERROR));
        return $response->withHeader('Content-Type', 'application/json');
    }

    /**
     * Export books to LibraryThing-compatible TSV format
     */
    public function exportToLibraryThing(Request $request, Response $response, \mysqli $db): Response
    {
        // Get filters from query parameters
        $params = $request->getQueryParams();
        $search = $params['search'] ?? '';
        $stato = $params['stato'] ?? '';
        $editoreId = isset($params['editore_id']) && is_numeric($params['editore_id']) ? (int) $params['editore_id'] : 0;
        $genereId = isset($params['genere_id']) && is_numeric($params['genere_id']) ? (int) $params['genere_id'] : 0;
        $autoreId = isset($params['autore_id']) && is_numeric($params['autore_id']) ? (int) $params['autore_id'] : 0;

        // Build WHERE clause
        $whereClauses = [];
        $bindTypes = '';
        $bindValues = [];

        // Quoted value = exact spelling, accents included (#501), as in the list.
        $searchCond = \App\Support\SearchIndexBuilder::buildSearchCondition($db, 'l.search_index', (string) $search);
        if ($searchCond !== null) {
            $whereClauses[] = $searchCond['sql'];
            $bindTypes .= $searchCond['types'];
            array_push($bindValues, ...$searchCond['params']);
        }

        if (!empty($stato)) {
            $whereClauses[] = "l.stato = ?";
            $bindTypes .= 's';
            $bindValues[] = $stato;
        }

        if ($editoreId > 0) {
            // Include books where the publisher is primary or a secondary one in
            // the multi-publisher junction (issue #143); gate the junction
            // subquery on table existence (pre-migration safety).
            if (\App\Support\SchemaInfo::hasLibriEditori($db)) {
                $whereClauses[] = "(l.editore_id = ? OR EXISTS (SELECT 1 FROM libri_editori le WHERE le.libro_id = l.id AND le.editore_id = ?))";
                $bindTypes .= 'ii';
                $bindValues[] = $editoreId;
                $bindValues[] = $editoreId;
            } else {
                $whereClauses[] = "l.editore_id = ?";
                $bindTypes .= 'i';
                $bindValues[] = $editoreId;
            }
        }

        if ($genereId > 0) {
            $whereClauses[] = "l.genere_id = ?";
            $bindTypes .= 'i';
            $bindValues[] = $genereId;
        }

        if ($autoreId > 0) {
            // Keep the aggregation join unrestricted so filtering by one
            // author does not erase the book's other contributors from export.
            $whereClauses[] = "EXISTS (SELECT 1 FROM libri_autori la_filter WHERE la_filter.libro_id = l.id AND la_filter.autore_id = ?)";
            $bindTypes .= 'i';
            $bindValues[] = $autoreId;
        }

        // Build query. CI-SOFT-DELETE-EXEMPT: l.deleted_at IS NULL is appended to this exact query before execution below.
        $query = "
            SELECT
                l.*,
                GROUP_CONCAT(DISTINCT CASE WHEN la.ruolo = 'principale' THEN a.nome END
                             ORDER BY la.ordine_credito, a.nome SEPARATOR ';') as autori_nomi,
                GROUP_CONCAT(DISTINCT CASE WHEN la.ruolo = 'co-autore' THEN a.nome END
                             ORDER BY la.ordine_credito, a.nome SEPARATOR ';') as coautori_nomi,
                GROUP_CONCAT(DISTINCT CASE WHEN la.ruolo = 'traduttore' THEN a.nome END
                             ORDER BY la.ordine_credito, a.nome SEPARATOR ';') as traduttori_nomi,
                GROUP_CONCAT(DISTINCT CASE WHEN la.ruolo = 'illustratore' THEN a.nome END
                             ORDER BY la.ordine_credito, a.nome SEPARATOR ';') as illustratori_nomi,
                GROUP_CONCAT(DISTINCT CASE WHEN la.ruolo = 'curatore' THEN a.nome END
                             ORDER BY la.ordine_credito, a.nome SEPARATOR ';') as curatori_nomi,
                GROUP_CONCAT(DISTINCT CASE WHEN la.ruolo = 'colorista' THEN a.nome END
                             ORDER BY la.ordine_credito, a.nome SEPARATOR ';') as coloristi_nomi,
                e.nome as editore_nome,
                g.nome as genere_nome
            FROM libri l
            LEFT JOIN libri_autori la ON l.id = la.libro_id
            LEFT JOIN autori a ON la.autore_id = a.id
            LEFT JOIN editori e ON l.editore_id = e.id
            LEFT JOIN generi g ON l.genere_id = g.id
        ";

        $whereClauses[] = "l.deleted_at IS NULL";
        // LibraryThing's column set cannot express "the library wants this book
        // but does not own it", so a request exported here would arrive as an
        // ordinary holding. Exclude rather than misrepresent — the same
        // decision as the librarything format in LibriController::exportCsv().
        $whereClauses[] = \App\Support\BookVisibility::catalogue($db, 'l');

        $query .= " WHERE " . implode(' AND ', $whereClauses);

        $query .= " GROUP BY l.id ORDER BY l.id DESC";

        $db->query("SET SESSION group_concat_max_len = 1000000");

        // Execute query. Guard the DB calls so a prepare/execute failure returns
        // a clear error instead of emitting a truncated / malformed export.
        $libri = [];
        try {
            if (!empty($bindValues)) {
                $stmt = $db->prepare($query);
                if ($stmt === false) {
                    throw new \RuntimeException($db->error);
                }
                $stmt->bind_param($bindTypes, ...$bindValues);
                if (!$stmt->execute()) {
                    throw new \RuntimeException($stmt->error);
                }
                $result = $stmt->get_result();
            } else {
                $result = $db->query($query);
            }
            if ($result === false) {
                throw new \RuntimeException($db->error);
            }

            while ($row = $result->fetch_assoc()) {
                $libri[] = $row;
            }
        } catch (\Throwable $e) {
            if (isset($stmt) && $stmt instanceof \mysqli_stmt) {
                $stmt->close();
            }
            \App\Support\SecureLogger::error('[LibraryThing export] query failed', ['error' => $e->getMessage()]);
            $response->getBody()->write(json_encode([
                'success' => false,
                'error' => __('Errore durante l\'esportazione. Riprova più tardi.'),
            ], JSON_UNESCAPED_UNICODE));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(500);
        }

        if (isset($stmt)) {
            $stmt->close();
        }

        // Create TSV file in memory
        $stream = fopen('php://temp/maxmemory:' . (5 * 1024 * 1024), 'r+');

        // UTF-8 BOM
        fwrite($stream, "\xEF\xBB\xBF");

        // LibraryThing headers (TSV format). Field encoding (RFC 4180 quoting
        // of tab/newline/quote, doubled quotes) is handled by league/csv.
        $writer = Csv::writerToStream($stream, "\t", "'");
        $headers = $this->getLibraryThingHeaders();
        $writer->insertOne($headers);

        $rowCount = 0;
        foreach (\App\Support\SetVolumeRow::forLibraryThing($db, $libri) as $libro) {
            $row = $this->formatLibraryThingRow($libro);
            $writer->insertOne($row);

            // Garbage collection every 1000 rows
            if (++$rowCount % 1000 === 0) {
                gc_collect_cycles();
            }
        }

        rewind($stream);

        $filename = 'librarything_export_' . date('Y-m-d_His') . '.tsv';

        return $response
            ->withHeader('Content-Type', 'text/tab-separated-values; charset=UTF-8')
            ->withHeader('Content-Disposition', 'attachment; filename="' . $filename . '"')
            ->withHeader('Cache-Control', 'no-cache, no-store, must-revalidate')
            ->withHeader('Pragma', 'no-cache')
            ->withHeader('Expires', '0')
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('X-Frame-Options', 'DENY')
            ->withHeader('Content-Security-Policy', "default-src 'none'")
            ->withBody(new \Slim\Psr7\Stream($stream));
    }

    /**
     * Get LibraryThing TSV headers
     */
    private function getLibraryThingHeaders(): array
    {
        return [
            'Book Id',
            'Title',
            'Sort Character',
            'Primary Author',
            'Primary Author Role',
            'Secondary Author',
            'Secondary Author Roles',
            'Publication',
            'Date',
            'Review',
            'Rating',
            'Comment',
            'Private Comment',
            'Summary',
            'Media',
            'Physical Description',
            'Weight',
            'Height',
            'Thickness',
            'Length',
            'Dimensions',
            'Page Count',
            'LCCN',
            'Acquired',
            'Date Started',
            'Date Read',
            'Barcode',
            'BCID',
            'Tags',
            'Subtitle',
            // Before Collections: the generic CSV import reads both headers as the
            // series and keeps the last, which has the plain name.
            'Series',
            'Collections',
            'Languages',
            'Original Languages',
            'LC Classification',
            'ISBN',
            'ISBNs',
            'Subjects',
            'Dewey Decimal',
            'Dewey Wording',
            'Other Call Number',
            'Copies',
            'Source',
            'Entry Date',
            'From Where',
            'OCLC',
            'Work id',
            'Lending Patron',
            'Lending Status',
            'Lending Start',
            'Lending End',
            'List Price',
            'Purchase Price',
            'Value',
            'Condition',
            'ISSN'
        ];
    }

    /**
     * Format book row for LibraryThing export
     */
    private function formatLibraryThingRow(array $libro): array
    {
        // Preserve creator and contributor roles in LibraryThing's parallel
        // secondary-author/role columns. Multiple principal authors after the
        // first remain unqualified authors; every relational non-primary role
        // receives an explicit portable label.
        $principalAuthors = $this->splitContributorList((string) ($libro['autori_nomi'] ?? ''));
        $primaryAuthor = array_shift($principalAuthors) ?? '';
        $secondaryAuthors = array_values($principalAuthors);
        $secondaryAuthorRoles = array_fill(0, count($secondaryAuthors), '');

        $roleSources = [
            'Co-author' => (string) ($libro['coautori_nomi'] ?? ''),
            'Translator' => (string) (($libro['traduttori_nomi'] ?? '') !== '' ? $libro['traduttori_nomi'] : ($libro['traduttore'] ?? '')),
            'Illustrator' => (string) (($libro['illustratori_nomi'] ?? '') !== '' ? $libro['illustratori_nomi'] : ($libro['illustratore'] ?? '')),
            'Editor' => (string) (($libro['curatori_nomi'] ?? '') !== '' ? $libro['curatori_nomi'] : ($libro['curatore'] ?? '')),
            'Colorist' => (string) ($libro['coloristi_nomi'] ?? ''),
        ];
        foreach ($roleSources as $role => $rawNames) {
            foreach ($this->splitContributorList($rawNames, '/\s*[;|]\s*/u') as $name) {
                $normalized = \App\Support\AuthorNormalizer::normalize($name);
                if ($normalized === '') {
                    continue;
                }
                $secondaryAuthors[] = $normalized;
                $secondaryAuthorRoles[] = $role;
            }
        }

        $secondaryAuthor = implode('; ', $secondaryAuthors);
        $secondaryAuthorRoles = implode('; ', $secondaryAuthorRoles);

        // Map formato to Media
        $formatoMap = [
            'cartaceo' => 'Libro cartaceo',
            'ebook' => 'eBook',
            'audiolibro' => 'Audiobook',
            'rivista' => 'Magazine',
        ];
        $media = $formatoMap[$libro['formato'] ?? 'cartaceo'] ?? 'Libro cartaceo';

        // Build publication string
        $publication = '';
        if (!empty($libro['editore_nome'])) {
            $publication = $libro['editore_nome'];
            if (!empty($libro['anno_pubblicazione'])) {
                $publication .= ' (' . $libro['anno_pubblicazione'] . ')';
            }
        }

        // Map lingua to Languages for LibraryThing export (native → English)
        $language = \App\Support\LibraryThingLanguages::toEnglish((string) ($libro['lingua'] ?? 'italiano'));

        // Build ISBNs
        $isbns = [];
        if (!empty($libro['isbn13'])) {
            $isbns[] = $libro['isbn13'];
        }
        if (!empty($libro['isbn10'])) {
            $isbns[] = $libro['isbn10'];
        }
        $isbnString = !empty($isbns) ? '[' . implode(', ', $isbns) . ']' : '';

        return [
            $libro['id'] ?? '',
            $libro['titolo'] ?? '',
            \App\Support\LibraryThingSortCharacter::of((string) ($libro['titolo'] ?? ''), (string) ($libro['lingua'] ?? 'italiano')),
            $primaryAuthor,
            '',  // Primary Author Role
            $secondaryAuthor,
            $secondaryAuthorRoles,
            $publication,
            $libro['anno_pubblicazione'] ?? '',
            $libro['review'] ?? '',
            $libro['rating'] ?? '',
            $libro['comment'] ?? '',
            $libro['private_comment'] ?? '',
            $libro['descrizione'] ?? '',
            $media,
            $libro['physical_description'] ?? '',
            $libro['peso'] ?? '',
            '',  // Height
            '',  // Thickness
            '',  // Length
            $libro['dimensioni'] ?? '',
            $libro['numero_pagine'] ?? '',
            $libro['lccn'] ?? '',
            $libro['data_acquisizione'] ?? '',
            $libro['date_started'] ?? '',
            $libro['date_read'] ?? '',
            $libro['ean'] ?? '',  // Barcode value is stored in 'ean' field
            $libro['bcid'] ?? '',
            $libro['parole_chiave'] ?? '',
            $libro['sottotitolo'] ?? '',
            \App\Support\LibraryThingSeries::format((string) ($libro['collana'] ?? ''), (string) ($libro['numero_serie'] ?? '')),
            $libro['collana'] ?? '',
            $language,
            $libro['original_languages'] ?? '',
            $libro['lc_classification'] ?? '',
            $libro['isbn13'] ?? $libro['isbn10'] ?? '',
            $isbnString,
            $libro['genere_nome'] ?? '',
            $libro['classificazione_dewey'] ?? '',
            $libro['dewey_wording'] ?? '',
            $libro['other_call_number'] ?? '',
            $libro['copie_totali'] ?? '1',
            $libro['source'] ?? '',
            $libro['entry_date'] ?? '',
            $libro['from_where'] ?? '',
            $libro['oclc'] ?? '',
            $libro['work_id'] ?? '',
            $libro['lending_patron'] ?? '',
            $libro['lending_status'] ?? '',
            $libro['lending_start'] ?? '',
            $libro['lending_end'] ?? '',
            $libro['prezzo'] ?? '',
            '',  // Purchase Price (not stored separately)
            $libro['value'] ?? '',
            $libro['condition_lt'] ?? '',
            $libro['issn'] ?? ''
        ];
    }

}
