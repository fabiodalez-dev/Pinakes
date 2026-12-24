<?php
declare(strict_types=1);

/**
 * LibraryThing import on a book already in the catalogue: the subtitle and the
 * edition stay. The format has a column for neither, yet every import of a file
 * erased both.
 *
 * Run: php tests/librarything-reimport-keeps-subtitle.unit.php
 */

$t = require __DIR__ . '/helpers/flows-review-d3.php';
$db = $t->db;
$prefix = 'ZZ_LTSUB_' . $t->run;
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

[$id, $title] = $mkBook('Subtitle', ['sottotitolo' => 'A subtitle', 'edizione' => '2nd edition', 'numero_pagine' => '10']);
$result = $import(['Book Id' => (string) $id, 'Title' => $title, 'Page Count' => '320']);
$now = $book($id);
$t->check($result['action'] === 'updated' && (int) $now['numero_pagine'] === 320, 'the row updates the book', json_encode($result));
$t->check($now['sottotitolo'] === 'A subtitle', 'the subtitle is still there', (string) $now['sottotitolo']);
$t->check($now['edizione'] === '2nd edition', 'and so is the edition', (string) $now['edizione']);
$result = $import(['Title' => "{$prefix} New one", 'Page Count' => '5']);
$t->check($result['action'] === 'created' && $book((int) $result['id'])['sottotitolo'] === null, 'a new book has no subtitle', json_encode($result));

$t->finish();
