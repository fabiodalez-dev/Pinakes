<?php
declare(strict_types=1);

/**
 * Both LibraryThing exports name the language in English, whatever the spelling
 * stored in the catalogue. The books list export knew five lower-case Italian names
 * only, so a book saved by the form ("Italiano") went out as "Italiano".
 *
 * Run: php tests/librarything-export-languages.unit.php
 */

require_once dirname(__DIR__) . '/vendor/autoload.php';

$passed = 0;
$failed = 0;
$check = static function (bool $ok, string $label, mixed $got = null) use (&$passed, &$failed): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $label . ($ok ? '' : '  [got ' . var_export($got, true) . ']') . PHP_EOL;
    $ok ? $passed++ : $failed++;
};

$new = static fn (string $class): object => (new ReflectionClass($class))->newInstanceWithoutConstructor();
$list = $new(\App\Controllers\LibriController::class);
$dedicated = $new(\App\Controllers\LibraryThingImportController::class);
foreach (['books list export' => [$list, ['1980']], 'LibraryThing export' => [$dedicated, []]] as $label => [$exporter, $extra]) {
    echo "{$label}\n";
    $headers = (new ReflectionMethod($exporter, 'getLibraryThingHeaders'))->invoke($exporter);
    $format = new ReflectionMethod($exporter, 'formatLibraryThingRow');
    foreach ([
        'Italiano' => 'Italian',
        'italiano' => 'Italian',
        'English' => 'English',
        'Inglese' => 'English',
        'Français' => 'French',
        'Русский' => 'Russian',
        'portoghese' => 'Portuguese',
        'Italiano, English' => 'Italian, English',
        'Esperanto' => 'Esperanto',
    ] as $stored => $expected) {
        $row = array_combine($headers, $format->invoke($exporter, ['titolo' => 'L', 'lingua' => $stored], ...$extra));
        $check($row['Languages'] === $expected, "\"{$stored}\" goes out as {$expected}", $row['Languages']);
    }
}

echo PHP_EOL . "{$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
