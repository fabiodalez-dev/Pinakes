<?php
declare(strict_types=1);

/**
 * LibraryThing import on a book already in the catalogue: a column the file does not
 * have says nothing about the book. The file may be cut down to a few columns (the
 * importer asks only for Book Id, Title, ISBNs and Primary Author), and everything
 * else was erased. An empty cell of a column that is there still clears the value.
 *
 * Run: php tests/librarything-import-absent-columns.unit.php
 */

$t = require __DIR__ . '/helpers/flows-review-d3.php';
$db = $t->db;
$prefix = 'ZZ_LTABS_' . $t->run;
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

$db->query("INSERT INTO editori (nome) VALUES ('{$prefix} Publisher')");
$publisher = (int) $db->insert_id;
$db->query("INSERT INTO generi (nome, created_at) VALUES ('{$prefix} Genre', NOW())");
$genre = (int) $db->insert_id;
// Column of the file => what the catalogue stores for it.
$stored = [
    'Publication' => ['editore_id' => $publisher],
    'Date' => ['anno_pubblicazione' => '1984'],
    'Languages' => ['lingua' => 'Dansk'],
    'Page Count' => ['numero_pagine' => '320'],
    'Subjects' => ['genere_id' => $genre],
    'Summary' => ['descrizione' => '<p>A summary</p>', 'descrizione_plain' => 'A summary'],
    'Media' => ['formato' => 'ebook'],
    'List Price' => ['prezzo' => '12.50'],
    'Series' => ['collana' => "{$prefix} Series", 'numero_serie' => '4'],
    'Secondary Author' => ['traduttore' => 'A Translator'],
    'Tags' => ['parole_chiave' => 'one, two'],
    'Dewey Decimal' => ['classificazione_dewey' => '823'],
    'Dewey Wording' => ['dewey_wording' => 'English fiction'],
    'Weight' => ['peso' => '0.500'],
    'Height' => ['dimensioni' => '21 x 14 cm'],
    'Acquired' => ['data_acquisizione' => '2020-01-02'],
    'Barcode' => ['ean' => '29' . str_pad((string) (hexdec(substr($t->run, 0, 8)) % 100000000000), 11, '0', STR_PAD_LEFT)],
    'Review' => ['review' => 'Good'],
    'Rating' => ['rating' => '4'],
    'Comment' => ['comment' => 'A comment'],
    'Private Comment' => ['private_comment' => 'Mine'],
    'Physical Description' => ['physical_description' => '320 p.'],
    'LCCN' => ['lccn' => '12345'],
    'LC Classification' => ['lc_classification' => 'PR6029'],
    'Other Call Number' => ['other_call_number' => 'X1'],
    'Date Started' => ['date_started' => '2021-01-01'],
    'Date Read' => ['date_read' => '2021-02-01'],
    'BCID' => ['bcid' => 'B1'],
    'OCLC' => ['oclc' => 'O1'],
    'Work id' => ['work_id' => 'W1'],
    'ISSN' => ['issn' => '1234-5679'],
    'Original Languages' => ['original_languages' => 'English'],
    'Source' => ['source' => 'Shop'],
    'From Where' => ['from_where' => 'Rome'],
    'Lending Patron' => ['lending_patron' => 'Somebody'],
    'Lending Status' => ['lending_status' => 'Out'],
    'Lending Start' => ['lending_start' => '2022-01-01'],
    'Lending End' => ['lending_end' => '2022-02-01'],
    'Value' => ['value' => '30.00'],
    'Condition' => ['condition_lt' => 'Fine'],
    'Entry Date' => ['entry_date' => '2020-02-03'],
];
$existing = array_column($db->query('SHOW COLUMNS FROM libri')->fetch_all(MYSQLI_ASSOC), 'Field');
$stored = array_map(static fn (array $cols): array => array_intersect_key($cols, array_flip($existing)), $stored);
$all = array_merge(...array_values($stored));
$without = static fn (array $row): array => array_diff_key($row, ['updated_at' => 1, 'titolo' => 1, 'search_index' => 1]);

$t->section('only the four columns the importer asks for');
[$id, $title] = $mkBook('Full', $all);
$db->query("INSERT INTO libri_editori (libro_id, editore_id, ordine) VALUES ({$id}, {$publisher}, 0)");
$before = $book($id);
$result = $import(['Book Id' => (string) $id, 'Title' => $title, 'ISBNs' => '', 'Primary Author' => '']);
$after = $book($id);
$t->check($result['action'] === 'updated', 'the row updates the book', json_encode($result));
$lost = array_keys(array_diff_assoc(array_map('strval', $without($before)), array_map('strval', $without($after))));
$t->check($lost === [], 'nothing of the book changes', implode(', ', $lost));
$link = $db->query("SELECT COUNT(*) FROM libri_editori WHERE libro_id = {$id} AND editore_id = {$publisher}")->fetch_row();
$t->check((int) $link[0] === 1, 'the publisher is still linked');

[$id, $title] = $mkBook('Bare');
$db->query("UPDATE libri SET lingua = NULL, formato = NULL WHERE id = {$id} AND deleted_at IS NULL");
$import(['Book Id' => (string) $id, 'Title' => $title, 'ISBNs' => '', 'Primary Author' => '']);
$t->check($book($id)['lingua'] === null && $book($id)['formato'] === null, 'an unknown language and format are not invented', json_encode([$book($id)['lingua'], $book($id)['formato']]));

$t->section('one column at a time, empty');
[$id, $title] = $mkBook('Empty cells', ['ean' => '28' . substr((string) $all['ean'], 2)] + $all);
$wrong = [];
foreach ($stored as $column => $cols) {
    if ($cols === [] || in_array($column, ['Languages', 'Media'], true)) {
        continue; // these two fall back to a default value, checked below
    }
    $import(['Book Id' => (string) $id, 'Title' => $title, $column => '']);
    foreach (array_keys($cols) as $col) {
        if ($book($id)[$col] !== null) {
            $wrong[] = $col;
        }
    }
}
$t->check($wrong === [], 'an empty cell still clears its field', implode(', ', $wrong));
$import(['Book Id' => (string) $id, 'Title' => $title, 'Languages' => '', 'Media' => '']);
$t->check($book($id)['lingua'] === 'italiano' && $book($id)['formato'] === 'cartaceo', 'an empty language or format still gives the default', json_encode([$book($id)['lingua'], $book($id)['formato']]));

$t->section('a cell with a value');
$import(['Book Id' => (string) $id, 'Title' => $title, 'Page Count' => '99', 'Tags' => 'three']);
$t->check((int) $book($id)['numero_pagine'] === 99 && $book($id)['parole_chiave'] === 'three', 'is written');

$import(['Book Id' => (string) $id, 'Title' => $title, 'Dewey Wording' => 'French fiction']);
$t->check($book($id)['dewey_wording'] === 'French fiction', 'the Dewey wording is written', json_encode($book($id)['dewey_wording']));
$result = $import(['Title' => "{$prefix} New book", 'Dewey Wording' => 'Italian fiction']);
$t->check($result['action'] === 'created' && $book((int) $result['id'])['dewey_wording'] === 'Italian fiction', 'on a new book too', json_encode($result));

$t->section('the online lookup after the import');
[$id, $title] = $mkBook('Described', ['descrizione' => 'My own text']);
$row = ['Book Id' => (string) $id, 'Title' => $title];
$import($row);
(new ReflectionMethod($importer, 'enrichBookWithScrapedData'))->invoke($importer, $db, $id, $parseRow->invoke($importer, $row), ['description' => 'Text from the web']);
$t->check($book($id)['descrizione'] === 'My own text', 'does not replace the description that stayed', (string) $book($id)['descrizione']);

$t->finish();
