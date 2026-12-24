<?php
declare(strict_types=1);

/**
 * LibraryThing import on a book already in the catalogue: a date the file has but
 * cannot be read as one day ("2019", "03/04/2021") does not erase the complete date
 * the book has. An empty cell still does.
 *
 * Run: php tests/librarything-import-dates-kept.unit.php
 */

$t = require __DIR__ . '/helpers/flows-review-d3.php';
$db = $t->db;
$prefix = 'ZZ_LTDK_' . $t->run;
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

$dates = [
    'Acquired' => 'data_acquisizione', 'Date Started' => 'date_started', 'Date Read' => 'date_read',
    'Entry Date' => 'entry_date', 'Lending Start' => 'lending_start', 'Lending End' => 'lending_end',
];
$existing = array_column($db->query('SHOW COLUMNS FROM libri')->fetch_all(MYSQLI_ASSOC), 'Field');
$dates = array_intersect($dates, $existing);
[$id, $title] = $mkBook('Dates', array_fill_keys(array_values($dates), '2020-05-06'));
$run = static function (string $cell) use ($import, $book, $dates, $id, $title): array {
    $import(['Book Id' => (string) $id, 'Title' => $title] + array_fill_keys(array_keys($dates), $cell));
    return array_values(array_unique(array_intersect_key($book($id), array_flip($dates))));
};
foreach (['2019', '2019-05', '03/04/2021', '2019-02-30', 'last summer'] as $cell) {
    $got = $run($cell);
    $t->check($got === ['2020-05-06'], "\"{$cell}\" leaves the stored dates", json_encode($got));
}
$t->check($run('2021-07-08') === ['2021-07-08'], 'a complete date replaces them');
$t->check($run('') === [null], 'an empty cell clears them');
$result = $import(['Title' => "{$prefix} New", 'Acquired' => '2019']);
$t->check($book((int) $result['id'])['data_acquisizione'] === null, 'a new book gets no date from "2019"', (string) $book((int) $result['id'])['data_acquisizione']);

$t->finish();
