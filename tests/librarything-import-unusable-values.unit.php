<?php
declare(strict_types=1);

/**
 * LibraryThing import on a book already in the catalogue: what the file says in a way
 * the catalogue cannot use does not erase what the book has.
 *
 * A subject that is no genre, a price that is no number, a series number that an export
 * had to leave out, and the other series of the book, which no file carries. An empty
 * cell still clears its field.
 *
 * Run: php tests/librarything-import-unusable-values.unit.php
 */

$t = require __DIR__ . '/helpers/flows-review-d3.php';
$db = $t->db;
$prefix = 'ZZ_LTUV_' . $t->run;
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

$importer = new \App\Controllers\LibraryThingImportController();
$parseRow = new ReflectionMethod($importer, 'parseLibraryThingRow');
$getGenreId = new ReflectionMethod($importer, 'getGenreId');
$upsert = new ReflectionMethod($importer, 'upsertBook');
/** One row of a LibraryThing file, imported like processChunk() does. */
$import = static function (array $row) use ($db, $importer, $parseRow, $getGenreId, $upsert): array {
    $parsed = $parseRow->invoke($importer, array_map('strval', $row));
    return $upsert->invoke($importer, $db, $parsed, null, $getGenreId->invoke($importer, $db, (string) ($parsed['genere'] ?? '')));
};

$db->query("INSERT INTO generi (nome) VALUES ('" . $db->real_escape_string("{$prefix} Essays") . "')");
$genre = (int) $db->insert_id;

$t->section('subjects');
[$id, $title] = $mkBook('Genre', ['genere_id' => $genre]);
$import(['Book Id' => (string) $id, 'Title' => $title, 'Subjects' => "{$prefix} Italy -- History, Rome"]);
$t->check((int) $book($id)['genere_id'] === $genre, 'a subject that is no genre leaves the genre', (string) $book($id)['genere_id']);
$db->query("INSERT INTO generi (nome) VALUES ('" . $db->real_escape_string("{$prefix} Other") . "')");
$other = (int) $db->insert_id;
$import(['Book Id' => (string) $id, 'Title' => $title, 'Subjects' => "{$prefix} Other, Rome"]);
$t->check((int) $book($id)['genere_id'] === $other, 'a subject that is a genre replaces it', (string) $book($id)['genere_id']);
$import(['Book Id' => (string) $id, 'Title' => $title, 'Subjects' => '']);
$t->check($book($id)['genere_id'] === null, 'an empty cell clears it');

$t->section('amounts');
$hasValue = in_array('value', array_column($db->query('SHOW COLUMNS FROM libri')->fetch_all(MYSQLI_ASSOC), 'Field'), true);
foreach (['List Price' => 'prezzo', 'Purchase Price' => 'prezzo'] + ($hasValue ? ['Value' => 'value'] : []) as $header => $column) {
    [$id, $title] = $mkBook($header, [$column => '12.50']);
    $import(['Book Id' => (string) $id, 'Title' => $title, $header => 'gift']);
    $t->check((float) $book($id)[$column] === 12.5, "{$header}: a word leaves the stored amount", (string) $book($id)[$column]);
    $import(['Book Id' => (string) $id, 'Title' => $title, $header => '9.90']);
    $t->check((float) $book($id)[$column] === 9.9, "{$header}: a number replaces it", (string) $book($id)[$column]);
    $import(['Book Id' => (string) $id, 'Title' => $title, $header => '']);
    $t->check($book($id)[$column] === null, "{$header}: an empty cell clears it", (string) $book($id)[$column]);
}

$t->section('series');
$series = new \App\Models\SeriesRepository($db);
/** The series of the book: name => [number, 1 when it is the main one]. */
$memberships = static function (int $id) use ($db, $prefix): array {
    $out = [];
    foreach ($db->query("SELECT c.nome, lc.numero_serie, lc.is_principale FROM libri_collane lc JOIN collane c ON c.id = lc.collana_id WHERE lc.libro_id = {$id} ORDER BY c.nome")->fetch_all(MYSQLI_ASSOC) as $r) {
        $out[trim(substr($r['nome'], strlen($prefix)))] = [$r['numero_serie'], (int) $r['is_principale']];
    }
    return $out;
};
$cell = static fn (int $id): string => \App\Support\LibraryThingSeries::format((string) $book($id)['collana'], (string) $book($id)['numero_serie']);
foreach (['speciale', 'vol. 2, t. 1', '0'] as $number) {
    [$id, $title] = $mkBook("Number {$number}", ['collana' => "{$prefix} A", 'numero_serie' => $number]);
    $series->syncBookMemberships($id, "{$prefix} A", $number, ["{$prefix} B"]);
    $import(['Book Id' => (string) $id, 'Title' => $title, 'Series' => $cell($id)]);
    $t->check($book($id)['numero_serie'] === $number, "the number \"{$number}\" survives export and import", json_encode($book($id)['numero_serie']));
    $t->check($memberships($id) === ['A' => [$number, 1], 'B' => [null, 0]], 'and so does the other series of the book', json_encode($memberships($id)));
}
[$id, $title] = $mkBook('Edited', ['collana' => "{$prefix} A", 'numero_serie' => '14']);
$series->syncBookMemberships($id, "{$prefix} A", '14', ["{$prefix} B"]);
$import(['Book Id' => (string) $id, 'Title' => $title, 'Series' => "{$prefix} A"]);
$t->check($book($id)['numero_serie'] === null, 'a number taken out of the file is taken out of the book', json_encode($book($id)['numero_serie']));
$import(['Book Id' => (string) $id, 'Title' => $title, 'Series' => "{$prefix} C ; 2"]);
$t->check($memberships($id) === ['B' => [null, 0], 'C' => ['2', 1]], 'another series replaces the main one only', json_encode($memberships($id)));
$import(['Book Id' => (string) $id, 'Title' => $title, 'Series' => "{$prefix} B ; 5"]);
$t->check($memberships($id) === ['B' => ['5', 1]], 'the other series can become the main one', json_encode($memberships($id)));
$series->syncBookMemberships($id, "{$prefix} A", '1', ["{$prefix} B"]);
$import(['Book Id' => (string) $id, 'Title' => $title, 'Series' => '']);
$t->check($book($id)['collana'] === null && $memberships($id) === ['B' => [null, 0]], 'an empty cell clears the main one', json_encode($memberships($id)));

$t->section('series, the other importers');
[$id, $title] = $mkBook('CSV', ['collana' => "{$prefix} A", 'numero_serie' => '3']);
$series->syncBookMemberships($id, "{$prefix} A", '3', ["{$prefix} B"]);
$csv = new \App\Controllers\CsvImportController();
$stats = [];
$csv->importParsedRow($db, $csv->normalizeImportRow(['id' => (string) $id, 'titolo' => $title, 'collana' => "{$prefix} A", 'numero_serie' => '3']), [], $stats);
$t->check($memberships($id) === ['A' => ['3', 1], 'B' => [null, 0]], 'CSV import: the other series stays', json_encode($memberships($id)));
$series->syncBookMemberships($id, "{$prefix} A", '3', []);
$t->check($memberships($id) === ['A' => ['3', 1]], 'the book form still removes the ones taken out of it', json_encode($memberships($id)));

$t->finish();
