<?php
declare(strict_types=1);

/**
 * CSV and LibraryThing import: two genres with the same name under different parents.
 *
 * The file has only the name. The import took one of the two whatever the book had, so
 * exporting and importing the same file moved books to the other branch. A book whose
 * genre already has that name keeps it; otherwise the choice is always the same: the
 * top-level genre, then the one under the oldest parent.
 *
 * Run: php tests/import-genre-same-name.unit.php
 */

$t = require __DIR__ . '/helpers/flows-review-d3.php';
$db = $t->db;
$prefix = 'ZZ_GENRE_' . $t->run;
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

$csv = new \App\Controllers\CsvImportController();
$importCsv = static function (array $row) use ($db, $csv): array {
    $stats = [];
    return $csv->importParsedRow($db, $csv->normalizeImportRow($row), [], $stats);
};
$mkGenre = static function (string $name, ?int $parent) use ($db): int {
    $stmt = $db->prepare('INSERT INTO generi (nome, parent_id, created_at) VALUES (?, ?, NOW())');
    $stmt->bind_param('si', $name, $parent);
    $stmt->execute();
    $stmt->close();
    return (int) $db->insert_id;
};
$prose = $mkGenre("{$prefix} Prose", null);
$verse = $mkGenre("{$prefix} Verse", null);
$name = "{$prefix} Short";
// Created in the reverse order of their parents: neither id nor insertion order decides.
$underVerse = $mkGenre($name, $verse);
$underProse = $mkGenre($name, $prose);

$t->section('a book that already has one of the two');
foreach (['Prose' => $underProse, 'Verse' => $underVerse] as $label => $genre) {
    [$id, $title] = $mkBook("CSV {$label}", ['genere_id' => $genre]);
    $importCsv(['id' => (string) $id, 'titolo' => $title, 'genere' => $name]);
    $t->check((int) $book($id)['genere_id'] === $genre, "CSV: the book under {$label} stays there", (string) $book($id)['genere_id']);
    [$id, $title] = $mkBook("LT {$label}", ['genere_id' => $genre]);
    $import(['Book Id' => (string) $id, 'Title' => $title, 'Subjects' => $name]);
    $t->check((int) $book($id)['genere_id'] === $genre, "LibraryThing: the book under {$label} stays there", (string) $book($id)['genere_id']);
}

$t->section('a new book');
$a = $importCsv(['titolo' => "{$prefix} CSV new", 'genere' => $name]);
$b = $import(['Title' => "{$prefix} LT new", 'Subjects' => $name]);
$t->check((int) $book((int) $a['id'])['genere_id'] === $underProse && (int) $book((int) $b['id'])['genere_id'] === $underProse, 'both importers choose the genre under the oldest parent', json_encode([$book((int) $a['id'])['genere_id'], $book((int) $b['id'])['genere_id']]));
$top = $mkGenre($name, null);
$a = $importCsv(['titolo' => "{$prefix} CSV top", 'genere' => $name]);
$b = $import(['Title' => "{$prefix} LT top", 'Subjects' => $name]);
$t->check((int) $book((int) $a['id'])['genere_id'] === $top && (int) $book((int) $b['id'])['genere_id'] === $top, 'a top-level genre comes first', json_encode([$book((int) $a['id'])['genere_id'], $book((int) $b['id'])['genere_id']]));

$t->section('a genre that changes in the file');
[$id, $title] = $mkBook('CSV other', ['genere_id' => $prose]);
$importCsv(['id' => (string) $id, 'titolo' => $title, 'genere' => $name]);
$t->check((int) $book($id)['genere_id'] === $top, 'the book moves to the genre of the file', (string) $book($id)['genere_id']);

$t->finish();
