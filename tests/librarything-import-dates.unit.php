<?php
declare(strict_types=1);

/**
 * LibraryThing import: a date that is not complete, or that can be read two ways,
 * must not become a day nobody wrote.
 *
 * strtotime() reads "2019" as 20:19 of today, "2019-05" as the first of May and
 * "03/04/2021" as the 4th of March: the catalogue showed those as the day the book
 * was read. LibraryThing itself exports ISO days, in brackets for Entry Date
 * ("[2024-12-30]", see tests/seeds/import-librarything-20books.tsv).
 *
 * Run: php tests/librarything-import-dates.unit.php
 */

require_once dirname(__DIR__) . '/vendor/autoload.php';

$passed = 0;
$failed = 0;
$check = static function (bool $ok, string $label, mixed $got = null) use (&$passed, &$failed): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $label . ($ok ? '' : '  [got ' . var_export($got, true) . ']') . PHP_EOL;
    $ok ? $passed++ : $failed++;
};

$controller = (new ReflectionClass(\App\Controllers\LibraryThingImportController::class))->newInstanceWithoutConstructor();
$parseRow = new ReflectionMethod($controller, 'parseLibraryThingRow');
$dateRead = static fn (string $cell): mixed => $parseRow->invoke($controller, ['Title' => 'Dates', 'Date Read' => $cell])['date_read'];

echo "Incomplete or ambiguous: no date\n";
foreach (['2019', '[2019]', '2019-05', '2019/05', '05/2019', 'May 2019', '2019 May', 'May 5', '03/04/2021', '3-4-2021', '2019-00-00', '2019-13-45', '2019-02-30', '30/02/2019', 'yesterday', 'x', '12:30', '03/04/21',
    '2021/03/04 - 2021/05/06', '2021-03-04 - 2021-05-06', '2021-03-04/2021-05-06', '2021-03-04 10:00 - 2021-05-06 11:00', '25/12/2021 - 28/12/2021', '12 May 2019 - 14 June 2019', 'May 12, 2019 - May 14, 2019', 'May 12 - 14, 2019', '12-14 May 2019'] as $cell) {
    $got = $dateRead($cell);
    $check($got === null || $got === '', "\"{$cell}\" gives no date", $got);
}

echo "Complete: the day that was written\n";
foreach ([
    '2019-05-12' => '2019-05-12',
    '[2024-12-30]' => '2024-12-30',
    '2019-5-2' => '2019-05-02',
    '2019/05/12' => '2019-05-12',
    '2019-05-12 10:30:00' => '2019-05-12',
    '2019-05-12T10:30:00Z' => '2019-05-12',
    '2019-05-12 10:30' => '2019-05-12',
    '2019-05-12T10:30:00.000+02:00' => '2019-05-12',
    '25/12/2021 10:30' => '2021-12-25',
    'May 12, 2019' => '2019-05-12',
    '12 May 2019' => '2019-05-12',
    '20190512' => '2019-05-12',
    '12.05.2019' => '2019-05-12',
    '12/25/2021' => '2021-12-25',
    '25/12/2021' => '2021-12-25',
    '04/04/2021' => '2021-04-04',
] as $cell => $expected) {
    $got = $dateRead((string) $cell);
    $check($got === $expected, "\"{$cell}\" is {$expected}", $got);
}

echo "The same rule on every date of the row\n";
$row = $parseRow->invoke($controller, ['Title' => 'Dates', 'Acquired' => '2019', 'Entry Date' => '2019', 'Date Started' => '2019', 'Lending Start' => '2019', 'Lending End' => '2019']);
foreach (['data_acquisizione', 'entry_date', 'date_started', 'lending_start', 'lending_end'] as $field) {
    $check(empty($row[$field]), "{$field} stays empty for \"2019\"", $row[$field] ?? null);
}

echo PHP_EOL . "{$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
