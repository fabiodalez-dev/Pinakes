<?php
declare(strict_types=1);

/**
 * SBN: the number of pages out of the physical description. "3 pt. (1200 p.)", three
 * parts of 1200 pages in all, was catalogued as a book of 3 pages, because "3 p" of
 * "3 pt." was read as pages.
 *
 * Run: php tests/sbn-extract-pages.unit.php
 */

require_once dirname(__DIR__) . '/vendor/autoload.php';

$passed = 0;
$failed = 0;
$check = static function (bool $ok, string $label, mixed $got = null) use (&$passed, &$failed): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $label . ($ok ? '' : '  [got ' . var_export($got, true) . ']') . PHP_EOL;
    $ok ? $passed++ : $failed++;
};
require_once dirname(__DIR__) . '/storage/plugins/z39-server/classes/SbnClient.php';

$client = new \Plugins\Z39Server\Classes\SbnClient();
$parse = new ReflectionMethod($client, 'parseFullRecord');
$pages = static fn (string $description): mixed => $parse->invoke($client, ['titolo' => 'T', 'descrizioneFisica' => $description])['numero_pagine'] ?? null;
foreach ([
    '3 pt. (1200 p.)' => 1200,
    '2 pt. ; 22 cm' => null,
    '1 v., 12 pezzi' => null,
    '2 v. (XX, 1200 p. compl.)' => 1200,
    'LXXIII, 62 p. ; 21 cm.' => 62,
    '345 p., 12 p. di tav. : ill. ; 24 cm' => 345,
    '345, [3] p. ; 21 cm' => 345,
    '[24] p. : ill. ; 30 cm' => 24,
    '320 p' => 320,
    '320p.' => 320,
    '320 pp.' => 320,
    '123 pages' => 123,
    '208 pagine' => 208,
    '208 pag. ; 20 cm' => 208,
    '1 CD-ROM' => null,
] as $description => $expected) {
    $got = $pages($description);
    $check($got === $expected, "\"{$description}\" has " . ($expected ?? 'no') . ' pages', $got);
}

echo PHP_EOL . "{$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
