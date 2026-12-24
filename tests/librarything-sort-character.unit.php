<?php
declare(strict_types=1);

/**
 * LibraryThing exports: Sort Character is the number of the character a title is
 * sorted from, 5 for "The Hobbit". One export wrote the first letter of the title there,
 * the other the subtitle. The subtitle has a column of its own.
 *
 * Run: php tests/librarything-sort-character.unit.php
 */

$t = require __DIR__ . '/helpers/flows-review-d3.php';
$db = $t->db;
$prefix = 'ZZ_LTSC_' . $t->run;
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
$list = (new ReflectionClass(\App\Controllers\LibriController::class))->newInstanceWithoutConstructor();
$exporters = ['books list export' => $list, 'LibraryThing export' => $importer];
$export = static fn (object $exporter, array $stored): array => array_combine(
    (new ReflectionMethod($exporter, 'getLibraryThingHeaders'))->invoke($exporter),
    (new ReflectionMethod($exporter, 'formatLibraryThingRow'))->invoke($exporter, ...($exporter === $list ? [$stored, ''] : [$stored]))
);
$cases = [
    ['Marx nei margini', 'Italiano', '1'], ['La canzone di Achille', 'Italiano', '4'], ['Il musulmano errante', 'italiano', '4'],
    ['I piccoli maestri', 'Italiano', '3'], ["L'orologio", 'Italiano', '3'], ['L’orologio', null, '3'], ['Gli', 'Italiano', '1'],
    ['Lana caprina', 'Italiano', '1'], ['The Hobbit', 'English', '5'], ['Die Hard', 'English', '1'], ['Die Verwandlung', 'Deutsch', '5'],
    ['Les Misérables', 'Français', '5'], ['Den lille havfrue', 'Dansk', '5'], ['The Hobbit', 'English, Italiano', '5'],
    ['Il Hobbit', 'Klingon', '1'],
];
foreach ($exporters as $label => $exporter) {
    $t->section($label);
    foreach ($cases as [$title, $language, $expected]) {
        $got = (string) $export($exporter, ['titolo' => $title, 'lingua' => $language, 'sottotitolo' => 'A subtitle'])['Sort Character'];
        $t->check($got === $expected, "\"{$title}\" sorts from character {$expected}", $got);
    }
    [$id] = $mkBook("Back {$label}", ['sottotitolo' => 'A subtitle']);
    $row = $export($exporter, $book($id));
    $import($row);
    $t->check($book($id)['sottotitolo'] === 'A subtitle', 'the subtitle is unchanged after export and import', (string) $book($id)['sottotitolo']);
    $result = $import(['Book Id' => '', 'Title' => "{$prefix} Elsewhere {$label}"] + $row);
    $t->check($result['action'] === 'created' && $book((int) $result['id'])['sottotitolo'] === 'A subtitle', 'another catalogue gets the subtitle too', (string) $book((int) $result['id'])['sottotitolo']);
    $mapped = (new ReflectionMethod($csv, 'mapColumnHeaders'))->invoke($csv, array_keys($row));
    $got = $csv->normalizeImportRow(array_combine($mapped, array_map('strval', array_values($row))))['sottotitolo'];
    $t->check($got === 'A subtitle', 'and so does the generic CSV import', (string) $got);
}

$t->section('a file of LibraryThing');
$result = $import(['Title' => "{$prefix} Foreign", 'Sort Character' => '4']);
$t->check($book((int) $result['id'])['sottotitolo'] === null, 'its Sort Character is no subtitle', (string) $book((int) $result['id'])['sottotitolo']);

$t->finish();
