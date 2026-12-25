<?php
declare(strict_types=1);

/**
 * Multi-volume sets sold with one ISBN (#427) through the imports and exports: a
 * row with the ISBN of a set updates its own volume or creates it, and is never
 * written over another one. Files without such books are read as before.
 *
 * Run: php tests/shared-isbn-427-imports.unit.php
 */

$x = require __DIR__ . '/helpers/shared-isbn-427.php';
$t = $x->t;
$db = $x->db;

$csv = new \App\Controllers\CsvImportController();
$state = [];
/** One row of a CSV file, imported like processChunk() does. */
$row = static function (array $data, array $families = []) use ($db, $csv, &$state): array {
    $headers = array_keys($data);
    $mapped = (new ReflectionMethod($csv, 'mapColumnHeaders'))->invoke($csv, $headers);
    $parsed = (new ReflectionMethod($csv, 'parseCsvRow'))->invoke($csv, (new ReflectionMethod($csv, 'mapRow'))->invoke($csv, $headers, $mapped, array_map('strval', array_values($data))));
    return $csv->importParsedRow($db, $parsed, $families, $state);
};
$lt = static function (array $data, ?\App\Controllers\LibraryThingImportController $importer = null) use ($db): array {
    $importer ??= new \App\Controllers\LibraryThingImportController();
    $parsed = (new ReflectionMethod($importer, 'parseLibraryThingRow'))->invoke($importer, array_map('strval', $data));
    $result = (new ReflectionMethod($importer, 'upsertBook'))->invoke($importer, $db, $parsed, null, null);
    (new ReflectionProperty($importer, 'writtenBookIds'))->setValue($importer, [$result['id'] => true] + (new ReflectionProperty($importer, 'writtenBookIds'))->getValue($importer));
    return $result;
};
$refused = static function (callable $import): bool {
    try {
        $import();
        return false;
    } catch (\RuntimeException) {
        return true;
    }
};
$none = ['isbn13' => null, 'isbn10' => null, 'ean' => null];

foreach (['CSV' => $row, 'LibraryThing' => null] as $name => $import) {
    $n = $name === 'CSV' ? 10 : 30;
    $import ??= static fn (array $d): array => $lt(array_filter([
        'Book Id' => $d['id'] ?? null, 'Title' => $d['titolo'], 'ISBNs' => $d['isbn13'] ?? null, 'Barcode' => $d['ean'] ?? null,
        'Series' => isset($d['collana']) ? $d['collana'] . (isset($d['numero_serie']) ? " ; {$d['numero_serie']}" : '') : null,
    ], static fn ($v): bool => $v !== null));

    $t->section("{$name}: a row with the ISBN of a set of the catalogue");
    $code = $x->isbn13($n);
    $one = $x->book("{$name} one", ['isbn13' => $code]);
    $two = $x->book("{$name} two", ['isbn_set' => $code]);
    $state = [];
    $r = $import(['titolo' => $x->title("{$name} two"), 'isbn13' => $code]);
    $t->check($r['action'] === 'updated' && $r['id'] === $two, 'the volume with that title is updated', json_encode($r));
    $t->check($x->codes($two) === ['isbn10' => null, 'isbn13' => null, 'ean' => null, 'isbn_set' => $code] || $x->codes($two) == $none + ['isbn_set' => $code], 'its identifiers are as they were', json_encode($x->codes($two)));
    $r = $import(['titolo' => $x->title("{$name} three"), 'isbn13' => $code]);
    $t->check($r['action'] === 'created' && $x->codes($r['id']) == $none + ['isbn_set' => $code], 'a volume the catalogue does not have is created with the ISBN of the set', json_encode($x->codes($r['id'])));
    $t->check($x->row($one)['titolo'] === $x->title("{$name} one") && $x->codes($one)['isbn13'] === $code, 'the first volume is untouched');
    $r = $import(['titolo' => $x->title("{$name} one"), 'isbn13' => $code]);
    $t->check($r['id'] === $one && $x->codes($one)['isbn13'] === $code && $x->codes($one)['isbn_set'] === null, 'the first volume is still found by it and keeps it', json_encode([$r, $x->codes($one)]));

    $t->section("{$name}: volumes with the same title");
    $code = $x->isbn13($n + 1);
    $series = $x->title("{$name} S");
    $a = $x->book("{$name} same", ['isbn13' => $code, 'numero_serie' => '1', 'collana' => $series]);
    $b = $x->book("{$name} same", ['isbn_set' => $code, 'numero_serie' => '2', 'collana' => $series, 'isbn10' => $x->isbn10($n + 5), 'isbn13' => $x->isbn13($n + 5)]);
    $r = $import(['titolo' => $x->title("{$name} same"), 'isbn13' => $code, 'collana' => $series, 'numero_serie' => '2']);
    $t->check($r['id'] === $b, 'the series number says which one', json_encode($r));
    $t->check($x->codes($b)['isbn13'] === $x->isbn13($n + 5) && $x->codes($b)['isbn10'] === $x->isbn10($n + 5), 'the ISBN the volume has of its own is kept', json_encode($x->codes($b)));
    $before = $x->count();
    $t->check($refused(static fn () => $import(['titolo' => $x->title("{$name} same"), 'isbn13' => $code])), 'a row that does not say which one is refused');
    $t->check($x->count() === $before && $x->row($a)['numero_serie'] === '1', 'and nothing is written');
    $r = $import(['titolo' => $x->title("{$name} same"), 'isbn13' => $code, 'collana' => $series, 'numero_serie' => '3']);
    $t->check($r['action'] === 'created', 'another number is another volume', json_encode($r));

    $t->section("{$name}: a book that is in no set");
    $id = $x->book("{$name} plain", ['isbn13' => $x->isbn13($n + 2)]);
    $r = $import(['titolo' => $x->title("{$name} plain renamed"), 'isbn13' => $x->isbn13($n + 2)]);
    $t->check($r['id'] === $id && $x->row($id)['titolo'] === $x->title("{$name} plain renamed"), 'its ISBN finds it whatever the title, as always', json_encode($r));
}

$t->section('two rows of one file with one ISBN');
$state = [];
$series = $x->title('File');
$first = $row(['titolo' => $x->title('File 1'), 'isbn13' => $x->isbn13(50), 'collana' => $series, 'numero_serie' => '1']);
$second = $row(['titolo' => $x->title('File 2'), 'isbn13' => $x->isbn13(50), 'collana' => $series, 'numero_serie' => '2']);
$third = $row(['titolo' => $x->title('File 3'), 'isbn13' => $x->isbn13(50), 'collana' => $series, 'numero_serie' => '3']);
$t->check($first['id'] !== $second['id'] && $third['id'] !== $second['id'] && $third['id'] !== $first['id'], 'CSV: with their numbers in the same series they are volumes', json_encode([$first, $second, $third]));
$t->check($x->codes($first['id'])['isbn13'] === $x->isbn13(50) && $x->codes($second['id'])['isbn_set'] === $x->isbn13(50), 'the first has the ISBN, the others share it');
$t->check($second['shared_isbn'] === true && $first['shared_isbn'] === false, 'the importer knows that the ISBN describes the set');
$state = [];
$first = $row(['titolo' => $x->title('Twice'), 'isbn13' => $x->isbn13(51)]);
$second = $row(['titolo' => $x->title('Twice again'), 'isbn13' => $x->isbn13(51)]);
$t->check($first['id'] === $second['id'], 'CSV: without them it is the same book twice, as always');
$state = [];
$again = $row(['titolo' => $x->title('Catalogue'), 'isbn13' => $x->isbn13(52), 'collana' => $series, 'numero_serie' => '7']);
$state = [];
$r = $row(['titolo' => $x->title('Catalogue'), 'isbn13' => $x->isbn13(52), 'collana' => $series, 'numero_serie' => '8']);
$t->check($r['id'] === $again['id'], 'CSV: a later file can still correct the number of a book', json_encode($r));
$importer = new \App\Controllers\LibraryThingImportController();
$first = $lt(['Title' => $x->title('LTFile 1'), 'ISBNs' => $x->isbn13(53), 'Series' => "{$series} ; 1"], $importer);
$second = $lt(['Title' => $x->title('LTFile 2'), 'ISBNs' => $x->isbn13(53), 'Series' => "{$series} ; 2"], $importer);
$t->check($first['id'] !== $second['id'] && $x->codes($second['id'])['isbn_set'] === $x->isbn13(53), 'LibraryThing: the same', json_encode([$first, $second]));

$t->section('the isbn_set column of a CSV');
$state = [];
$r = $row(['titolo' => $x->title('Column'), 'isbn_set' => $x->isbn10(60)]);
$t->check($x->codes($r['id'])['isbn_set'] === $x->isbn13(60), 'is stored as an ISBN-13', json_encode($x->codes($r['id'])));
$row(['id' => (string) $r['id'], 'titolo' => $x->title('Column')]);
$t->check($x->codes($r['id'])['isbn_set'] === $x->isbn13(60), 'a file without the column leaves it');
$row(['id' => (string) $r['id'], 'titolo' => $x->title('Column'), 'isbn_set' => ''], ['isbn' => false]);
$t->check($x->codes($r['id'])['isbn_set'] === $x->isbn13(60), 'so does the ISBN box when it is off');
$row(['id' => (string) $r['id'], 'titolo' => $x->title('Column'), 'isbn_set' => '']);
$t->check($x->codes($r['id'])['isbn_set'] === null, 'an empty cell clears it');
$bad = false;
try {
    $row(['titolo' => $x->title('Bad'), 'isbn_set' => 'abc']);
} catch (\InvalidArgumentException) {
    $bad = true;
}
$t->check($bad, 'a value that is no code is refused');

$t->section('export and import back');
$code = $x->isbn13(70);
$series = $x->title('Round');
$ids = [
    $x->book('Round', ['isbn13' => $code, 'collana' => $series, 'numero_serie' => '1']),
    $x->book('Round', ['isbn_set' => $code, 'collana' => $series, 'numero_serie' => '2']),
    $x->book('Round', ['isbn_set' => $code, 'collana' => $series, 'numero_serie' => '3']),
];
$loose = [$x->book('Loose a', ['isbn13' => $x->isbn13(71)]), $x->book('Loose b', ['isbn_set' => $x->isbn13(71)])];
$export = static function (array $ids, string $format) use ($db): array {
    $request = (new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest('GET', '/x')->withQueryParams(['ids' => implode(',', $ids), 'format' => $format, 'delimiter' => 'tab']);
    $body = (string) (new \App\Controllers\LibriController())->exportCsv($request, new \Slim\Psr7\Response(), $db)->getBody();
    $reader = \League\Csv\Reader::fromString($body);
    $reader->setDelimiter("\t");
    $reader->setHeaderOffset(0);
    return array_values(iterator_to_array($reader->getRecords()));
};
$standard = $export($ids, 'standard');
$t->check(array_column($standard, 'isbn_set') === [$code, $code, ''], 'the CSV has the column', json_encode(array_column($standard, 'isbn_set')));
$t->check(!array_key_exists('isbn_set', $export([$loose[0]], 'standard')[0]), 'and not when no exported book has it');
$thing = $export($ids, 'librarything');
$t->check(array_column($thing, 'ISBN') === [$code, $code, $code], 'the LibraryThing file has the ISBN on every numbered volume', json_encode(array_column($thing, 'ISBN')));
$t->check(array_column($export($loose, 'librarything'), 'ISBN') === ['', $x->isbn13(71)], 'and not where the file could not be read back', json_encode(array_column($export($loose, 'librarything'), 'ISBN')));
$snapshot = array_map($x->codes(...), $ids);
$state = [];
$back = array_map(static fn (array $r): int => $row($r)['id'], $standard);
$t->check($back === array_reverse($ids) && array_map($x->codes(...), $ids) === $snapshot, 'read back into the same catalogue nothing changes', json_encode([$back, $ids]));
$back = array_map(static fn (array $r): int => $lt($r)['id'], $thing);
$t->check($back === array_reverse($ids) && array_map($x->codes(...), $ids) === $snapshot, 'the LibraryThing file too', json_encode([$back, $ids, array_map($x->codes(...), $ids)]));
$gone = static fn (): bool => (bool) $db->query('UPDATE libri SET deleted_at = NOW(), isbn13 = NULL, isbn10 = NULL, ean = NULL WHERE id IN (' . implode(',', $ids) . ')');
$gone();
$state = [];
$new = array_map(static fn (array $r): int => $row($r)['id'], $standard);
$t->check(count(array_unique($new)) === 3 && array_map($x->codes(...), array_reverse($new)) == $snapshot, 'into an empty one the CSV gives the same three volumes', json_encode(array_map($x->codes(...), $new)));
$ids = $new;
$gone();
$importer = new \App\Controllers\LibraryThingImportController();
$new = array_map(static fn (array $r): int => $lt($r, $importer)['id'], $thing);
$t->check(count(array_unique($new)) === 3, 'and the LibraryThing file three volumes', json_encode(array_map($x->codes(...), $new)));

$t->section('MARC records');
$code = $x->isbn13(80);
$one = $x->book('Marc one', ['isbn13' => $code]);
$two = $x->book('Marc two', ['isbn_set' => $code]);
$marc = new \App\Support\Marc\MarcBookImporter($db, \App\Support\Marc\MarcBookImporter::MODE_FILL, false);
$counters = [];
$r = $marc->import(['titolo' => $x->title('Marc two'), 'isbn13' => $code], $counters);
$t->check($r['id'] === $two && $x->codes($two)['isbn13'] === null, 'a record with the ISBN of the set goes to the volume with its title', json_encode([$r, $x->codes($two)]));
$r = $marc->import(['titolo' => $x->title('Marc three'), 'isbn13' => $code], $counters);
$t->check($r['action'] === 'imported' || $r['action'] === 'created' ? $x->codes((int) $r['id']) == $none + ['isbn_set' => $code] : false, 'or becomes a volume of it', json_encode($r));

$t->finish();
