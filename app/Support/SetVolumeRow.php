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
     */
    public static function code(\mysqli $db, array $row): ?string
    {
        if (!SharedIsbn::available($db)) {
            return null;
        }
        return SharedIsbn::canonical((string) ($row['isbn_set'] ?? ''))
            ?? SharedIsbn::firstSetCode($db, [$row['isbn13'] ?? null, $row['isbn10'] ?? null, $row['ean'] ?? null]);
    }

    /**
     * The volume the row is about, null when the catalogue does not have it yet.
     *
     * @param array<string, mixed> $row
     * @throws \RuntimeException when more than one volume could be the one
     */
    public static function volume(\mysqli $db, array $row, string $code): ?int
    {
        $declared = SharedIsbn::canonical((string) ($row['isbn_set'] ?? '')) !== null;
        $ownsCode = SharedIsbn::ownColumnsWith($row, $code) !== [];
        $title = self::fold((string) ($row['titolo'] ?? ''));
        $number = self::number($row);
        $candidates = [];
        foreach (SharedIsbn::records($db, $code) as $volume) {
            $holder = SharedIsbn::ownColumnsWith($volume, $code) !== [];
            if ($declared && !$ownsCode && $holder && empty($volume['isbn_set'])) {
                continue; // the row says the code is not its own, on this record it is
            }
            // The number of the record, confirmed by its title or by its place in the set.
            if ((int) $volume['id'] === (int) ($row['id'] ?? 0)
                && ($title === '' || $title === self::fold((string) $volume['titolo'])
                    || ($number !== '' && $number === self::number($volume)))) {
                return (int) $volume['id'];
            }
            if ($title === '' || $title === self::fold((string) $volume['titolo'])) {
                $candidates[] = ['id' => (int) $volume['id'], 'number' => self::number($volume), 'holder' => $holder];
            }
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
            $unnumbered = array_values(array_filter($candidates, static fn (array $c): bool => $c['number'] === ''));
            $candidates = count($candidates) > 1 && count($unnumbered) === 1 ? $unnumbered : $candidates;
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
            throw new \RuntimeException(__('Riga non importata: più volumi del catalogo hanno questo ISBN e la riga non dice quale. Indica il titolo del volume o il numero di serie.'));
        }
        return $candidates[0]['id'];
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
            for ($j = 0; $j < $i; $j++) {
                if (!self::twoVolumes($volume, $volumes[$j])) {
                    return false;
                }
            }
        }
        return true;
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
