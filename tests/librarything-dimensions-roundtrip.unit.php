<?php
declare(strict_types=1);

/**
 * LibraryThing export and import: the dimensions of a book. The exports write them in
 * the Dimensions column and leave Height, Thickness and Length empty; the import read
 * only those three, so the same file erased the dimensions.
 *
 * Run: php tests/librarything-dimensions-roundtrip.unit.php
 */

$t = require __DIR__ . '/helpers/flows-review-d3.php';
$db = $t->db;
$prefix = 'ZZ_LTDIM_' . $t->run;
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

$list = (new ReflectionClass(\App\Controllers\LibriController::class))->newInstanceWithoutConstructor();
foreach (['books list export' => $list, 'LibraryThing export' => $importer] as $label => $exporter) {
    [$id] = $mkBook($label, ['dimensioni' => '21 x 14 cm']);
    $args = $exporter === $list ? [$book($id), ''] : [$book($id)];
    $import(array_combine(
        (new ReflectionMethod($exporter, 'getLibraryThingHeaders'))->invoke($exporter),
        (new ReflectionMethod($exporter, 'formatLibraryThingRow'))->invoke($exporter, ...$args)
    ));
    $t->check($book($id)['dimensioni'] === '21 x 14 cm', "{$label}: unchanged after export and import", (string) $book($id)['dimensioni']);
}
$dimensions = static fn (array $row): ?string => $parseRow->invoke($importer, ['Title' => 'T'] + $row)['dimensioni'] ?? null;
$t->check($dimensions(['Height' => '8.267716527 inches', 'Thickness' => '', 'Length' => '', 'Dimensions' => '8.27 x 5.5 inches']) === 'H: 8.27 inches', 'a file with the single measures reads as before', (string) $dimensions(['Height' => '8.267716527 inches', 'Dimensions' => '8.27 x 5.5 inches']));
$t->check(mb_strlen((string) $dimensions(['Dimensions' => str_repeat('9', 80)])) === 50, 'a value too long for the column is cut, not refused');

$t->finish();
