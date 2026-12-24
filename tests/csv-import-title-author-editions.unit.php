<?php
declare(strict_types=1);

/**
 * CSV import: title and first author are the last way to find the book of a row. They
 * must not pick another edition: a row with a different ISBN or EAN used to overwrite the
 * first book with that title and author, and the edition of the catalogue was lost.
 *
 * Run: php tests/csv-import-title-author-editions.unit.php
 */

$t = require __DIR__ . '/helpers/flows-review-d3.php';
$db = $t->db;
$prefix = 'ZZ_CSVTA_' . $t->run;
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

$author = "{$prefix} Author";
$ids = static fn (int $id): array => [$book($id)['isbn13'] ?? null, $book($id)['ean'] ?? null];
$count = static fn (string $title): int => (int) $t->scalar("SELECT COUNT(*) FROM libri WHERE deleted_at IS NULL AND titolo = '" . $db->real_escape_string($title) . "'");
// The first book of each case comes from an import too: it links the author.
$first = static function (string $label, array $row = []) use ($import, $prefix, $author): array {
    $title = "{$prefix} {$label}";
    return [(int) $import(['titolo' => $title, 'autori' => $author] + $row)['id'], $title];
};

$t->section('another edition');
[$id, $title] = $first('Editions', ['isbn13' => $to13($isbn10(1)), 'anno_pubblicazione' => '1990']);
$result = $import(['titolo' => $title, 'autori' => $author, 'isbn13' => $to13($isbn10(2)), 'anno_pubblicazione' => '2020']);
$t->check($result['action'] === 'created' && (int) $result['id'] !== $id, 'a different ISBN is a new book', json_encode($result));
$t->check($ids($id)[0] === $to13($isbn10(1)) && (int) $book($id)['anno_pubblicazione'] === 1990, 'the first edition keeps its ISBN and year', json_encode([$ids($id), $book($id)['anno_pubblicazione']]));
$ean = static function (int $n) use ($isbn10): string {
    $twelve = '29' . '0' . substr($isbn10($n), 0, 9);
    $sum = 0;
    for ($i = 0; $i < 12; $i++) {
        $sum += (int) $twelve[$i] * ($i % 2 === 0 ? 1 : 3);
    }
    return $twelve . (10 - $sum % 10) % 10;
};
[$id, $title] = $first('EAN editions', ['ean' => $ean(3)]);
$result = $import(['titolo' => $title, 'autori' => $author, 'ean' => $ean(4)]);
$t->check($result['action'] === 'created' && $ids($id)[1] === $ean(3), 'a different EAN is a new book', json_encode([$result, $ids($id)]));

$t->section('a row without ISBN and EAN');
[$withIsbn, $title] = $first('Choice', ['isbn13' => $to13($isbn10(5))]);
$db->query("INSERT INTO libri SET titolo = '" . $db->real_escape_string($title) . "', copie_totali = 1, copie_disponibili = 1, created_at = NOW(), updated_at = NOW()");
$bare = (int) $db->insert_id;
$db->query("INSERT INTO libri_autori (libro_id, autore_id, ruolo) SELECT {$bare}, autore_id, ruolo FROM libri_autori WHERE libro_id = {$withIsbn}");
$result = $import(['titolo' => $title, 'autori' => $author, 'numero_pagine' => '77']);
$t->check($result['action'] === 'updated' && (int) $result['id'] === $bare, 'goes to the book that has none either', json_encode([$result, $withIsbn, $bare]));
$t->check($ids($withIsbn)[0] === $to13($isbn10(5)), 'the other book keeps its ISBN', json_encode($ids($withIsbn)));

$third = (int) $import(['titolo' => $title, 'autori' => $author, 'isbn13' => $to13($isbn10(10))])['id'];
$db->query("DELETE FROM libri WHERE id = {$bare}");
$other = (int) $import(['titolo' => $title, 'autori' => $author, 'isbn13' => $to13($isbn10(11))])['id'];
$result = $import(['titolo' => $title, 'autori' => $author, 'numero_pagine' => '99']);
$t->check($result['action'] === 'created' && !in_array((int) $result['id'], [$withIsbn, $third, $other], true), 'is a new book when more than one edition has them: nothing says which', json_encode($result));

$t->section('what must stay as it was');
[$id, $title] = $first('Without');
$result = $import(['titolo' => $title, 'autori' => $author, 'isbn13' => $to13($isbn10(6))]);
$t->check($result['action'] === 'updated' && (int) $result['id'] === $id && $ids($id)[0] === $to13($isbn10(6)), 'a book without an ISBN takes the one of the file', json_encode([$result, $ids($id)]));
[$id, $title] = $first('Twice');
$result = $import(['titolo' => $title, 'autori' => $author]);
$t->check((int) $result['id'] === $id && $count($title) === 1, 'the same row twice is one book', json_encode($result));
[$id, $title] = $first('Only one', ['isbn13' => $to13($isbn10(7))]);
$result = $import(['titolo' => $title, 'autori' => $author, 'numero_pagine' => '88']);
$t->check((int) $result['id'] === $id && (int) $book($id)['numero_pagine'] === 88, 'a row without an ISBN still finds the only book with that title and author', json_encode($result));
$t->check($ids($id)[0] === $to13($isbn10(7)), 'and does not erase its ISBN', json_encode($ids($id)));
[$id, $title] = $first('Only one EAN', ['ean' => $ean(8)]);
$import(['titolo' => $title, 'autori' => $author]);
$t->check($ids($id)[1] === $ean(8), 'nor its EAN', json_encode($ids($id)));
[$id, $title] = $first('By id', ['isbn13' => $to13($isbn10(9))]);
$import(['id' => (string) $id, 'titolo' => $title, 'autori' => $author, 'isbn13' => '']);
$t->check($ids($id)[0] === null, 'an empty ISBN on a row with the id of the book still clears it', json_encode($ids($id)));

$t->finish();
