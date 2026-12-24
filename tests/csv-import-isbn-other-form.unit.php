<?php
declare(strict_types=1);

/**
 * CSV import: an ISBN-10 and its ISBN-13 are one number. A row with one of them finds
 * the book that has only the other; it used to create a second copy of the title.
 *
 * Run: php tests/csv-import-isbn-other-form.unit.php
 */

$t = require __DIR__ . '/helpers/flows-review-d3.php';
$db = $t->db;
$prefix = 'ZZ_CSVOF_' . $t->run;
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

$t->section('the book has one form, the file the other');
[$id, $title] = $mkBook('Thirteen', ['isbn13' => $to13($isbn10(1))]);
$result = $import(['titolo' => "{$title} new", 'isbn10' => $isbn10(1)]);
$t->check($result['action'] === 'updated' && (int) $result['id'] === $id, 'a row with the ISBN-10 finds the book with the ISBN-13', json_encode($result));
$t->check([$book($id)['isbn10'], $book($id)['isbn13']] === [$isbn10(1), $to13($isbn10(1))], 'the book now has both', json_encode([$book($id)['isbn10'], $book($id)['isbn13']]));
[$id, $title] = $mkBook('Ten', ['isbn10' => $isbn10(2)]);
$result = $import(['titolo' => "{$title} new", 'isbn13' => $to13($isbn10(2))]);
$t->check($result['action'] === 'updated' && (int) $result['id'] === $id, 'a row with the ISBN-13 finds the book with the ISBN-10', json_encode($result));
$t->check([$book($id)['isbn10'], $book($id)['isbn13']] === [$isbn10(2), $to13($isbn10(2))], 'the book now has both', json_encode([$book($id)['isbn10'], $book($id)['isbn13']]));

$t->section('what must stay as it was');
[$exact] = $mkBook('Exact', ['isbn10' => $isbn10(3)]);
[$other] = $mkBook('Converted', ['isbn13' => $to13($isbn10(3))]);
$found = (new ReflectionMethod($importer, 'findExistingBook'))->invoke($importer, $db, ['titolo' => 'x', 'isbn10' => $isbn10(3), 'isbn13' => '']);
$t->check($found === $exact, 'the ISBN as written in the file comes first', json_encode([$found, $exact, $other]));
[$gone] = $mkBook('Deleted', ['isbn13' => $to13($isbn10(4)), 'deleted_at' => '2026-01-01 00:00:00']);
$result = $import(['titolo' => "{$prefix} Again", 'isbn10' => $isbn10(4)]);
$t->check($result['action'] === 'created', 'a deleted book is not matched', json_encode($result));
$twelve = '979' . substr($to13($isbn10(5)), 3, 9);
$sum = 0;
for ($i = 0; $i < 12; $i++) {
    $sum += (int) $twelve[$i] * ($i % 2 === 0 ? 1 : 3);
}
$isbn979 = $twelve . (10 - $sum % 10) % 10;
$result = $import(['titolo' => "{$prefix} 979", 'isbn13' => $isbn979]);
$t->check($result['action'] === 'created' && $book((int) $result['id'])['isbn13'] === $isbn979, 'an ISBN-13 without another form creates a book', json_encode($result));

$t->finish();
