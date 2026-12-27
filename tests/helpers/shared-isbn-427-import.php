<?php
declare(strict_types=1);

/**
 * One row imported by a process of its own, for the tests that run two imports
 * at once: prints the id of its connection, then the result as JSON.
 *
 * Usage: php tests/helpers/shared-isbn-427-import.php CSV|LibraryThing|MARC <title> <isbn13>
 */

$t = require __DIR__ . '/flows-review-d3.php';
require_once $t->root . '/app/helpers.php';
$db = $t->db;
[, $format, $title, $isbn] = $argv;

echo $db->query('SELECT CONNECTION_ID()')->fetch_row()[0], PHP_EOL;
if ($format === 'MARC') {
    $counters = [];
    $result = (new \App\Support\Marc\MarcBookImporter($db, \App\Support\Marc\MarcBookImporter::MODE_OVERWRITE, false))
        ->import(['titolo' => $title, 'isbn13' => $isbn], $counters);
} elseif ($format === 'CSV') {
    $state = [];
    $result = (new \App\Controllers\CsvImportController())->importParsedRow($db, ['titolo' => $title, 'isbn13' => $isbn], [], $state);
} else {
    // What processChunk() does with a row, the related records aside.
    $importer = new \App\Controllers\LibraryThingImportController();
    $call = static fn (string $method, mixed ...$arguments): mixed => (new ReflectionMethod($importer, $method))->invoke($importer, ...$arguments);
    $row = $call('parseLibraryThingRow', ['Title' => $title, 'ISBNs' => $isbn]);
    [, $locks] = $call('beginRow', $db, $row, []);
    $result = $call('upsertBook', $db, $row, null, null);
    $db->commit();
    \App\Support\SetVolumeRow::unlock($db, $locks);
}
echo json_encode($result), PHP_EOL;
