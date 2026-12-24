<?php
declare(strict_types=1);

/**
 * CSV import: the price column. "1,234" is one thousand two hundred and thirty-four:
 * a price has no third decimal, so a comma before groups of three digits separates
 * thousands. It was stored as 1.23, and "1,234,567" refused the whole row.
 *
 * Run: php tests/csv-import-prices.unit.php
 */

require dirname(__DIR__) . '/vendor/autoload.php';

$passed = 0;
$failed = 0;
$importer = new \App\Controllers\CsvImportController();
$price = static function (string $cell) use ($importer): mixed {
    try {
        return $importer->normalizeImportRow(['titolo' => 'T', 'prezzo' => $cell])['prezzo'];
    } catch (Throwable) {
        return 'refused';
    }
};
$cases = [
    // thousands
    '1,234' => 1234.0, '€ 12,500' => 12500.0, '1,234,567' => 1234567.0, '1.234.567' => 1234567.0,
    // as before
    '1,234.56' => 1234.56, '1.234,56' => 1234.56, '12,50' => 12.5, '12.50' => 12.5, '12,5' => 12.5,
    '0,999' => 0.999, '1234,50' => 1234.5, '1234' => 1234.0, '€ 9,90' => 9.9, '' => null,
    '-1,234' => 'refused', '-5' => 'refused', 'gratis' => 'refused',
];
foreach ($cases as $cell => $expected) {
    $got = $price((string) $cell);
    $ok = $got === $expected;
    echo ($ok ? '  OK   ' : '  FAIL ') . "\"{$cell}\" is " . json_encode($expected) . ($ok ? '' : ' [got ' . json_encode($got) . ']') . PHP_EOL;
    $ok ? $passed++ : $failed++;
}
echo PHP_EOL . "{$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
