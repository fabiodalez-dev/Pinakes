<?php
declare(strict_types=1);

/**
 * LibraryThing import: List Price, Purchase Price and Value with a thousands
 * separator. "1,234.56" became "1.234.56", which is not a number, and the price was
 * dropped without a word; "1,234" was stored as 1.23.
 *
 * Run: php tests/librarything-import-prices.unit.php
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

foreach (['List Price' => 'prezzo', 'Purchase Price' => 'prezzo', 'Value' => 'value'] as $column => $field) {
    echo "{$column}\n";
    foreach ([
        '1,234.56' => 1234.56,
        '$1,234.56' => 1234.56,
        '1.234,56 €' => 1234.56,
        '1,234,567.89' => 1234567.89,
        '1,234' => 1234.0,
        '1.234.567' => 1234567.0,
        '0,999' => 0.999,
        'Rs. 500' => 500.0,
        '12.50' => 12.5,
        '12,50' => 12.5,
        'USD 9.99' => 9.99,
        '20' => 20.0,
    ] as $cell => $expected) {
        $got = $parseRow->invoke($controller, ['Title' => 'Price', $column => (string) $cell])[$field] ?? null;
        $check($got !== null && abs((float) $got - $expected) < 0.001, "\"{$cell}\" is {$expected}", $got);
    }
    foreach (['gift', '€'] as $cell) {
        $got = $parseRow->invoke($controller, ['Title' => 'Price', $column => $cell])[$field] ?? null;
        $check($got === null, "\"{$cell}\" is no price", $got);
    }
}

echo PHP_EOL . "{$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
