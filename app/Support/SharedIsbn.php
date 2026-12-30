<?php
declare(strict_types=1);

namespace App\Support;

/**
 * The ISBN of a multi-volume set, shared by the records of its volumes (#427).
 *
 * isbn10, isbn13 and ean are UNIQUE: each names one record, and every lookup
 * that can answer with one book only keeps using them alone. libri.isbn_set is
 * the other thing a volume can carry: the code printed on the whole set. It is
 * stored in one form (ISBN-13, or the digits of a barcode) and is not unique.
 *
 * The volumes of a set are the live books with that isbn_set, plus the one that
 * has the code among its own identifiers: usually the first volume, recorded
 * before anybody knew there were others. That record needs no change.
 */
final class SharedIsbn
{
    /**
     * Whether libri.isbn_set is there: it is not between the deployment of the
     * code and the run of the migration.
     */
    public static function available(\mysqli $db): bool
    {
        /** @var \WeakMap<\mysqli, bool>|null $known */
        static $known = null;
        $known ??= new \WeakMap();
        if (!isset($known[$db])) {
            try {
                $result = $db->query("SHOW COLUMNS FROM libri LIKE 'isbn\\_set'");
                $known[$db] = $result instanceof \mysqli_result && $result->num_rows > 0;
            } catch (\Throwable $e) {
                SecureLogger::warning('SharedIsbn: column probe failed', ['error' => $e->getMessage()]);
                return false;
            }
        }
        return $known[$db];
    }

    /** Why a set ISBN cannot be saved before the migration: never dropped in silence. */
    public static function unavailableMessage(): string
    {
        return __("ISBN dell'opera completa non salvato: il database non è ancora aggiornato. Completa l'aggiornamento e riprova.");
    }

    /**
     * What to show as the identifier of a book in a list: its own one, else the
     * ISBN of the set.
     *
     * @param array<string, mixed> $book
     */
    public static function displayCode(array $book): string
    {
        foreach (['isbn13', 'isbn10', 'ean', 'isbn_set'] as $column) {
            if (!empty($book[$column])) {
                return (string) $book[$column];
            }
        }
        return '';
    }

    /** The column for a SELECT list, NULL under the same name before the migration. */
    public static function select(\mysqli $db, string $alias = 'l'): string
    {
        return self::column($db, $alias) . ' AS isbn_set';
    }

    /** The column for a condition; NULL, which matches nothing, before the migration. */
    public static function column(\mysqli $db, string $alias = 'l'): string
    {
        return self::available($db) ? "{$alias}.isbn_set" : 'NULL';
    }

    /**
     * The condition of an "ISBN or EAN" filter box (part of a code, or quoted):
     * the three identifiers as always, and isbn_set. A whole ISBN finds every
     * volume of its set, in whichever form it is typed.
     *
     * @return array{sql: string, params: list<string>, types: string}|null
     */
    public static function filterCondition(\mysqli $db, string $value, string $alias = 'l'): ?array
    {
        $columns = ["{$alias}.isbn10", "{$alias}.isbn13", "{$alias}.ean"];
        if (self::available($db)) {
            $columns[] = "{$alias}.isbn_set";
        }
        $condition = ExactSearch::filterCondition($columns, $value);
        return $condition === null ? null : self::orVolumes($db, $condition, $value, "{$alias}.");
    }

    /**
     * The condition of a search box, also true for every volume of the set whose
     * ISBN was typed, in either form and with or without quotes. The record that
     * has the code as its own ISBN-13 is one of them when the ISBN-10 is typed.
     *
     * @template T of array{sql: string, params: list<string>, types: string}
     * @param T $condition
     * @return T
     */
    public static function orVolumes(\mysqli $db, array $condition, string $value, string $prefix = 'l.'): array
    {
        $ids = self::volumeIds($db, [$value]);
        if ($ids !== []) {
            $condition['sql'] = "({$condition['sql']} OR {$prefix}id IN (" . implode(',', $ids) . '))';
        }
        return $condition;
    }

    /**
     * The ids of the volumes of the sets with these codes, as somebody typed them.
     * Empty when none is the code of a set.
     *
     * @param array<array-key, string|null> $codes
     * @param bool $public only what the public catalogue shows, as if the rest did not exist
     * @return list<int>
     */
    public static function volumeIds(\mysqli $db, array $codes, bool $public = false): array
    {
        $ids = [];
        foreach ($codes as $code) {
            $code = self::canonical(ExactSearch::singlePhrase((string) $code) ?? $code);
            foreach ($code !== null ? self::volumes($db, $code, $public) : [] as $volume) {
                $ids[(int) $volume['id']] = true;
            }
        }
        return array_keys($ids);
    }

    /**
     * The form isbn_set is stored in: an ISBN-10 becomes its ISBN-13 and a
     * 12-digit UPC its EAN-13, so that every volume carries the same value. As
     * for isbn13, the check digit is not enforced: misprinted ISBNs exist.
     *
     * @return string|null null for an empty value
     * @throws \InvalidArgumentException when it is not an ISBN or a barcode
     */
    public static function normalize(?string $input): ?string
    {
        $input = trim((string) $input);
        if ($input === '') {
            return null;
        }
        // 10 and 13 are of the label before a separator or a whole code, else of the code.
        // The label and the separators go whether or not the check digit is right.
        $code = (string) preg_replace('/\A[\s\x{00A0}]*ISBN(?:-?1[03](?=[:\s\x{00A0}]|(?:[^\dX]*[\dX]){10}(?:(?:\D*\d){3})?[^\dX]*$))?[\s\x{00A0}]*:?/iu', '', $input);
        $code = strtoupper((string) preg_replace('/[\p{Pd}\p{Z}\s.\x{00AD}]/u', '', $code));
        if (preg_match('/\A\d{9}[\dX]\z/', $code) === 1) {
            return IsbnFormatter::isbn10ToIsbn13($code) ?? $code;
        }
        if (preg_match('/\A(?:\d{8}|\d{12,14})\z/', $code) !== 1) {
            throw new \InvalidArgumentException(__("ISBN dell'opera completa non valido: servono 10 o 13 cifre, oppure le cifre del codice a barre."));
        }
        return strlen($code) === 12 ? '0' . $code : $code;
    }

    /** normalize() for a value that is only compared: anything unusable is null. */
    public static function canonical(?string $input): ?string
    {
        try {
            return self::normalize($input);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    /**
     * Every way the code can be written in isbn10, isbn13, ean or isbn_set.
     *
     * @return list<string>
     */
    public static function forms(string $code): array
    {
        $canonical = self::canonical($code);
        if ($canonical === null) {
            return [];
        }
        $forms = [$canonical];
        $isbn10 = IsbnFormatter::bookVariants($canonical)['isbn10'] ?? null;
        if ($isbn10 !== null) {
            $forms[] = $isbn10;
        }
        if (strlen($canonical) === 13 && $canonical[0] === '0') {
            $forms[] = substr($canonical, 1);
        }
        return $forms;
    }

    /**
     * The columns among isbn13, isbn10 and ean where the record has this code,
     * in any of its forms.
     *
     * @param array<string, mixed> $record
     * @return list<string>
     */
    public static function ownColumnsWith(array $record, string $code): array
    {
        $canonical = self::canonical($code);
        return array_values(array_filter(
            ['isbn13', 'isbn10', 'ean'],
            static fn (string $column): bool => $canonical !== null && self::canonical((string) ($record[$column] ?? '')) === $canonical
        ));
    }

    /**
     * The live volumes of the set with this code, in the order of their series
     * number. Empty unless at least one book has it as isbn_set: a code that is
     * only the identifier of one record is not the code of a set.
     *
     * @param bool $public leave out what the public catalogue does not show
     * @return list<array<string, mixed>>
     */
    public static function volumes(\mysqli $db, string $code, bool $public = false): array
    {
        $rows = self::records($db, $code, $public);
        foreach ($rows as $row) {
            if (!empty($row['isbn_set']) && self::canonical((string) $row['isbn_set']) === self::canonical($code)) {
                return $rows;
            }
        }
        return [];
    }

    /**
     * The live books with this code, as their own or as the ISBN of the set,
     * whether or not it is the code of a set yet.
     *
     * @return list<array<string, mixed>>
     */
    public static function records(\mysqli $db, string $code, bool $public = false): array
    {
        $forms = self::forms($code);
        if ($forms === [] || !self::available($db)) {
            return [];
        }
        $in = implode(',', array_fill(0, count($forms), '?'));
        $params = array_merge($forms, $forms, $forms, $forms);
        $visible = $public ? BookVisibility::catalogue($db, 'l') : '1=1';
        $stmt = $db->prepare("
            SELECT l.id, l.titolo, l.sottotitolo, l.numero_serie, l.collana, l.isbn10, l.isbn13, l.ean, l.isbn_set,
                   (SELECT a.nome FROM libri_autori la JOIN autori a ON la.autore_id = a.id
                    WHERE la.libro_id = l.id AND la.ruolo = 'principale'
                    ORDER BY COALESCE(la.ordine_credito, 2147483647), la.autore_id LIMIT 1) AS autore_principale
            FROM libri l
            WHERE (l.isbn_set IN ({$in}) OR l.isbn13 IN ({$in}) OR l.isbn10 IN ({$in}) OR l.ean IN ({$in}))
              AND l.deleted_at IS NULL AND {$visible}
            ORDER BY l.numero_serie IS NULL OR l.numero_serie = '', CAST(l.numero_serie AS UNSIGNED), l.numero_serie, l.id
        ");
        $stmt->bind_param(str_repeat('s', count($params)), ...$params);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return $rows;
    }

    /**
     * The first of these codes that is the ISBN of a set in the catalogue.
     *
     * @param array<array-key, string|null> $codes
     */
    public static function firstSetCode(\mysqli $db, array $codes): ?string
    {
        $wanted = array_values(array_unique(array_filter(array_map(self::canonical(...), array_values($codes)))));
        if ($wanted === [] || !self::available($db)) {
            return null;
        }
        $in = implode(',', array_fill(0, count($wanted), '?'));
        $stmt = $db->prepare("SELECT DISTINCT l.isbn_set FROM libri l WHERE l.isbn_set IN ({$in}) AND l.deleted_at IS NULL");
        $stmt->bind_param(str_repeat('s', count($wanted)), ...$wanted);
        $stmt->execute();
        $found = array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'isbn_set');
        $stmt->close();
        return array_values(array_intersect($wanted, $found))[0] ?? null;
    }

    /**
     * The set a record belongs to and its other volumes. For the record that has
     * the code among its own identifiers the set is known from the others.
     *
     * @param array<string, mixed> $book a libri row with id, isbn10, isbn13, ean and isbn_set
     * @return array{code: string|null, others: list<array<string, mixed>>}
     */
    public static function setOf(\mysqli $db, array $book, bool $public = false): array
    {
        $code = self::canonical((string) ($book['isbn_set'] ?? ''))
            ?? self::firstSetCode($db, [$book['isbn13'] ?? null, $book['isbn10'] ?? null, $book['ean'] ?? null]);
        if ($code === null) {
            return ['code' => null, 'others' => []];
        }
        $id = (int) ($book['id'] ?? 0);
        $others = array_filter(self::volumes($db, $code, $public), static fn (array $row): bool => (int) $row['id'] !== $id);
        return ['code' => $code, 'others' => array_values($others)];
    }

    /**
     * SQL for the ISBN-10 of an ISBN-13 column, NULL where there is none. The
     * search index stores both: a set entered by its ISBN-10 is kept as ISBN-13
     * and must still be found by the number the reader has in hand. As in
     * forms(), a misprinted ISBN-13 (wrong check digit) has none.
     */
    public static function isbn10Sql(string $column): string
    {
        $sum = implode(' + ', array_map(
            static fn (int $i): string => (10 - $i) . " * SUBSTRING({$column}, " . ($i + 4) . ', 1)',
            range(0, 8)
        ));
        $check = implode(' + ', array_map(
            static fn (int $i): string => ($i % 2 === 1 ? 1 : 3) . " * SUBSTRING({$column}, {$i}, 1)",
            range(1, 13)
        ));
        // Nested, so that the sums are only made on thirteen digits.
        return "IF({$column} REGEXP '^978[0-9]{10}$', IF(MOD({$check}, 10) = 0, CONCAT(SUBSTRING({$column}, 4, 9),"
            . " ELT(1 + MOD(11 - MOD({$sum}, 11), 11), '0', '1', '2', '3', '4', '5', '6', '7', '8', '9', 'X')), NULL), NULL)";
    }

    private function __construct()
    {
    }
}
