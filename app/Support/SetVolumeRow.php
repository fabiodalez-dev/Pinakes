<?php
declare(strict_types=1);

namespace App\Support;

/**
 * A row of an import file (CSV, LibraryThing, MARC) that names a set of volumes
 * sold with one ISBN (#427). The code of the set does not say which volume the
 * row is: the title and the series number do. A row is never written over
 * another volume of the set; when nothing tells which one it is, it is refused.
 *
 * A row whose codes belong to no set never gets here: code() answers null and
 * the importers go on as they always did.
 */
final class SetVolumeRow
{
    /**
     * The code of the set the row belongs to: the one it declares, else the one
     * among its identifiers that is the ISBN of a set of the catalogue.
     *
     * @param array<string, mixed> $row
     * @throws \RuntimeException when the row declares one and there is nowhere to store it yet
     */
    public static function code(\mysqli $db, array $row): ?string
    {
        if (!SharedIsbn::available($db)) {
            if (trim((string) ($row['isbn_set'] ?? '')) !== '') {
                throw new \RuntimeException(SharedIsbn::unavailableMessage());
            }
            return null;
        }
        return SharedIsbn::canonical((string) ($row['isbn_set'] ?? ''))
            ?? SharedIsbn::firstSetCode($db, [$row['isbn13'] ?? null, $row['isbn10'] ?? null, $row['ean'] ?? null]);
    }

    /**
     * The volume the row is about, null when the catalogue does not have it yet.
     *
     * @param array<string, mixed> $row
     * @param bool $foreignId the id of the row is another program's (LibraryThing):
     *        it confirms a volume only together with the series number, and never
     *        one with an identifier of its own that is not the row's
     * @throws \RuntimeException when more than one volume could be the one
     */
    public static function volume(\mysqli $db, array $row, string $code, bool $foreignId = false): ?int
    {
        $declared = SharedIsbn::canonical((string) ($row['isbn_set'] ?? '')) !== null;
        $ownsCode = SharedIsbn::ownColumnsWith($row, $code) !== [];
        $title = self::fold((string) ($row['titolo'] ?? ''));
        $number = self::number($row);
        $candidates = [];
        $volumes = SharedIsbn::records($db, $code);
        $numbers = array_map(self::number(...), $volumes);
        foreach ($volumes as $volume) {
            $holder = SharedIsbn::ownColumnsWith($volume, $code) !== [];
            if ($declared && !$ownsCode && $holder && empty($volume['isbn_set'])) {
                continue; // the row says the code is not its own, on this record it is
            }
            $sameTitle = $title === '' || $title === self::fold((string) $volume['titolo']);
            $sameNumber = $number !== '' && $number === self::number($volume);
            // The id of the record, confirmed by its place in the set or by its title,
            // unless the number in the row is the one of another volume.
            if ((int) $volume['id'] === (int) ($row['id'] ?? 0)
                && ($foreignId
                    ? $sameNumber && !self::otherIdentifiers($row, $volume, $code)
                    : $sameNumber || ($sameTitle && ($number === '' || !in_array($number, $numbers, true))))) {
                return (int) $volume['id'];
            }
            if ($sameTitle && !self::otherIdentifiers($row, $volume, $code)) {
                $candidates[] = ['id' => (int) $volume['id'], 'number' => self::number($volume), 'holder' => $holder];
            }
        }
        // Without a title, a row that names by id a book outside the set is about
        // that book, unless its number is the one of a volume.
        $id = trim((string) ($row['id'] ?? ''));
        if ($title === '' && !$foreignId && ctype_digit($id) && (int) $id > 0
            && !in_array((int) $id, array_map(static fn (array $v): int => (int) $v['id'], $volumes), true)
            && ($number === '' || !in_array($number, $numbers, true))) {
            return null;
        }
        if ($number !== '' && $candidates !== []) {
            $same = array_values(array_filter($candidates, static fn (array $c): bool => $c['number'] === $number));
            // Every volume with this title has another number: this one is new.
            if ($same === [] && !in_array('', array_column($candidates, 'number'), true)) {
                return null;
            }
            $candidates = $same !== [] ? $same : $candidates;
            $certain = $same !== [];
        } else {
            $certain = $title !== '';
        }
        if ($candidates === [] && $title !== '') {
            return null;
        }
        // Our own export says with an empty isbn_set which record has the code as its own.
        if (count($candidates) > 1 && !$declared && $ownsCode && ($row['isbn_set_provided'] ?? false) === true) {
            $candidates = array_values(array_filter($candidates, static fn (array $c): bool => $c['holder']));
        }
        if (count($candidates) !== 1 || !$certain) {
            throw new \RuntimeException(self::ambiguousMessage());
        }
        return $candidates[0]['id'];
    }

    /**
     * Whether a book that is not in the set yet can be the volume of the row: it
     * is not another edition, nor another volume by its number, nor a volume of a
     * different set (that one is moved only when the row names it by id).
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $book id, isbn10, isbn13, ean, isbn_set and numero_serie
     */
    public static function mayJoin(\mysqli $db, array $row, array $book, string $code, bool $byId): bool
    {
        if (in_array((int) $book['id'], array_map(static fn (array $v): int => (int) $v['id'], SharedIsbn::records($db, $code)), true)) {
            return false; // volume() has already said it is not that one
        }
        if ($byId) {
            return true;
        }
        $mine = self::number($row);
        $its = self::number($book);
        return empty($book['isbn_set']) && !self::otherIdentifiers($row, $book, $code) && ($mine === '' || $its === '' || $mine === $its);
    }

    /**
     * Whether the row and the record both have identifiers of their own, the code
     * of the set aside, and none in common.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $record
     */
    private static function otherIdentifiers(array $row, array $record, string $code): bool
    {
        $own = static fn (array $r): array => array_diff(array_filter(array_map(
            static fn (string $column): string => SharedIsbn::canonical((string) ($r[$column] ?? '')) ?? strtoupper(trim((string) ($r[$column] ?? ''))),
            ['isbn13', 'isbn10', 'ean']
        )), [$code]);
        $mine = $own($row);
        $its = $own($record);
        return $mine !== [] && $its !== [] && array_intersect($mine, $its) === [];
    }

    /**
     * Taken by the importers around the search for the volume and its insertion:
     * no unique key keeps two imports from adding the same volume at once. One for
     * each code of the row, set or not yet: another import can only record one of
     * them as the ISBN of a set while it holds the same lock. To be taken before
     * the first read, and before the transaction, whose first read fixes what it sees.
     *
     * @param array<string, mixed> $row
     * @return list<string> the locks, for unlock()
     * @throws \RuntimeException when another import holds one for too long
     */
    public static function lock(\mysqli $db, array $row): array
    {
        $codes = array_filter(array_map(
            static fn (string $column): ?string => SharedIsbn::canonical((string) ($row[$column] ?? '')),
            ['isbn_set', 'isbn13', 'isbn10', 'ean']
        ));
        if ($codes === [] || !SharedIsbn::available($db)) {
            return [];
        }
        $codes = array_unique($codes);
        // Always in the same order, so that two rows never wait for each other.
        sort($codes, SORT_STRING);
        $database = (string) $db->query('SELECT DATABASE()')->fetch_row()[0];
        $taken = [];
        try {
            foreach ($codes as $code) {
                $name = 'pinakes-set:' . md5($database . "\0" . $code);
                $stmt = $db->prepare('SELECT GET_LOCK(?, 10)');
                $stmt->bind_param('s', $name);
                $stmt->execute();
                $locked = (int) ($stmt->get_result()->fetch_row()[0] ?? 0) === 1;
                $stmt->close();
                if (!$locked) {
                    throw new \RuntimeException('Timed out while waiting for the lock of a multi-volume set.');
                }
                $taken[] = $name;
            }
        } catch (\Throwable $e) {
            self::unlock($db, $taken);
            throw $e;
        }
        return $taken;
    }

    /** @param list<string> $names what lock() returned */
    public static function unlock(\mysqli $db, array $names): void
    {
        foreach (array_reverse($names) as $name) {
            try {
                $stmt = $db->prepare('SELECT RELEASE_LOCK(?)');
                $stmt->bind_param('s', $name);
                $stmt->execute();
                $stmt->close();
            } catch (\Throwable $e) {
                // The connection is gone, and the lock with it.
                SecureLogger::warning('SetVolumeRow: lock not released', ['error' => $e->getMessage()]);
            }
        }
    }

    /**
     * Whether two rows of one file, or a row and the book just written from
     * another, are two volumes: same series, different numbers. That is how a
     * file that knows nothing of sets lists them.
     *
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     */
    public static function twoVolumes(array $a, array $b): bool
    {
        $series = self::fold((string) ($a['collana'] ?? ''));
        return $series !== '' && $series === self::fold((string) ($b['collana'] ?? ''))
            && self::number($a) !== '' && self::number($b) !== '' && self::number($a) !== self::number($b);
    }

    /**
     * The row with the code of the set in isbn_set and no longer among its own
     * identifiers, unless the book it goes to has it as its own (or, for a new
     * book of our own export, unless nobody has it and the file says so).
     *
     * @param array<string, mixed> $row
     * @return array{0: array<string, mixed>, 1: list<string>} the row and the columns the code was taken from
     */
    public static function withSharedCode(\mysqli $db, array $row, string $code, ?int $bookId): array
    {
        $columns = SharedIsbn::ownColumnsWith($row, $code);
        if ($columns === []) {
            return [$row, []];
        }
        $holder = null;
        foreach (SharedIsbn::records($db, $code) as $volume) {
            if (SharedIsbn::ownColumnsWith($volume, $code) !== []) {
                $holder = (int) $volume['id'];
                break;
            }
        }
        $ownByFile = ($row['isbn_set_provided'] ?? false) === true && trim((string) ($row['isbn_set'] ?? '')) === '';
        if (($holder !== null && $holder === $bookId) || ($holder === null && $ownByFile)) {
            return [$row, []];
        }
        foreach ($columns as $column) {
            $row[$column] = null;
        }
        $row['isbn_set'] = $code;
        $row['isbn_set_provided'] = true;
        return [$row, $columns];
    }

    /** isbn_set of a book just written by an import, inside its transaction. */
    public static function store(\mysqli $db, int $bookId, ?string $code): void
    {
        if (!SharedIsbn::available($db)) {
            return;
        }
        $stmt = $db->prepare('UPDATE libri SET isbn_set = ? WHERE id = ? AND deleted_at IS NULL');
        $stmt->bind_param('si', $code, $bookId);
        $stmt->execute();
        $stmt->close();
    }

    /**
     * The books of a LibraryThing export with the ISBN of the set in the ISBN of
     * the volumes that have none of their own. The format has no other place for
     * it, so only where the file can be read back: when every volume of the set
     * is in one series with its own number. Otherwise the ISBN stays empty, as
     * two rows with one ISBN would be taken for the same book.
     *
     * @param list<array<string, mixed>> $books
     * @return list<array<string, mixed>>
     */
    public static function forLibraryThing(\mysqli $db, array $books): array
    {
        $readable = [];
        foreach ($books as $i => $book) {
            $code = (string) ($book['isbn_set'] ?? '');
            if (preg_match('/\A97[89]\d{10}\z/', $code) !== 1 || !empty($book['isbn13']) || !empty($book['isbn10'])) {
                continue;
            }
            $readable[$code] ??= self::numbered(SharedIsbn::records($db, $code));
            if ($readable[$code]) {
                $books[$i]['isbn13'] = $code;
            }
        }
        return $books;
    }

    /** @param list<array<string, mixed>> $volumes */
    private static function numbered(array $volumes): bool
    {
        foreach ($volumes as $i => $volume) {
            // "speciale" is not told from the name of the series when it is read back.
            $cell = LibraryThingSeries::format((string) ($volume['collana'] ?? ''), (string) ($volume['numero_serie'] ?? ''));
            if (self::number($volume) !== '' && LibraryThingSeries::parse($cell)['number'] === null) {
                return false;
            }
            for ($j = 0; $j < $i; $j++) {
                if (!self::twoVolumes($volume, $volumes[$j])) {
                    return false;
                }
            }
        }
        return true;
    }

    public static function ambiguousMessage(): string
    {
        return __('Riga non importata: più volumi del catalogo hanno questo ISBN e la riga non dice quale. Indica il titolo del volume o il numero di serie.');
    }

    /**
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     */
    public static function sameNumber(array $a, array $b): bool
    {
        return self::number($a) !== '' && self::number($a) === self::number($b);
    }

    /** @param array<string, mixed> $record */
    private static function number(array $record): string
    {
        $number = self::fold((string) ($record['numero_serie'] ?? ''));
        return ctype_digit($number) ? (string) (int) $number : $number;
    }

    private static function fold(string $text): string
    {
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $text)), 'UTF-8');
    }

    private function __construct()
    {
    }
}
