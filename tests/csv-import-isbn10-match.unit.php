<?php
declare(strict_types=1);

/**
 * CSV import: a row that carries only the ISBN-10 of a book in the catalogue updates
 * that book. The lookup knew ISBN-13 and EAN only, so the row was inserted and failed
 * on the UNIQUE index with a database error.
 *
 * The ISBN-13 the book already has is the same number in its other form: a file that
 * carries one form must not erase the other.
 *
 * Run: php tests/csv-import-isbn10-match.unit.php
 */

$t = require __DIR__ . '/helpers/flows-review-d3.php';
$db = $t->db;
$prefix = 'ZZ_CSVI10_' . $t->run;
$like = $db->real_escape_string($prefix) . '%';
$t->onCleanup(static function () use ($db, $like): void {
    $ids = array_map(static fn (array $r): int => (int) $r[0], $db->query("SELECT id FROM libri WHERE titolo LIKE '{$like}'")->fetch_all(MYSQLI_NUM));
    if ($ids !== []) {
        $in = implode(',', $ids);
        $db->query("DELETE FROM log_modifiche WHERE tabella = 'libri' AND record_id IN ({$in})");
        $db->query("DELETE FROM copie WHERE libro_id IN ({$in})");
        $db->query("DELETE FROM libri WHERE id IN ({$in})");
    }
    $db->query("DELETE FROM collane WHERE nome LIKE '{$like}'");
    $db->query("DELETE FROM generi WHERE nome LIKE '{$like}' AND parent_id IS NOT NULL");
    $db->query("DELETE FROM generi WHERE nome LIKE '{$like}'");
    $db->query("DELETE FROM editori WHERE nome LIKE '{$like}'");
    $db->query("DELETE FROM autori WHERE nome LIKE '{$like}'");
});
$mkBook = static function (string $label, array $cols = []) use ($db, $prefix): array {
    $title = "{$prefix} {$label}";
    $set = '';
    foreach ($cols as $col => $value) {
        $set .= ", `{$col}` = '" . $db->real_escape_string((string) $value) . "'";
    }
    $db->query("INSERT INTO libri SET titolo = '" . $db->real_escape_string($title) . "', copie_totali = 1, copie_disponibili = 1, created_at = NOW(), updated_at = NOW(){$set}");
    return [(int) $db->insert_id, $title];
};
$book = static fn (int $id): array => $db->query("SELECT * FROM libri WHERE id = {$id} AND deleted_at IS NULL")->fetch_assoc() ?? [];

$importer = new \App\Controllers\CsvImportController();
$import = static function (array $row, array $families = []) use ($db, $importer): array {
    $stats = [];
    return $importer->importParsedRow($db, $importer->normalizeImportRow($row), $families, $stats);
};
// Valid ISBN-10 nobody else has, and its ISBN-13.
$isbn10 = static function (int $n) use ($t): string {
    $nine = str_pad((string) (hexdec(substr($t->run, 0, 7)) % 10000000), 7, '0', STR_PAD_LEFT) . sprintf('%02d', $n);
    $sum = 0;
    for ($i = 0; $i < 9; $i++) {
        $sum += (10 - $i) * (int) $nine[$i];
    }
    $digit = (11 - $sum % 11) % 11;
    return $nine . ($digit === 10 ? 'X' : (string) $digit);
};
$to13 = static fn (string $ten): string => (string) \App\Support\IsbnFormatter::isbn10ToIsbn13($ten);

$t->section('1. the book has the ISBN-10 only');
[$id, $title] = $mkBook('Ten', ['isbn10' => $isbn10(1)]);
try {
    $result = $import(['titolo' => "{$title} new", 'isbn10' => $isbn10(1)]);
} catch (Throwable $e) {
    $result = ['error' => $e->getMessage()];
}
$t->check(($result['action'] ?? '') === 'updated' && (int) ($result['id'] ?? 0) === $id, 'the row updates that book', json_encode($result));
$t->check(($book($id)['titolo'] ?? '') === "{$title} new", 'with the title of the file', (string) ($book($id)['titolo'] ?? ''));

$t->section('2. the book has both forms, the file one');
[$id, $title] = $mkBook('Both', ['isbn10' => $isbn10(2), 'isbn13' => $to13($isbn10(2))]);
try {
    $result = $import(['titolo' => $title, 'isbn10' => $isbn10(2)]);
} catch (Throwable $e) {
    $result = ['error' => $e->getMessage()];
}
$t->check((int) ($result['id'] ?? 0) === $id, 'a file with the ISBN-10 finds it', json_encode($result));
$t->check(($book($id)['isbn13'] ?? null) === $to13($isbn10(2)), 'and leaves its ISBN-13', (string) ($book($id)['isbn13'] ?? 'NULL'));
$result = $import(['titolo' => $title, 'isbn13' => $to13($isbn10(2))]);
$t->check((int) ($result['id'] ?? 0) === $id && ($book($id)['isbn10'] ?? null) === $isbn10(2), 'a file with the ISBN-13 leaves its ISBN-10', (string) ($book($id)['isbn10'] ?? 'NULL'));

$t->section('3. what must stay as it was');
[$id, $title] = $mkBook('Replaced', ['isbn10' => $isbn10(3), 'isbn13' => $to13($isbn10(3))]);
$result = $import(['id' => (string) $id, 'titolo' => $title, 'isbn13' => $to13($isbn10(4))]);
$t->check((int) $result['id'] === $id && $book($id)['isbn13'] === $to13($isbn10(4)) && $book($id)['isbn10'] === null, 'an ISBN corrected in the file does not keep the old ISBN-10', json_encode([$book($id)['isbn13'], $book($id)['isbn10']]));
$result = $import(['titolo' => "{$prefix} Unknown", 'isbn10' => $isbn10(5)]);
$t->check($result['action'] === 'created', 'an ISBN-10 nobody has creates a book', json_encode($result));
$db->query("UPDATE libri SET deleted_at = NOW() WHERE id = " . (int) $result['id']);
$db->query("UPDATE libri SET isbn10 = NULL WHERE id = " . (int) $result['id']);
$again = $import(['titolo' => "{$prefix} Unknown", 'isbn10' => $isbn10(5)]);
$t->check($again['action'] === 'created', 'a deleted book is not matched', json_encode($again));

$t->finish();
