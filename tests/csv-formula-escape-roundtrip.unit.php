<?php
declare(strict_types=1);

/**
 * CSV formula escape: every export -> import round-trip is byte-stable.
 *
 * The books, LibraryThing and patrons importers must preserve literal
 * apostrophes from older and external files while undoing the prefix on
 * formula cells produced by the real export writer.
 *
 * Run: php tests/csv-formula-escape-roundtrip.unit.php
 */

use App\Controllers\CsvImportController;
use App\Controllers\LibraryThingImportController;
use App\Support\Csv;
use App\Support\UserImport;

require dirname(__DIR__) . '/vendor/autoload.php';

$passed = 0;
$failed = 0;
$check = static function (bool $ok, string $label) use (&$passed, &$failed): void {
    if ($ok) {
        $passed++;
        echo "  OK  {$label}\n";
    } else {
        $failed++;
        echo "  FAIL {$label}\n";
    }
};

// Values a library really holds, plus every formula character the writer escapes.
$values = [
    "'Twas the night before Christmas",
    "'Salem's Lot",
    "''Two apostrophes",
    '=SUM(A1)',
    '+39 02 1234567',
    '-Anon',
    '@note',
    "\tTab first",
    "\rCarriage return first",
    'Plain title',
    "O'Brien, Flann",
];

/** The cells as the real export writes them and the real reader reads them back. */
$roundTrip = static function (string $delimiter) use ($values): array {
    $writer = Csv::writerToString($delimiter, "'");
    $writer->insertOne($values);
    $rows = iterator_to_array(Csv::readerFromString($writer->toString(), $delimiter)->getRecords(), false);
    return $rows[0] ?? [];
};

$importers = [
    'books CSV' => [
        ';',
        static function (string $v): string {
            $m = new ReflectionMethod(CsvImportController::class, 'unescapeCsvFormula');
            return $m->invoke((new ReflectionClass(CsvImportController::class))->newInstanceWithoutConstructor(), $v);
        },
    ],
    'LibraryThing TSV' => [
        "\t",
        static fn (string $v): string => (new ReflectionMethod(LibraryThingImportController::class, 'unescapeFormula'))->invoke(null, $v),
    ],
    'patrons CSV' => [
        ';',
        static fn (string $v): string => (new ReflectionMethod(UserImport::class, 'cell'))->invoke(null, $v),
    ],
];

$exported = $roundTrip(';');
$check(array_slice($exported, 0, 3) === array_slice($values, 0, 3),
    'export keeps literal apostrophes in the 0.9.6 file format');
$check(array_slice($exported, 3, 6) === array_map(static fn (string $cell): string => "'" . $cell, array_slice($values, 3, 6)),
    'export still protects each of the six formula starters');

foreach ($importers as $name => [$delimiter, $unescape]) {
    echo "\n{$name}\n";
    $cells = $roundTrip($delimiter);
    foreach ($values as $i => $original) {
        // The patron importer trims every cell: compare with what it keeps.
        $expected = $name === 'patrons CSV' ? trim($original) : $original;
        $got = $unescape((string) ($cells[$i] ?? ''));
        $check($got === $expected, sprintf('export -> import keeps %s (got %s)', json_encode($expected), json_encode($got)));
    }
    $legacyLine = "\"''Edizione storica\"{$delimiter}\"'Il catalogo\"{$delimiter}\"'=SUM(A1)\"\n";
    $legacy = iterator_to_array(Csv::readerFromString($legacyLine, $delimiter)->getRecords(), false)[0];
    $check(array_map($unescape, $legacy) === ["''Edizione storica", "'Il catalogo", '=SUM(A1)'],
        'unmodified 0.9.6 or external file preserves apostrophes and decodes the historical formula prefix');
}

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
