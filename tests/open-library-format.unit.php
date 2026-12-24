<?php
declare(strict_types=1);

/**
 * Open Library: the binding of a pocket edition. "Mass Market Paperback" contains
 * "Paperback", which was tested first, so every pocket edition came out as Brossura.
 *
 * Run: php tests/open-library-format.unit.php
 */

require_once dirname(__DIR__) . '/vendor/autoload.php';

$passed = 0;
$failed = 0;
$check = static function (bool $ok, string $label, mixed $got = null) use (&$passed, &$failed): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $label . ($ok ? '' : '  [got ' . var_export($got, true) . ']') . PHP_EOL;
    $ok ? $passed++ : $failed++;
};
require_once dirname(__DIR__) . '/storage/plugins/open-library/OpenLibraryPlugin.php';

$plugin = (new ReflectionClass(\App\Plugins\OpenLibrary\OpenLibraryPlugin::class))->newInstanceWithoutConstructor();
$format = new ReflectionMethod($plugin, 'extractFormat');
foreach ([
    'Mass Market Paperback' => 'Tascabile',
    'mass market paperback' => 'Tascabile',
    'Paperback' => 'Brossura',
    'Trade paperback' => 'Brossura',
    'Hardcover' => 'Rilegato',
    'eBook' => 'eBook',
    'Library Binding' => 'Library Binding',
    '' => '',
] as $sent => $expected) {
    $got = $format->invoke($plugin, ['physical_format' => $sent]);
    $check($got === $expected, "\"{$sent}\" is \"{$expected}\"", $got);
}

echo PHP_EOL . "{$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
