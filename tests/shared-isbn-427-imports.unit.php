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
$gone = static fn (array $ids): bool => (bool) $db->query('UPDATE libri SET deleted_at = NOW(), isbn13 = NULL, isbn10 = NULL, ean = NULL WHERE id IN (' . implode(',', $ids) . ')');
$gone($ids);
$state = [];
$new = array_map(static fn (array $r): int => $row($r)['id'], $standard);
$t->check(count(array_unique($new)) === 3 && array_map($x->codes(...), array_reverse($new)) == $snapshot, 'into an empty one the CSV gives the same three volumes', json_encode(array_map($x->codes(...), $new)));
$gone($new);
$importer = new \App\Controllers\LibraryThingImportController();
$results = array_map(static fn (array $r): array => $lt($r, $importer), $thing);
$new = array_column($results, 'id');
$t->check(count(array_unique($new)) === 3 && array_unique(array_column($results, 'action')) === ['created'], 'and the LibraryThing file three new volumes', json_encode(array_map($x->codes(...), $new)));

$words = [
    $x->book('Words', ['isbn13' => $x->isbn13(72), 'collana' => $series, 'numero_serie' => 'speciale']),
    $x->book('Words', ['isbn_set' => $x->isbn13(72), 'collana' => $series, 'numero_serie' => 'appendice']),
];
$t->check(array_column($export($words, 'librarything'), 'ISBN') === ['', $x->isbn13(72)], 'nor when a number would not be read back', json_encode(array_column($export($words, 'librarything'), 'ISBN')));

$t->section('a book already in the catalogue joins the set');
$author = $x->title('Author');
$db->query("INSERT INTO autori (nome) VALUES ('" . $db->real_escape_string($author) . "')");
$authorId = (int) $db->insert_id;
$written = static function (string $label, array $columns) use ($x, $db, $authorId): int {
    $id = $x->book($label, $columns);
    $db->query("INSERT INTO libri_autori (libro_id, autore_id, ruolo) VALUES ({$id}, {$authorId}, 'principale')");
    return $id;
};
$state = [];
$code = $x->isbn13(73);
$one = $x->book('Join one', ['isbn13' => $code]);
$two = $x->book('Join two');
$r = $row(['id' => (string) $two, 'titolo' => $x->title('Join two'), 'isbn13' => '', 'ean' => '', 'isbn_set' => $code]);
$t->check($r['id'] === $two && $x->codes($two)['isbn_set'] === $code, 'CSV: by its id and title', json_encode([$r, $x->codes($two)]));
$three = $written('Join three', []);
$r = $row(['titolo' => $x->title('Join three'), 'autori' => $author, 'isbn_set' => $code]);
$t->check($r['id'] === $three && $x->codes($three)['isbn_set'] === $code, 'CSV: without an id, by title and first author', json_encode([$r, $x->codes($three)]));
$four = $written('Join four', []);
$r = $lt(['Title' => $x->title('Join four'), 'Primary Author' => $author, 'ISBNs' => $code]);
$t->check($r['id'] === $four && $x->codes($four)['isbn_set'] === $code, 'LibraryThing: the same', json_encode([$r, $x->codes($four)]));
$same = [$written('Join same', ['numero_serie' => '1']), $written('Join same', ['numero_serie' => '2'])];
$r = $row(['titolo' => $x->title('Join same'), 'autori' => $author, 'numero_serie' => '2', 'isbn_set' => $code]);
$t->check($r['id'] === $same[1] && $x->codes($same[0])['isbn_set'] === null, 'the number picks the volume among those with one title', json_encode($r));
$r = $row(['titolo' => $x->title('Join same'), 'autori' => $author, 'numero_serie' => '3', 'isbn_set' => $code]);
$t->check($r['action'] === 'created', 'and a new number is a new volume', json_encode($r));
$edition = $written('Join edition', ['isbn13' => $x->isbn13(74)]);
$r = $row(['titolo' => $x->title('Join edition'), 'autori' => $author, 'isbn_set' => $code]);
$t->check($r['action'] === 'created' && $x->codes($edition)['isbn_set'] === null, 'a book with an ISBN of its own is another edition', json_encode($r));
$twins = [$written('Join twin', []), $written('Join twin', [])];
$t->check($refused(static fn () => $row(['titolo' => $x->title('Join twin'), 'autori' => $author, 'isbn_set' => $code])), 'two that could be it: refused');
$five = $written('Join five', []);
$counters = [];
$r = (new \App\Support\Marc\MarcBookImporter($db, \App\Support\Marc\MarcBookImporter::MODE_FILL, false))->import(['titolo' => $x->title('Join five'), 'autori' => [$author], 'isbn13' => $code], $counters);
$t->check($r['id'] === $five && $x->codes($five)['isbn_set'] === $code, 'MARC: by title and first author', json_encode([$r, $x->codes($five)]));

$t->section('which volume of the set');
$state = [];
$code = $x->isbn13(75);
$plain = $x->book('Which', ['isbn13' => $code]);
$numbered = $x->book('Which', ['isbn_set' => $code, 'numero_serie' => '2']);
$t->check($refused(static fn () => $row(['titolo' => $x->title('Which'), 'isbn13' => $code])), 'CSV: a row without a number is not the volume without one');
$t->check($refused(static fn () => $lt(['Title' => $x->title('Which'), 'ISBNs' => $code])), 'LibraryThing: the same');
$r = $lt(['Book Id' => (string) $plain, 'Title' => $x->title('Which'), 'ISBNs' => $code, 'Series' => $x->title('W') . ' ; 2']);
$t->check($r['id'] === $numbered, 'LibraryThing: the number comes before a Book Id that may be of another program', json_encode($r));
$code = $x->isbn13(95);
$x->book('Foreign one', ['isbn13' => $code]);
$own = $x->book('Foreign two', ['isbn_set' => $code, 'isbn13' => $x->isbn13(96), 'numero_serie' => '2']);
$foreign = ['Book Id' => (string) $own, 'Title' => $x->title('Foreign two'), 'Series' => $x->title('F') . ' ; 2'];
$r = $lt($foreign + ['ISBNs' => $code]);
$t->check($r['id'] === $own && $x->codes($own)['isbn13'] === $x->isbn13(96), 'LibraryThing: a Book Id and the number, with no other ISBN, are the volume', json_encode($r));
$r = $lt($foreign + ['ISBNs' => $code . ', ' . $x->isbn10(97)]);
$t->check($r['action'] === 'created' && $x->codes($own)['isbn13'] === $x->isbn13(96) && $x->codes($own)['isbn10'] === null, 'but not when the row has another ISBN: the one of the volume is not replaced', json_encode([$r, $x->codes($own)]));
$homonym = $x->book('Foreign three');
$r = $lt(['Book Id' => (string) $homonym, 'Title' => $x->title('Foreign three'), 'ISBNs' => $code, 'Series' => $x->title('F') . ' ; 3']);
$t->check($r['action'] === 'created' && $x->codes($homonym)['isbn_set'] === null, 'LibraryThing: a book outside the set is not taken in by a Book Id without its number', json_encode($r));
$joins = $x->book('Foreign four', ['numero_serie' => '4']);
$r = $lt(['Book Id' => (string) $joins, 'Title' => $x->title('Foreign four'), 'ISBNs' => $code, 'Series' => $x->title('F') . ' ; 4']);
$t->check($r['id'] === $joins && $x->codes($joins)['isbn_set'] === $code, 'with its number it is', json_encode($r));

$t->section('a set recorded by somebody else while a row is being read');
/** Another request writes a volume just before the transaction of the row starts, or a query fails or is overtaken. */
class RacingConnection extends \mysqli
{
    public ?\Closure $before = null;
    public function begin_transaction(int $flags = 0, ?string $name = null): bool
    {
        $before = $this->before;
        $this->before = null;
        $before?->__invoke();
        return parent::begin_transaction($flags, $name);
    }
    public ?\Closure $onPrepare = null;
    public function prepare(string $query): \mysqli_stmt|false
    {
        if ($this->onPrepare !== null) {
            ($this->onPrepare)($query);
        }
        return parent::prepare($query);
    }
}
$racing = ($t->connect)(RacingConnection::class);
$racing->set_charset('utf8mb4');
$code = $x->isbn13(98);
$racing->before = static fn () => $x->book('Race one', ['isbn_set' => $code]);
$importer = new \App\Controllers\LibraryThingImportController();
$parsed = (new ReflectionMethod($importer, 'parseLibraryThingRow'))->invoke($importer, ['Title' => $x->title('Race two'), 'ISBNs' => $code]);
/** Whether another connection holds the lock of that code. */
$locked = static fn (string $code): bool => $db->query("SELECT IS_USED_LOCK('pinakes-set:" . md5($db->query('SELECT DATABASE()')->fetch_row()[0] . "\0" . $code) . "')")->fetch_row()[0] !== null;
[$found, $locks] = (new ReflectionMethod($importer, 'beginRow'))->invoke($importer, $racing, $parsed, []);
$t->check($found === $code && $locked($code), 'LibraryThing: the row is written with the lock of that set', json_encode([$found, $locks]));
$racing->rollback();
\App\Support\SetVolumeRow::unlock($racing, $locks);
$t->check(!$locked($code), 'free again afterwards');
[$found, $locks] = (new ReflectionMethod($importer, 'beginRow'))->invoke($importer, $racing, ['titolo' => 'x', 'isbn13' => $x->isbn13(99), 'ean' => $x->isbn13(64)], []);
$t->check($found === null && $locked($x->isbn13(99)) && $locked($x->isbn13(64)), 'a row of no set holds the locks of all its codes: none of them can become a set while it is written', json_encode([$found, $locks]));
$racing->rollback();
\App\Support\SetVolumeRow::unlock($racing, $locks);
$t->check(!$locked($x->isbn13(99)) && !$locked($x->isbn13(64)), 'and frees them all');
[$found, $locks] = (new ReflectionMethod($importer, 'beginRow'))->invoke($importer, $racing, ['titolo' => 'x'], []);
$t->check([$found, $locks] === [null, []], 'a row without codes takes none');
$racing->rollback();
$during = [];
$state = [];
$csv->importParsedRow($racing, ['titolo' => $x->title('Plain CSV'), 'isbn13' => $x->isbn13(63)], [], $state, null, true, static function () use (&$during, $locked, $x): void {
    $during[] = $locked($x->isbn13(63));
});
$counters = $warnings = [];
(new \App\Support\Marc\MarcBookImporter($racing, \App\Support\Marc\MarcBookImporter::MODE_OVERWRITE, false))->import(['titolo' => $x->title('Plain MARC'), 'isbn13' => $x->isbn13(62)], $counters, $warnings, static function () use (&$during, $locked, $x): void {
    $during[] = $locked($x->isbn13(62));
});
$t->check($during === [true, true] && !$locked($x->isbn13(63)) && !$locked($x->isbn13(62)), 'CSV and MARC: the same, free again afterwards', json_encode($during));

$x->book('Stored codes', ['isbn13' => $x->isbn13(29), 'ean' => $x->isbn13(38)]);
$during = [];
(new \App\Support\Marc\MarcBookImporter($racing, \App\Support\Marc\MarcBookImporter::MODE_OVERWRITE, false))->import(['titolo' => $x->title('Stored codes'), 'isbn13' => $x->isbn13(29)], $counters, $warnings, static function () use (&$during, $locked, $x): void {
    $during = [$locked($x->isbn13(29)), $locked($x->isbn13(38))];
});
$t->check($during === [true, false], 'MARC: no lock is added halfway for a code only the book has, which would be out of order', json_encode($during));

$racing->onPrepare = static function (string $sql) use ($racing): void {
    if (str_contains($sql, 'l.isbn_set IN') && \App\Support\DbAtomic::inTransaction($racing)) {
        throw new \RuntimeException('Lost while the set was being read');
    }
};
$message = '';
try {
    $csv->importParsedRow($racing, ['titolo' => $x->title('Lost'), 'isbn13' => $x->isbn13(61)], [], $state);
} catch (\RuntimeException $e) {
    $message = $e->getMessage();
}
$racing->onPrepare = null;
$t->check($message === 'Lost while the set was being read' && !\App\Support\DbAtomic::inTransaction($racing) && !$locked($x->isbn13(61)), 'an error while the set is read leaves neither a transaction open nor a lock taken', json_encode([$message, \App\Support\DbAtomic::inTransaction($racing)]));
$racing->rollback();

$owner = $x->book('Race skip owner', ['isbn13' => $x->isbn13(59)]);
$racing->onPrepare = static function (string $sql) use ($racing, $x): void {
    if (str_starts_with($sql, 'SELECT id FROM libri WHERE deleted_at IS NULL AND (')) {
        $racing->onPrepare = null;
        $x->book('Race skip other', ['isbn_set' => $x->isbn13(59)]);
    }
};
$counters = [];
$r = (new \App\Support\Marc\MarcBookImporter($racing, \App\Support\Marc\MarcBookImporter::MODE_SKIP, false))->import(['titolo' => $x->title('Race skip record'), 'isbn13' => $x->isbn13(59)], $counters);
$t->check($r['action'] === 'created' && $r['id'] !== $owner && $counters['skipped'] === 0 && $counters['imported'] === 1, 'MARC, skipping duplicates: a volume is not taken for one because of a set recorded meanwhile', json_encode([$r, $counters]));
$owner = $x->book('Race owner', ['isbn13' => $x->isbn13(65)]);
$racing->before = static fn () => $x->book('Race other', ['isbn_set' => $x->isbn13(65)]);
$counters = [];
$r = (new \App\Support\Marc\MarcBookImporter($racing, \App\Support\Marc\MarcBookImporter::MODE_OVERWRITE, false))->import(['titolo' => $x->title('Race record'), 'isbn13' => $x->isbn13(65)], $counters);
$t->check($r['action'] === 'created' && $x->row($owner)['titolo'] === $x->title('Race owner') && $x->codes($r['id'])['isbn_set'] === $x->isbn13(65) && $counters['imported'] === 1 && $counters['updated'] === 0, 'MARC: the book chosen before the set was known is not written over', json_encode([$r, $x->row($owner)['titolo'], $counters]));
$owner = $x->book('Race CSV owner', ['isbn13' => $x->isbn13(66)]);
$racing->before = static fn () => $x->book('Race CSV other', ['isbn_set' => $x->isbn13(66)]);
$state = [];
$r = $csv->importParsedRow($racing, ['titolo' => $x->title('Race CSV row'), 'isbn13' => $x->isbn13(66)], [], $state);
$t->check($r['action'] === 'created' && $x->row($owner)['titolo'] === $x->title('Race CSV owner'), 'CSV: the same', json_encode($r));
$racing->close();

$code = $x->isbn13(76);
$a = $x->book('Own', ['isbn_set' => $code, 'isbn13' => $x->isbn13(77)]);
$state = [];
$r = $row(['titolo' => $x->title('Own'), 'isbn13' => $x->isbn13(78), 'isbn_set' => $code]);
$t->check($r['action'] === 'created' && $x->codes($a)['isbn13'] === $x->isbn13(77), 'a volume with the same title and another ISBN is another volume', json_encode($r));

$t->section('the code of the set next to an identifier of the volume');
$code = $x->isbn13(82);
$holder = $x->book('Next one', ['isbn13' => $code]);
$x->book('Next member', ['isbn_set' => $code]);
$barcode = static function (string $prefix) use ($x): string {
    $code = $prefix . substr($x->isbn13(83), 2, 10);
    $sum = 0;
    foreach (str_split($code) as $i => $digit) {
        $sum += (int) $digit * ($i % 2 === 0 ? 1 : 3);
    }
    return $code . (10 - $sum % 10) % 10;
};
$ean = $barcode('40');
$b = $x->book('Next two', ['ean' => $ean]);
$r = $lt(['Title' => $x->title('Next two'), 'ISBNs' => $code, 'Barcode' => $ean]);
$t->check($r['id'] === $b && $x->codes($b)['isbn_set'] === $code && $x->codes($b)['ean'] === $ean, 'LibraryThing: found by its EAN, the book is given the code of the set', json_encode([$r, $x->codes($b)]));
$counters = [];
$r = (new \App\Support\Marc\MarcBookImporter($db, \App\Support\Marc\MarcBookImporter::MODE_OVERWRITE, false))->import(['titolo' => $x->title('Next two'), 'isbn13' => $code, 'ean' => $ean], $counters);
$t->check($r['id'] === $b && $x->codes($holder)['isbn13'] === $code, 'MARC: the preview and the import agree on it', json_encode($r));
$c = $x->book('Next three', ['ean' => $barcode('41')]);
$d = $x->book('Next four', ['isbn13' => $x->isbn13(84)]);
$t->check($refused(static fn () => (new \App\Support\Marc\MarcBookImporter($db, \App\Support\Marc\MarcBookImporter::MODE_FILL, false))->import(['titolo' => $x->title('Next'), 'isbn13' => $x->isbn13(84), 'ean' => $barcode('41')], $counters)), 'MARC: two identifiers of two books are still refused');
$state = [];
$r = $row(['titolo' => $x->title('Next five'), 'isbn13' => $x->isbn13(85), 'ean' => $code]);
$t->check($r['shared_isbn'] === false && $x->codes($r['id'])['isbn13'] === $x->isbn13(85) && $x->codes($r['id'])['isbn_set'] === $code, 'CSV: the ISBN of the volume can still be looked up when only the EAN is the one of the set', json_encode([$r, $x->codes($r['id'])]));

$t->section('a row that finds its book another way');
$state = [];
$code = $x->isbn13(86);
$x->book('Way one', ['isbn13' => $code]);
$x->book('Way member', ['isbn_set' => $code, 'numero_serie' => '4']);
$b = $x->book('Way two');
$r = $row(['id' => (string) $b, 'isbn_set' => $code], ['titolo' => false]);
$t->check($r['id'] === $b && $x->codes($b)['isbn_set'] === $code && $x->row($b)['titolo'] === $x->title('Way two'), 'CSV: by its id alone, when the title is not to be updated', json_encode([$r, $x->codes($b)]));
$t->check($refused(static fn () => $row(['isbn_set' => $code], ['titolo' => false])), 'CSV: with neither id nor title it is still refused');
$gone([$c = $x->book('Way gone')]);
$noBook = false;
try {
    $row(['id' => (string) $c, 'isbn_set' => $code], ['titolo' => false]);
} catch (\Throwable) {
    $noBook = true;
}
$t->check($noBook, 'CSV: nor is the id of a deleted book enough');

$marcFill = new \App\Support\Marc\MarcBookImporter($db, \App\Support\Marc\MarcBookImporter::MODE_FILL, false);
$marcOver = new \App\Support\Marc\MarcBookImporter($db, \App\Support\Marc\MarcBookImporter::MODE_OVERWRITE, false);
$counters = [];
$b = $written('Way three', []);
$r = $marcFill->import(['titolo' => $x->title('Way three'), 'autori' => [$author], 'isbn13' => $code, 'ean' => $barcode('42')], $counters);
$t->check($r['id'] === $b && $x->codes($b)['isbn_set'] === $code, 'MARC: a new identifier does not hide the book with its title and author', json_encode([$r, $x->codes($b)]));
foreach (['fill' => [$marcFill, '43', 87], 'overwrite' => [$marcOver, '44', 88]] as $mode => [$marcImporter, $prefix, $n]) {
    $ean = $barcode($prefix);
    $b = $x->book("Way {$mode}", ['ean' => $ean, 'isbn13' => $x->isbn13($n), 'isbn10' => $mode === 'fill' ? null : $x->isbn10($n)]);
    $before = $x->codes($b);
    $r = $marcImporter->import(['titolo' => $x->title("Way {$mode}"), 'isbn13' => $code, 'ean' => $ean], $counters);
    $t->check($r['id'] === $b && $x->codes($b) === array_merge($before, ['isbn_set' => $code]), "MARC {$mode}: the volume joins the set and keeps its own ISBN", json_encode([$r, $before, $x->codes($b)]));
}
$b = $x->book('Way other set', ['ean' => $barcode('45'), 'isbn_set' => $x->isbn13(89)]);
$marcFill->import(['titolo' => $x->title('Way other set'), 'isbn13' => $code, 'ean' => $barcode('45')], $counters);
$t->check($x->codes($b)['isbn_set'] === $x->isbn13(89), 'MARC fill: a volume of another set stays in it');

foreach (['fill' => [$marcFill, 18, 19, 20, 21], 'overwrite' => [$marcOver, 22, 23, 24, 25]] as $mode => [$marcImporter, $s1, $s2, $own, $own2]) {
    // The record names no set; the book it finds does, and what the record lacks is taken from the book.
    $x->book("Stored {$mode} other", ['isbn_set' => $x->isbn13($s1)]);
    $x->book("Stored {$mode} another", ['isbn_set' => $x->isbn13($s2)]);
    foreach ([
        'without an ISBN, for the volume that has the code of the set as its own' => [$written("Stored {$mode} 1", ['isbn13' => $x->isbn13($s1)]), ['autori' => [$author]]],
        'with the ISBN of a book whose EAN is the code of the set' => [$x->book("Stored {$mode} 2", ['isbn13' => $x->isbn13($own), 'ean' => $x->isbn13($s2)]), ['isbn13' => $x->isbn13($own)]],
        'with the own ISBN of a volume of the set' => [$x->book("Stored {$mode} 3", ['isbn13' => $x->isbn13($own2), 'isbn_set' => $x->isbn13($s1)]), ['isbn13' => $x->isbn13($own2)]],
    ] as $case => [$b, $record]) {
        $before = $x->codes($b);
        $counters = [];
        $r = $marcImporter->import(['titolo' => (string) $x->row($b)['titolo'], 'numero_pagine' => '321'] + $record, $counters);
        $t->check($r['id'] === $b && $r['action'] === 'updated' && $x->codes($b) === $before && (int) $x->row($b)['numero_pagine'] === 321, "MARC {$mode}: a record {$case} updates it, once", json_encode([$r, $before, $x->codes($b)]));
    }
}

$b = $x->book('Way logged', ['ean' => $barcode('46')]);
$lt(['Title' => $x->title('Way logged'), 'ISBNs' => $code, 'Barcode' => $barcode('46')]);
$log = (string) json_encode($db->query("SELECT * FROM log_modifiche WHERE tabella = 'libri' AND record_id = {$b}")->fetch_all(MYSQLI_ASSOC));
$t->check(str_contains($log, 'isbn_set') && str_contains($log, $code), 'LibraryThing: the activity log has the change of the set', substr($log, 0, 400));

$t->section('two imports at once');
$other = ($t->connect)();
$name = 'pinakes-set:' . md5($db->query('SELECT DATABASE()')->fetch_row()[0] . "\0" . $code);
$held = static fn (): bool => $other->query("SELECT IS_USED_LOCK('{$name}')")->fetch_row()[0] !== null;
$during = false;
$csv->importParsedRow($db, ['titolo' => $x->title('At once'), 'isbn_set' => $code], [], $state, null, true, static function () use (&$during, $held): void {
    $during = $held();
});
$t->check($during && !$held(), 'the volume is looked for and added under a lock, free again afterwards');
$refused(static fn () => $csv->importParsedRow($db, ['titolo' => '', 'isbn_set' => $code], [], $state));
$t->check(!$held(), 'free after a refused row too');
$inferred = $x->isbn13(90);
$name = 'pinakes-set:' . md5($db->query('SELECT DATABASE()')->fetch_row()[0] . "\0" . $inferred);
$state = [];
$during = null;
$watch = static function () use (&$during, $other, &$name): void {
    $during = $other->query("SELECT IS_USED_LOCK('{$name}')")->fetch_row()[0] !== null;
};
$first = $csv->importParsedRow($db, ['titolo' => $x->title('Inferred 1'), 'isbn13' => $inferred, 'collana' => $x->title('Inf'), 'numero_serie' => '1'], [], $state, null, true, $watch);
$second = $csv->importParsedRow($db, ['titolo' => $x->title('Inferred 2'), 'isbn13' => $inferred, 'collana' => $x->title('Inf'), 'numero_serie' => '2'], [], $state, null, true, $watch);
$t->check($second['action'] === 'created' && $during === true, 'a set told only by the numbers of the file is locked too', json_encode([$first, $second, $during]));
$other->query("INSERT INTO libri SET titolo = '" . $db->real_escape_string($x->title('Inferred 3')) . "', isbn_set = '{$inferred}', numero_serie = '3', copie_totali = 1, copie_disponibili = 1");
$theirs = (int) $other->insert_id;
$third = $csv->importParsedRow($db, ['titolo' => $x->title('Inferred 3'), 'isbn13' => $inferred, 'collana' => $x->title('Inf'), 'numero_serie' => '3'], [], $state);
$t->check($third['id'] === $theirs, 'and the volume another import has just added is found, not added again', json_encode($third));
$shared = ['isbn13' => $x->isbn13(91), 'ean' => $barcode('47'), 'collana' => $x->title('Inf')];
$one = $csv->importParsedRow($db, $shared + ['titolo' => $x->title('Shared 1'), 'numero_serie' => '1'], [], $state);
$refused(static fn () => $csv->importParsedRow($db, $shared + ['titolo' => $x->title('Shared 2'), 'numero_serie' => '2'], [], $state));
$t->check($x->row($one['id'])['titolo'] === $x->title('Shared 1'), 'two volumes that also share a barcode: the first is not written over');
foreach (['CSV' => 26, 'LibraryThing' => 27, 'MARC' => 28] as $format => $n) {
    // Another process imports a row with the ISBN of a book while this one, not
    // committed yet, records that ISBN as the one of a set.
    $code = $x->isbn13($n);
    $owner = $x->book("Two {$format} owner", ['isbn13' => $code]);
    $before = $x->row($owner);
    $process = null;
    $pipes = [];
    $waited = false;
    $state = [];
    $volume = $csv->importParsedRow($db, ['titolo' => $x->title("Two {$format} volume"), 'isbn_set' => $code], [], $state, null, true, static function () use (&$process, &$pipes, &$waited, $other, $x, $t, $format, $code): void {
        $process = proc_open([PHP_BINARY, $t->root . '/tests/helpers/shared-isbn-427-import.php', $format, $x->title("Two {$format} row"), $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $connection = (int) fgets($pipes[1]);
        // Until it waits for the lock, or has gone on without it.
        do {
            usleep(20000);
            $waited = $other->query("SELECT 1 FROM information_schema.PROCESSLIST WHERE ID = {$connection} AND STATE = 'User lock'")->num_rows > 0;
        } while (!$waited && proc_get_status($process)['running']);
    });
    $output = trim((string) stream_get_contents($pipes[1]));
    $errors = trim((string) stream_get_contents($pipes[2]));
    proc_close($process);
    $theirs = json_decode($output, true);
    $t->check($waited && ($theirs['action'] ?? '') === 'created' && !in_array((int) $theirs['id'], [$owner, $volume['id']], true)
        && $x->codes((int) $theirs['id'])['isbn_set'] === $code && $x->row($owner) === $before, "{$format}: a second import waits for the first, adds its own volume and leaves the book with that ISBN as it was", json_encode([$waited, $output, $errors, $x->row($owner)['titolo']]));
}
$other->close();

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
