<?php
declare(strict_types=1);

/**
 * Archives: a unit with an end date and no start date shows it everywhere its
 * dates are written: pages, Dublin Core, danMARC2 and IIIF.
 *
 * Run: php tests/archives-end-date-only-display.unit.php
 */

/** @var ArchivesRoundtrip $t */
$t = require __DIR__ . '/helpers/archives-roundtrip.php';

$dates = ['-END' => [null, 1950], '-BOTH' => [1900, 1950], '-SAME' => [1900, 1900], '-START' => [1900, null], '-NONE' => [null, null]];
$ids = [];
foreach ($dates as $suffix => [$start, $end]) {
    $ids[$suffix] = $t->unit($suffix, ['date_start' => $start, 'date_end' => $end]);
}
$dc = static function (array $row) use ($t): ?string {
    $xw = new XMLWriter();
    $xw->openMemory();
    $t->call('writeDublinCoreRecord', $xw, $row, []);
    return preg_match('#<dc:date[^>]*>([^<]*)<#', $xw->outputMemory(), $m) === 1 ? $m[1] : null;
};
foreach (['-END' => '/1950', '-BOTH' => '1900/1950', '-SAME' => '1900', '-START' => '1900', '-NONE' => null] as $suffix => $expected) {
    $t->same($expected, $dc($t->row($suffix)), "Dublin Core {$suffix}");
}
$danmarc = $t->export([$ids['-END']], 'danmarc2');
$t->check(preg_match('#tag="260"[^>]*>\s*<subfield code="c">\?-1950<#', $danmarc) === 1, 'danMARC2: 260 *c');

$get = static fn(string $path): \Psr\Http\Message\ServerRequestInterface =>
    (new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest('GET', $path);
$response = static fn(): \Slim\Psr7\Response => new \Slim\Psr7\Response();
$pages = [
    'admin list'  => (string) $t->plugin->indexAction($get('/admin/archives'), $response())->getBody(),
    'admin page'  => (string) $t->plugin->showAction($get('/admin/archives/1'), $response(), $ids['-END'])->getBody(),
    'public page' => (string) $t->plugin->publicShowAction($get('/archives/1'), $response(), $ids['-END'], slugify_text((string) $t->row('-END')['constructed_title']))->getBody(),
];
foreach ($pages as $label => $html) {
    $t->check(str_contains($html, '?–1950'), $label);
}
$t->check(str_contains(stripslashes($pages['public page']), '../1950'), 'public page: structured data');
$t->check(str_contains($t->import($t->export([$ids['-END']]), false, true), '?–1950'), 'import page, dry run');
$t->finish();
