<?php
declare(strict_types=1);

/**
 * LibraryThing export and import keep the series of a book and its number.
 *
 * The exports wrote the series in "Collections", which in a LibraryThing file is
 * where "Your library" and "Wishlist" live, so the import rightly does not read it:
 * exporting and importing the same file erased the series of every book. The exports
 * now also carry the "Series" column the import reads.
 *
 * Run: php tests/librarything-series-roundtrip.unit.php
 */

$t = require __DIR__ . '/helpers/flows-review-d3.php';
$db = $t->db;
$prefix = 'ZZ_LTSER_' . $t->run;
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
/** The book as each of the two exports writes it, by column name. */
$exportRow = static function (string $which, array $stored) use ($importer): array {
    $exporter = $which === 'list' ? (new ReflectionClass(\App\Controllers\LibriController::class))->newInstanceWithoutConstructor() : $importer;
    $args = $which === 'list' ? [$stored, (string) ($stored['anno_pubblicazione'] ?? '')] : [$stored];
    return array_combine(
        (new ReflectionMethod($exporter, 'getLibraryThingHeaders'))->invoke($exporter),
        (new ReflectionMethod($exporter, 'formatLibraryThingRow'))->invoke($exporter, ...$args)
    );
};

$cases = [
    'name and number' => ['Saga', '14'],
    'name alone' => ['Saga', null],
    'a name with a semicolon' => ['Strumenti ; Saggi', '3'],
    'a number that is not a plain integer' => ['Saga', '3A'],
    'a volume label' => ['Saga', 'vol. 2'],
    'a roman number' => ['Saga', 'XIV'],
    'a name that ends like a number' => ['Annuario (2019)', null],
];
foreach (['list' => 'books list export', 'dedicated' => 'LibraryThing export'] as $which => $label) {
    $t->section($label);
    foreach ($cases as $case => [$name, $number]) {
        $cols = ['collana' => "{$prefix} {$name}"] + ($number === null ? [] : ['numero_serie' => $number]);
        [$id] = $mkBook("{$which} {$case}", $cols);
        $row = $exportRow($which, $book($id));
        $result = $import($row);
        $now = $book($id);
        $t->check((int) $result['id'] === $id && $now['collana'] === $cols['collana'] && $now['numero_serie'] === $number, "{$case}: unchanged after export and import", json_encode([$now['collana'], $now['numero_serie']]));
    }
    [$id] = $mkBook("{$which} no series");
    $import($exportRow($which, $book($id)));
    $t->check($book($id)['collana'] === null, 'a book without a series still has none', (string) $book($id)['collana']);
}

$t->section('files of LibraryThing');
[$id, $title] = $mkBook('Column absent', ['collana' => "{$prefix} Kept", 'numero_serie' => '7']);
$import(['Book Id' => (string) $id, 'Title' => $title, 'Collections' => 'Your library, Wishlist']);
$t->check($book($id)['collana'] === "{$prefix} Kept" && $book($id)['numero_serie'] === '7', 'a file without a Series column leaves the series alone', json_encode([$book($id)['collana'], $book($id)['numero_serie']]));
$import(['Book Id' => (string) $id, 'Title' => $title, 'Series' => '']);
$t->check($book($id)['collana'] === null, 'an empty Series cell still clears it', (string) $book($id)['collana']);
$result = $import(['Title' => "{$prefix} Imported", 'Collections' => 'Your library', 'Series' => "{$prefix} LT (3)"]);
$t->check($book((int) $result['id'])['collana'] === "{$prefix} LT" && $book((int) $result['id'])['numero_serie'] === '3', '"Name (3)" reads as before, and Collections is no series', json_encode([$book((int) $result['id'])['collana'], $book((int) $result['id'])['numero_serie']]));
$result = $import(['Title' => "{$prefix} Two series", 'Series' => "{$prefix} One (3); Two (4)"]);
$t->check($book((int) $result['id'])['collana'] === "{$prefix} One (3); Two", 'two series in one cell read as before', (string) $book((int) $result['id'])['collana']);

$t->section('the same export through the generic CSV import');
$csv = new \App\Controllers\CsvImportController();
$mapHeaders = new ReflectionMethod($csv, 'mapColumnHeaders');
$mapRow = new ReflectionMethod($csv, 'mapRow');
/** The row as processChunk() of the CSV import reads it. */
$csvRow = static function (array $row) use ($csv, $mapHeaders, $mapRow): array {
    $headers = array_keys($row);
    $parsed = $csv->normalizeImportRow($mapRow->invoke($csv, $headers, $mapHeaders->invoke($csv, $headers), array_map('strval', array_values($row))));
    return [$parsed['collana'], $parsed['numero_serie']];
};
foreach (['list' => 'books list export', 'dedicated' => 'LibraryThing export'] as $which => $label) {
    foreach ($cases as $case => [$name, $number]) {
        $got = $csvRow($exportRow($which, ['titolo' => 'x', 'collana' => $name, 'numero_serie' => $number]));
        $t->check($got === [$name, $number], "{$label}, {$case}: the name and the number", json_encode($got));
    }
}
$t->check($csvRow(['titolo' => 'x', 'Series' => 'Saga ; 14']) === ['Saga ; 14', null], 'in any other file the cell is the name, as before', json_encode($csvRow(['titolo' => 'x', 'Series' => 'Saga ; 14'])));

$mixed = ['collana' => 'Serie A', 'Series' => 'Serie B ; 14', 'Collections' => 'Fondo'];
$t->check($csvRow(['titolo' => 'x'] + $mixed) === ['Serie A', null], 'a generic file that also has Collections is not ours: the cell is not split', json_encode($csvRow(['titolo' => 'x'] + $mixed)));
$t->check($csvRow(['titolo' => 'x', 'Series' => 'Saga ; 14', 'Collections' => 'Fondo']) === ['Saga ; 14', null], 'nor when Series is the one that counts', json_encode($csvRow(['titolo' => 'x', 'Series' => 'Saga ; 14', 'Collections' => 'Fondo'])));
$ours = ['Book Id' => '', 'Title' => 'x', 'ISBNs' => '', 'Primary Author' => ''];
$t->check($csvRow($ours + $mixed) === ['Serie A', null], 'the number of a Series that does not count is not taken', json_encode($csvRow($ours + $mixed)));
$t->check($csvRow($ours + ['Series' => 'Saga ; 14', 'numero_serie' => '15', 'Collections' => 'Saga']) === ['Saga', '15'], 'a column of its own for the number comes first', json_encode($csvRow($ours + ['Series' => 'Saga ; 14', 'numero_serie' => '15', 'Collections' => 'Saga'])));

$t->section('a series that cannot be written');
[$id, $title] = $mkBook('Failure', ['collana' => "{$prefix} Main", 'numero_serie' => '1']);
$tooLong = str_repeat('9', 60);
$error = null;
try {
    (new ReflectionMethod($importer, 'syncSeriesAfterImport'))->invoke($importer, $db, $id, ['collana' => "{$prefix} Main", 'numero_serie' => $tooLong]);
} catch (\Throwable $e) {
    $error = $e->getMessage();
}
$t->check($error !== null, 'the error reaches the import, that undoes and reports the row');

$t->finish();
