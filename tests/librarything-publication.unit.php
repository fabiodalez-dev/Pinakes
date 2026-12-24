<?php
declare(strict_types=1);

/**
 * LibraryThing "Publication": the publisher is read without the city and the year,
 * and both Pinakes exports write a value the import reads back.
 *
 * The books list export wrote "Mondadori, 1980", and importing that file created a
 * publisher called "Mondadori, 1980".
 *
 * Run: php tests/librarything-publication.unit.php
 */

require_once dirname(__DIR__) . '/vendor/autoload.php';

$passed = 0;
$failed = 0;
$check = static function (bool $ok, string $label, mixed $got = null) use (&$passed, &$failed): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $label . ($ok ? '' : '  [got ' . var_export($got, true) . ']') . PHP_EOL;
    $ok ? $passed++ : $failed++;
};

$new = static fn (string $class): object => (new ReflectionClass($class))->newInstanceWithoutConstructor();
$importer = $new(\App\Controllers\LibraryThingImportController::class);
$parseRow = new ReflectionMethod($importer, 'parseLibraryThingRow');
$publisher = static fn (string $cell): mixed => $parseRow->invoke($importer, ['Title' => 'P', 'Publication' => $cell])['editore'] ?? null;

echo "Import\n";
foreach ([
    'Mondadori, 1980' => 'Mondadori',
    'Mondadori, 1980, 320 p.' => 'Mondadori',
    'Mondadori (1980)' => 'Mondadori',
    'Milano, Mondadori, 1980' => 'Mondadori',
    'Milano, Adelphi, [2000]' => 'Adelphi',
    '[Caselle di Sommacampagna, Cierre], 2016' => 'Cierre',
    'Bao Publishing (2020), 208 pagine' => 'Bao Publishing',
    'Rosenberg & Sellier (2017), Edition: Prima edizione, 1280 pages' => 'Rosenberg & Sellier',
    'Little, Brown and Company (1991)' => 'Little, Brown and Company',
    'Little, Brown and Company' => 'Little, Brown and Company',
    'Mondadori' => 'Mondadori',
] as $cell => $expected) {
    $got = $publisher($cell);
    $check($got === $expected, "\"{$cell}\" is {$expected}", $got);
}

echo "Round trip\n";
$listExport = $new(\App\Controllers\LibriController::class);
foreach (['Mondadori', 'Little, Brown and Company', 'Einaudi (Torino)'] as $name) {
    $book = ['titolo' => 'P', 'editore_nome' => $name, 'anno_pubblicazione' => '1980'];
    foreach ([
        'books list export' => [$listExport, [$book, '1980']],
        'LibraryThing export' => [$importer, [$book]],
    ] as $label => [$exporter, $args]) {
        $headers = (new ReflectionMethod($exporter, 'getLibraryThingHeaders'))->invoke($exporter);
        $row = array_combine($headers, (new ReflectionMethod($exporter, 'formatLibraryThingRow'))->invoke($exporter, ...$args));
        $got = $parseRow->invoke($importer, array_map('strval', $row))['editore'] ?? null;
        $check($got === $name, "{$label}: {$name} comes back as itself", $got);
    }
}

echo PHP_EOL . "{$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
