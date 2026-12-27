<?php
declare(strict_types=1);

namespace App\Support\Marc;

use App\Controllers\CsvImportController;

/**
 * Writes the book data of a MARC record (bulk MARC import, copy cataloguing)
 * into the catalogue through the CSV import's own row pipeline
 * (CsvImportController::importParsedRow()): same publisher, author and
 * contributor resolution — the #501 lookups of AuthorRepository and
 * PublisherRepository, so an exact spelling on file wins — same copies,
 * activity log, hooks and search index.
 *
 * A record that matches a book already in the catalogue — by ISBN-13,
 * ISBN-10 (either form of the same ISBN) or EAN, among books not deleted
 * (a deleted book has those columns emptied); by title and first author when
 * the record has no identifier — is handled by the mode:
 *
 *   skip       the book is left as it is
 *   fill       only the fields the book has empty are filled from the record
 *              (BookDataMerger decides what is empty); a field the book has
 *              is never overwritten
 *   overwrite  every field the record carries replaces the book's; a field
 *              the record does not carry is kept
 *
 * The format and the price are never read from a record. The media type
 * (leader/06) is: in overwrite mode it replaces the book's, in fill mode it
 * is left, since a book always has one (libri.tipo_media is NOT NULL with
 * the default 'libro').
 *
 * The columns the CSV pipeline does not write (place of publication,
 * dimensions, LC classification, ISSN, the book's own RDA codes) and the
 * cover (856) follow the same mode.
 */
final class MarcBookImporter
{
    public const MODE_SKIP = 'skip';
    public const MODE_FILL = 'fill';
    public const MODE_OVERWRITE = 'overwrite';
    public const MODES = [self::MODE_SKIP, self::MODE_FILL, self::MODE_OVERWRITE];

    /** CSV update family → the libri columns that tell whether it is empty. */
    private const FAMILY_COLUMNS = [
        'isbn' => ['isbn13', 'isbn10'],
        'ean' => ['ean'],
        'titolo' => ['titolo'],
        'sottotitolo' => ['sottotitolo'],
        'anno' => ['anno_pubblicazione'],
        'lingua' => ['lingua'],
        'edizione' => ['edizione'],
        'pagine' => ['numero_pagine'],
        'collana' => ['collana', 'numero_serie'],
        'dewey' => ['classificazione_dewey'],
        'keywords' => ['parole_chiave'],
        'description' => ['descrizione'],
        'publisher' => ['editore_id'],
        'genre' => ['genere_id'],
        'contributors' => ['traduttore', 'illustratore', 'curatore'],
    ];

    /** CSV update family → the book data keys that carry it. */
    private const FAMILY_DATA = [
        'isbn' => ['isbn13', 'isbn10'],
        'ean' => ['ean'],
        'titolo' => ['titolo'],
        'sottotitolo' => ['sottotitolo'],
        'anno' => ['anno_pubblicazione'],
        'lingua' => ['lingua'],
        'edizione' => ['edizione'],
        'pagine' => ['numero_pagine'],
        // A record with only the number in the series (225/490 $v) still
        // carries the family: the book's series name is kept, its number filled.
        'collana' => ['collana', 'numero_serie'],
        'dewey' => ['classificazione_dewey'],
        'keywords' => ['parole_chiave'],
        'description' => ['descrizione'],
        'publisher' => ['editori'],
        'genre' => ['genere'],
        'authors' => ['autori'],
        'contributors' => ['traduttore', 'illustratore', 'curatore', 'colorista'],
    ];

    /**
     * Columns written here, not by the CSV pipeline, each only when the
     * libri table has it (the RDA columns arrive with a later migration).
     */
    private const EXTRA_COLUMNS = [
        'luogo_pubblicazione' => 255,
        'dimensioni' => 50,
        'lc_classification' => 100,
        'issn' => 20,
        'rda_content_type' => 10,
        'rda_media_type' => 10,
        'rda_carrier_type' => 10,
    ];

    private CsvImportController $pipeline;

    /** @var array<string, bool>|null */
    private ?array $columns = null;

    public function __construct(
        private \mysqli $db,
        private string $mode = self::MODE_SKIP,
        private bool $downloadCovers = true,
        private ?MarcCoverFetcher $coverFetcher = null
    ) {
        if (!in_array($mode, self::MODES, true)) {
            throw new \InvalidArgumentException('Unknown duplicate mode: ' . $mode);
        }
        $this->pipeline = new CsvImportController();
        $this->pipeline->setImportSource('marc');
        $this->coverFetcher ??= new MarcCoverFetcher();
    }

    /**
     * Import one record's book data. $counters is advanced (imported,
     * updated, skipped, authors_created, publishers_created, covers); a
     * cover that cannot be fetched is reported in $warnings, not as a
     * failure. Throws when the book itself cannot be written; nothing of it
     * is then left in the catalogue. Once the book is committed, a failure
     * of the extra MARC columns, the cover or the search index is a warning.
     *
     * @param array<string, string|list<string>> $data book data (MarcBookData shape)
     * @param array<string, mixed> $counters
     * @param list<string> $warnings
     * @param (callable(array<string, mixed>, array<string, mixed>): void)|null $checkpoint durable base-book identity, before commit
     * @return array{action: string, id: int|null, title: string}
     */
    public function import(array $data, array &$counters, array &$warnings = [], ?callable $checkpoint = null): array
    {
        foreach (['imported', 'updated', 'skipped', 'authors_created', 'publishers_created', 'covers'] as $key) {
            $counters[$key] = (int) ($counters[$key] ?? 0);
        }
        $parsed = $this->pipeline->normalizeImportRow(MarcBookData::toImportRow($data));
        $title = (string) ($parsed['titolo'] ?? '');
        $setLocks = \App\Support\SetVolumeRow::lock($this->db, $parsed);
        try {
            $setCode = \App\Support\SetVolumeRow::code($this->db, $parsed);
            // Identifiers that belong to two different books (the ISBN of one,
            // the EAN or other ISBN form of another) name no single book: fill
            // would write one work's data into the other, overwrite would trip
            // the unique keys. Skip mode only leaves the first match as it is.
            if ($this->mode !== self::MODE_SKIP && count($this->identifierMatches(self::withoutCode($parsed, $setCode), 2) ?? []) > 1) {
                throw new \RuntimeException(__('Gli identificativi del record (ISBN, EAN) appartengono a libri diversi del catalogo: record non importato.'));
            }
            $existingId = $this->findExisting($parsed);

            if ($existingId !== null && $this->mode === self::MODE_SKIP) {
                // The locks keep out the other imports, not a book saved by hand.
                if ($setCode === null && \App\Support\SetVolumeRow::code($this->db, $parsed) !== null) {
                    throw new \App\Support\SetRecordedMeanwhile('The book was chosen before its multi-volume set was recorded.');
                }
                $counters['skipped']++;
                return ['action' => 'skipped', 'id' => $existingId, 'title' => $title];
            }
            if ($existingId === null && $title === '') {
                throw new \RuntimeException(__('Titolo mancante'));
            }

            $record = $parsed;
            $existing = $existingId !== null ? $this->loadBook($existingId) : null;
            if ($existingId !== null && $existing === null) {
                throw new \RuntimeException('Unable to read the existing book');
            }
            $families = [];
            if ($existing !== null) {
                [$families, $parsed] = $this->planVolume($data, $parsed, $existing, $setCode);
            }

            $result = $this->pipeline->importParsedRow(
                $this->db,
                $parsed,
                $families,
                $counters,
                $existingId,
                false,
                $checkpoint === null ? null : static function (array $result, array $counted) use ($checkpoint, $existing, $title): void {
                    $checkpoint(['result' => $result + ['title' => $title], 'existing' => $existing], $counted);
                },
                $setCode === null ? $record : null
            );
        } catch (\App\Support\SetRecordedMeanwhile) {
            // Nothing was written: once more, now that the set is known.
            return $this->import($data, $counters, $warnings, $checkpoint);
        } finally {
            // Not kept while a cover is downloaded.
            \App\Support\SetVolumeRow::unlock($this->db, $setLocks);
        }
        return $this->complete($data, ['result' => $result + ['title' => $title], 'existing' => $existing], $counters, $warnings);
    }

    /**
     * Complete the book named by a durable checkpoint, without resolving or
     * inserting it again. Metadata, cover and search-index writes are safe
     * to repeat after an interrupted request.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $pending
     * @param array<string, mixed> $counters
     * @param list<string> $warnings
     * @return array{action: string, id: int, title: string}
     */
    public function resume(array $data, array $pending, array &$counters, array &$warnings = []): array
    {
        $bookId = (int) $pending['result']['id'];
        if ($this->loadBook($bookId) === null) {
            throw new \RuntimeException(__('Libro non trovato.'));
        }
        // The interrupted request may have died before the base import's
        // book.save.after: listeners also run on every edit of a book, so a
        // second call is safe and the club reconciliation is not left to
        // the next maintenance run.
        $parsed = $this->pipeline->normalizeImportRow(MarcBookData::toImportRow($data));
        $existing = is_array($pending['existing'] ?? null) ? $pending['existing'] : null;
        if ($existing !== null) {
            [, $parsed] = $this->planVolume($data, $parsed, $existing, \App\Support\SetVolumeRow::code($this->db, $parsed));
        }
        try {
            \App\Support\Hooks::do('book.save.after', [$bookId, $parsed]);
        } catch (\Throwable $e) {
            \App\Support\SecureLogger::warning('[MARC import] book.save.after listener failed on resume', ['libro_id' => $bookId, 'error' => $e->getMessage()]);
        }

        return $this->complete($data, $pending, $counters, $warnings);
    }

    /**
     * The writes after the base book: extra columns, cover, search index.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $pending
     * @param array<string, mixed> $counters
     * @param list<string> $warnings
     * @return array{action: string, id: int, title: string}
     */
    private function complete(array $data, array $pending, array &$counters, array &$warnings): array
    {
        $result = $pending['result'];
        $bookId = (int) $result['id'];
        $title = (string) $result['title'];
        $existing = is_array($pending['existing'] ?? null) ? $pending['existing'] : null;
        // The cover decision reads the row as it is now: a retry after an
        // attached cover skips (fill) or replaces the file actually linked,
        // never the one of the snapshot taken before the first attempt. The
        // base import never writes copertina_url, so a first attempt sees the
        // book's previous cover, as before.
        // Read after the commit: a failed read is a warning, never a failed
        // record (the book is already in the catalogue).
        // Unread, the cover the book now links is unknown: the cover step
        // is skipped (a fetch could orphan a file a first attempt attached).
        $current = null;
        $readFailed = false;
        try {
            $current = $this->loadBook($bookId) ?? $existing;
        } catch (\Throwable $e) {
            $readFailed = true;
            $warnings[] = __('Copertina non scaricata') . ': ' . $e->getMessage();
            \App\Support\SecureLogger::warning('[MARC import] book read failed after commit', ['libro_id' => $bookId, 'error' => $e->getMessage()]);
        }

        // The book is committed and counted at this point: what follows only
        // completes it, so a failure here is a warning on an imported record,
        // never a failed record (that would count it twice and contradict the
        // catalogue, where the book already is).
        try {
            $this->writeExtraColumns($bookId, $data, $existing);
        } catch (\Throwable $e) {
            $warnings[] = __('Campi MARC aggiuntivi non salvati') . ': ' . $e->getMessage();
            \App\Support\SecureLogger::warning('[MARC import] extra columns not written', ['libro_id' => $bookId, 'error' => $e->getMessage()]);
        }
        if (!$readFailed) {
            $this->writeCover($bookId, (string) ($data['copertina_url'] ?? ''), $current, $counters, $warnings);
        }
        try {
            \App\Support\SearchIndexBuilder::rebuild($this->db, $bookId);
        } catch (\Throwable $e) {
            $warnings[] = __('Indice di ricerca non aggiornato') . ': ' . $e->getMessage();
            \App\Support\SecureLogger::warning('[MARC import] search index not rebuilt', ['libro_id' => $bookId, 'error' => $e->getMessage()]);
        }

        return ['action' => $result['action'], 'id' => $bookId, 'title' => $title];
    }

    /**
     * The book (not deleted) a record matches: by any form of its ISBN or its
     * EAN; by exact title and first author when it has neither.
     *
     * @param array<string, mixed> $parsed a row as normalizeImportRow() returns it
     */
    public function findExisting(array $parsed): ?int
    {
        // The ISBN of a multi-volume set does not say which volume it is (#427).
        $setCode = \App\Support\SetVolumeRow::code($this->db, $parsed);
        if ($setCode !== null) {
            $byOwn = $this->identifierMatches(self::withoutCode($parsed, $setCode), 1);
            return $byOwn[0]
                ?? \App\Support\SetVolumeRow::volume($this->db, $parsed, $setCode)
                ?? $this->findByTitleAndAuthor($parsed, $setCode);
        }
        $byIdentifier = $this->identifierMatches($parsed, 1);
        if ($byIdentifier !== null) {
            return $byIdentifier[0] ?? null;
        }
        return $this->findByTitleAndAuthor($parsed);
    }

    /**
     * The record without the ISBN of the set, which names no single book.
     *
     * @param array<string, mixed> $parsed
     * @return array<string, mixed>
     */
    private static function withoutCode(array $parsed, ?string $setCode): array
    {
        foreach ($setCode !== null ? \App\Support\SharedIsbn::ownColumnsWith($parsed, $setCode) : [] as $column) {
            $parsed[$column] = null;
        }
        return $parsed;
    }

    /**
     * The books (not deleted, lowest id first, at most $limit) any form of
     * the record's ISBN or its EAN matches; null when the record has no
     * identifier at all.
     *
     * @param array<string, mixed> $parsed
     * @return list<int>|null
     */
    private function identifierMatches(array $parsed, int $limit): ?array
    {
        $thirteen = [];
        $ten = [];
        foreach (['isbn13', 'isbn10'] as $key) {
            $isbn = (string) ($parsed[$key] ?? '');
            if ($isbn === '') {
                continue;
            }
            $variants = \App\Support\IsbnFormatter::getAllVariants($isbn);
            if (isset($variants['isbn13'])) {
                $thirteen[] = $variants['isbn13'];
            }
            if (isset($variants['isbn10'])) {
                $ten[] = $variants['isbn10'];
            }
        }
        $ean = (string) ($parsed['ean'] ?? '');
        $codes13 = array_values(array_unique(array_filter(array_merge($thirteen, [$ean]))));
        $ten = array_values(array_unique($ten));
        if ($codes13 !== [] || $ten !== []) {
            $conditions = [];
            $params = [];
            if ($codes13 !== []) {
                $in = implode(',', array_fill(0, count($codes13), '?'));
                $conditions[] = "isbn13 IN ({$in})";
                $conditions[] = "ean IN ({$in})";
                $params = array_merge($params, $codes13, $codes13);
            }
            if ($ten !== []) {
                $conditions[] = 'isbn10 IN (' . implode(',', array_fill(0, count($ten), '?')) . ')';
                $params = array_merge($params, $ten);
            }
            $stmt = $this->db->prepare('SELECT id FROM libri WHERE deleted_at IS NULL AND (' . implode(' OR ', $conditions) . ') ORDER BY id LIMIT ' . max(1, $limit));
            if ($stmt === false) {
                throw new \RuntimeException('Unable to prepare the duplicate lookup');
            }
            $stmt->bind_param(str_repeat('s', count($params)), ...$params);
            $stmt->execute();
            $ids = [];
            foreach ($stmt->get_result()->fetch_all(MYSQLI_NUM) as $row) {
                $ids[] = (int) $row[0];
            }
            $stmt->close();
            return $ids;
        }
        return null;
    }

    /**
     * The book (not deleted) with the record's exact title whose principal
     * author is the record's first author.
     *
     * For a record with the ISBN of a set only a book without identifiers that can
     * still join it, and only when there is one.
     *
     * @param array<string, mixed> $parsed
     * @throws \RuntimeException when more than one book could be the volume
     */
    private function findByTitleAndAuthor(array $parsed, ?string $setCode = null): ?int
    {
        $title = trim((string) ($parsed['titolo'] ?? ''));
        $authors = array_values(array_filter(array_map('trim', explode(';', (string) ($parsed['autori'] ?? '')))));
        if ($title === '' || $authors === []) {
            return null;
        }
        // The first author is resolved exactly as the import will link it
        // (CsvImportController::getOrCreateAuthor() -> findByCanonicalName():
        // quotes mean exact spelling, otherwise accents are folded but the
        // exact spelling wins when both are on file). Comparing names here with
        // another rule made a re-import create the same book again. The title
        // compares with accents distinct (#501), so a record never overwrites
        // a different book whose title only differs by an accent. Only a
        // principal author counts: the record's first author is one, and the
        // translator of another book with the same title is not its author.
        $authorId = (new \App\Models\AuthorRepository($this->db))->findByCanonicalName($authors[0]);
        if ($authorId === null) {
            return null;
        }
        $titleCond = \App\Support\ExactSearch::equalsCondition('l.titolo', $title);
        $stmt = $this->db->prepare(
            'SELECT ' . ($setCode === null ? 'l.id' : 'DISTINCT l.id, l.isbn13, l.isbn10, l.ean, l.isbn_set, l.numero_serie') . ' FROM libri l
               JOIN libri_autori la ON la.libro_id = l.id
              WHERE l.deleted_at IS NULL
                AND la.autore_id = ?
                AND la.ruolo = \'principale\'
                AND ' . $titleCond['sql'] . '
              ORDER BY l.id' . ($setCode === null ? ' LIMIT 1' : '')
        );
        if ($stmt === false) {
            throw new \RuntimeException('Unable to prepare the duplicate lookup');
        }
        $params = [$authorId, ...$titleCond['params']];
        $stmt->bind_param('i' . $titleCond['types'], ...$params);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        if ($setCode !== null) {
            $rows = array_values(array_filter($rows, fn (array $book): bool => empty($book['isbn13']) && empty($book['isbn10']) && empty($book['ean'])
                && \App\Support\SetVolumeRow::mayJoin($this->db, $parsed, $book, $setCode, false)));
            $numbered = array_values(array_filter($rows, static fn (array $book): bool => \App\Support\SetVolumeRow::sameNumber($parsed, $book)));
            $rows = $numbered !== [] ? $numbered : $rows;
            if (count($rows) > 1) {
                throw new \RuntimeException(\App\Support\SetVolumeRow::ambiguousMessage());
            }
        }
        return $rows !== [] ? (int) $rows[0]['id'] : null;
    }

    /**
     * What an existing book gets from a record: the CSV update families the
     * record may write, and the parsed row as the pipeline must receive it.
     *
     * A family writes several columns at once (ISBN-13 and ISBN-10, series
     * and number, the legacy contributor columns). In every mode a column
     * the record leaves empty keeps the book's value. In fill mode a family
     * is written as soon as one of its columns is empty, and every column
     * the book already has is handed back to the pipeline unchanged, so a
     * non-empty field is never overwritten: a book with an ISBN-13 and no
     * ISBN-10 keeps its ISBN-13 even when the record names another, and
     * gains the record's ISBN-10 only when it is the same ISBN.
     *
     * @param array<string, string|list<string>> $data book data (MarcBookData shape)
     * @param array<string, mixed> $parsed the row as normalizeImportRow() returns it
     * @param array<string, mixed> $existing the libri row (with _principal_authors)
     * @return array{0: array<string, bool>, 1: array<string, mixed>}
     */
    public static function plan(string $mode, array $data, array $parsed, array $existing): array
    {
        $carries = static function (string $family) use ($data): bool {
            foreach (self::FAMILY_DATA[$family] ?? [] as $key) {
                $value = $data[$key] ?? '';
                if (is_array($value) ? $value !== [] : trim((string) $value) !== '') {
                    return true;
                }
            }
            return false;
        };
        $empty = array_flip(\App\Support\BookDataMerger::getMissingFields($existing, array_keys($existing)));
        $families = [];
        foreach (array_keys(self::FAMILY_DATA) as $family) {
            if (!$carries($family)) {
                $families[$family] = false;
                continue;
            }
            if ($mode === self::MODE_OVERWRITE) {
                $families[$family] = true;
                continue;
            }
            // fill: a family with at least one column the book has empty
            if ($family === 'authors') {
                $families[$family] = (int) ($existing['_principal_authors'] ?? 0) === 0;
                continue;
            }
            // The colorist has no legacy column: the family is empty for it
            // when the book has no colorist link.
            if ($family === 'contributors' && ($data['colorista'] ?? []) !== [] && (int) ($existing['_colorist_links'] ?? 0) === 0) {
                $families[$family] = true;
                continue;
            }
            $families[$family] = array_intersect_key(array_flip(self::FAMILY_COLUMNS[$family]), $empty) !== [];
        }
        // Never from a MARC record: the format and the price. The media type
        // is its own family of the pipeline, apart from the format (which the
        // CSV import derives from the row): in overwrite mode a record that
        // carries one sets it; in fill mode it is left, because a book always
        // has a media type (libri.tipo_media is NOT NULL, default 'libro'),
        // so the family never has an empty column to fill.
        foreach (['formato', 'prezzo'] as $family) {
            $families[$family] = false;
        }
        $families['tipo_media'] = $mode === self::MODE_OVERWRITE
            && trim((string) ($data['tipo_media'] ?? '')) !== '';
        foreach (self::FAMILY_COLUMNS as $family => $columns) {
            foreach ($columns as $column) {
                if ($column === 'editore_id' || $column === 'genere_id') {
                    continue; // the pipeline resolves the publisher and the genre by name
                }
                if (isset($empty[$column]) || !array_key_exists($column, $existing)) {
                    continue;
                }
                $value = $parsed[$column] ?? null;
                $recordEmpty = $value === null || (is_string($value) && trim($value) === '');
                if ($recordEmpty || ($mode === self::MODE_FILL && $families[$family])) {
                    $parsed[$column] = $existing[$column];
                }
            }
        }
        // fill: the empty half of the ISBN family is filled only with the
        // other form of the ISBN the book already has. A record of another
        // work would otherwise leave the book with two works' identifiers,
        // and the duplicate lookup (which matches either column) would then
        // skip the other work as this book.
        if ($mode === self::MODE_FILL && $families['isbn']) {
            $filled = false;
            foreach (['isbn10' => 'isbn13', 'isbn13' => 'isbn10'] as $column => $other) {
                $known = trim((string) ($existing[$other] ?? ''));
                $value = trim((string) ($parsed[$column] ?? ''));
                if ($value === '' || !isset($empty[$column])) {
                    continue;
                }
                if ($known !== '') {
                    $variant = \App\Support\IsbnFormatter::getAllVariants($known)[$column] ?? null;
                    if ($variant === null || $variant !== \App\Support\IsbnFormatter::clean($value)) {
                        $parsed[$column] = $existing[$column] ?? null;
                        continue;
                    }
                }
                $filled = true;
            }
            $families['isbn'] = $filled;
        }
        // overwrite: a record that carries one form of the ISBN keeps the
        // book's other form only when it is the same ISBN; another work's
        // ISBN-10 next to the record's ISBN-13 is cleared, not kept.
        if ($mode === self::MODE_OVERWRITE && $families['isbn']) {
            foreach (['isbn10' => 'isbn13', 'isbn13' => 'isbn10'] as $column => $other) {
                $recordValue = trim((string) ($data[$column] ?? ''));
                $recordOther = trim((string) ($data[$other] ?? ''));
                $kept = trim((string) ($parsed[$column] ?? ''));
                if ($recordValue !== '' || $recordOther === '' || $kept === '') {
                    continue;
                }
                $variant = \App\Support\IsbnFormatter::getAllVariants($recordOther)[$column] ?? null;
                if ($variant === null || $variant !== \App\Support\IsbnFormatter::clean($kept)) {
                    $parsed[$column] = '';
                }
            }
        }
        return [$families, $parsed];
    }

    /**
     * plan() for a record with the ISBN of a set: that code goes to isbn_set
     * first, so it is neither compared with the ISBN the volume has of its own
     * nor dropped with it. In fill mode a volume of another set stays there.
     *
     * @param array<string, string|list<string>> $data
     * @param array<string, mixed> $parsed
     * @param array<string, mixed> $existing
     * @return array{0: array<string, bool>, 1: array<string, mixed>}
     */
    private function planVolume(array $data, array $parsed, array $existing, ?string $setCode): array
    {
        $moved = [];
        if ($setCode !== null) {
            [$parsed, $moved] = \App\Support\SetVolumeRow::withSharedCode($this->db, $parsed, $setCode, (int) $existing['id']);
            foreach ($moved as $column) {
                $data[$column] = '';
            }
        }
        [$families, $parsed] = self::plan($this->mode, $data, $parsed, $existing);
        if ($moved !== []) {
            $families['isbn_set'] = $this->mode === self::MODE_OVERWRITE || empty($existing['isbn_set']);
        }
        return [$families, $parsed];
    }

    /** @return array<string, mixed>|null */
    private function loadBook(int $id): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM libri WHERE id = ? AND deleted_at IS NULL LIMIT 1');
        if ($stmt === false) {
            return null;
        }
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc() ?: null;
        $stmt->close();
        if ($row === null) {
            return null;
        }
        $count = $this->db->prepare("SELECT COUNT(*) FROM libri_autori WHERE libro_id = ? AND ruolo = 'principale'");
        if ($count !== false) {
            $count->bind_param('i', $id);
            $count->execute();
            $row['_principal_authors'] = (int) ($count->get_result()->fetch_row()[0] ?? 0);
            $count->close();
        }
        $colorists = $this->db->prepare("SELECT COUNT(*) FROM libri_autori WHERE libro_id = ? AND ruolo = 'colorista'");
        if ($colorists !== false) {
            $colorists->bind_param('i', $id);
            $colorists->execute();
            $row['_colorist_links'] = (int) ($colorists->get_result()->fetch_row()[0] ?? 0);
            $colorists->close();
        }
        return $row;
    }

    /**
     * The extra MARC columns to write for one record, column => value (NULL
     * clears it). A record writes the columns it carries (in fill mode only
     * where the book has them empty). When an overwrite changes the book's
     * media type, the RDA overrides the record does not carry are cleared:
     * they described the old material (a printed book's carrier "nb" on what
     * is now a DVD), and without them the new media type implies its own
     * RDA codes.
     *
     * @param array<string, string|list<string>> $data
     * @param array<string, mixed>|null $existing
     * @param callable(string): bool $hasColumn
     * @return array<string, string|null>
     */
    public static function extraColumnUpdates(string $mode, array $data, ?array $existing, callable $hasColumn): array
    {
        $newType = trim((string) ($data['tipo_media'] ?? ''));
        $typeChanged = $existing !== null
            && $mode === self::MODE_OVERWRITE
            && $newType !== ''
            && $newType !== trim((string) ($existing['tipo_media'] ?? ''));
        $updates = [];
        // RDA types module off: imports neither set nor clear the overrides.
        $rdaOn = \App\Support\Features::enabled('rda_types');
        foreach (self::EXTRA_COLUMNS as $column => $length) {
            if (!$hasColumn($column) || (!$rdaOn && str_starts_with($column, 'rda_'))) {
                continue;
            }
            $value = trim((string) ($data[$column] ?? ''));
            if ($value === '') {
                if ($typeChanged && str_starts_with($column, 'rda_') && trim((string) ($existing[$column] ?? '')) !== '') {
                    $updates[$column] = null;
                }
                continue;
            }
            if ($existing !== null && $mode === self::MODE_FILL && trim((string) ($existing[$column] ?? '')) !== '') {
                continue;
            }
            $updates[$column] = mb_substr($value, 0, $length);
        }
        return $updates;
    }

    /**
     * @param array<string, string|list<string>> $data
     * @param array<string, mixed>|null $existing
     */
    private function writeExtraColumns(int $bookId, array $data, ?array $existing): void
    {
        $updates = self::extraColumnUpdates($this->mode, $data, $existing, fn (string $column): bool => $this->hasColumn($column));
        if ($updates === []) {
            return;
        }
        $sets = [];
        $params = [];
        foreach ($updates as $column => $value) {
            $sets[] = "{$column} = ?";
            $params[] = $value;
        }
        $params[] = $bookId;
        $stmt = $this->db->prepare('UPDATE libri SET ' . implode(', ', $sets) . ' WHERE id = ? AND deleted_at IS NULL');
        if ($stmt === false) {
            throw new \RuntimeException('Unable to prepare the MARC column update');
        }
        $stmt->bind_param(str_repeat('s', count($params) - 1) . 'i', ...$params);
        $stmt->execute();
        $stmt->close();
    }

    /**
     * @param array<string, mixed>|null $existing
     * @param array<string, mixed> $counters
     * @param list<string> $warnings
     */
    private function writeCover(int $bookId, string $url, ?array $existing, array &$counters, array &$warnings): void
    {
        if (!$this->downloadCovers || $url === '') {
            return;
        }
        if ($existing !== null && $this->mode === self::MODE_FILL && trim((string) ($existing['copertina_url'] ?? '')) !== '') {
            return;
        }
        try {
            $path = $this->coverFetcher?->fetch($url) ?? '';
        } catch (\Throwable $e) {
            $warnings[] = __('Copertina non scaricata') . ': ' . $e->getMessage();
            return;
        }
        if ($path === '') {
            return;
        }
        // The file name is unique: if no book row ends up pointing at it,
        // nothing ever will, so it is removed instead of left on disk.
        $attached = false;
        try {
            $stmt = $this->db->prepare('UPDATE libri SET copertina_url = ? WHERE id = ? AND deleted_at IS NULL');
            if ($stmt !== false) {
                $stmt->bind_param('si', $path, $bookId);
                $stmt->execute();
                $attached = $stmt->affected_rows > 0;
                $stmt->close();
            }
        } catch (\Throwable $e) {
            if (!$attached) {
                MarcCoverFetcher::discard($path);
            }
            $warnings[] = __('Copertina non scaricata') . ': ' . $e->getMessage();
            return;
        }
        if (!$attached) {
            MarcCoverFetcher::discard($path);
            return;
        }
        $counters['covers']++;
        // An overwrite replaced the book's own downloaded cover: the old file
        // is removed once no book points at it any more (discard() touches
        // only a plain name in the covers folder, never an external URL).
        $previous = trim((string) ($existing['copertina_url'] ?? ''));
        if ($previous !== '' && $previous !== $path) {
            try {
                $still = $this->db->prepare('SELECT 1 FROM libri WHERE copertina_url = ? AND deleted_at IS NULL LIMIT 1');
                if ($still !== false) {
                    $still->bind_param('s', $previous);
                    $still->execute();
                    $referenced = $still->get_result()->fetch_row() !== null;
                    $still->close();
                    if (!$referenced) {
                        MarcCoverFetcher::discard($previous);
                    }
                }
            } catch (\Throwable $e) {
                \App\Support\SecureLogger::warning('[MARC import] previous cover not removed', ['libro_id' => $bookId, 'error' => $e->getMessage()]);
            }
        }
    }

    private function hasColumn(string $column): bool
    {
        if ($this->columns === null) {
            $this->columns = [];
            $res = $this->db->query("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'libri'");
            if ($res instanceof \mysqli_result) {
                while ($r = $res->fetch_row()) {
                    $this->columns[(string) $r[0]] = true;
                }
                $res->free();
            }
        }
        return isset($this->columns[$column]);
    }
}
