<?php
declare(strict_types=1);

/**
 * Archives: a unit with an end date and no start date keeps it in MARC21 (and
 * back) and in EAD3.
 *
 * Run: php tests/archives-export-end-date-only.unit.php
 */

/** @var ArchivesRoundtrip $t */
$t = require __DIR__ . '/helpers/archives-roundtrip.php';

$cases = ['-A' => [null, 1950], '-B' => [null, -50], '-C' => [-50, null], '-D' => [-50, 100], '-E' => [1900, 1950], '-F' => [1900, null], '-G' => [null, null]];
$ids = [];
foreach ($cases as $suffix => [$start, $end]) {
    $ids[$suffix] = $t->unit($suffix, ['date_start' => $start, 'date_end' => $end]);
}
$xml = $t->export(array_values($ids));
$row = $t->call('findById', $ids['-A']);
$t->check(preg_match('#<controlfield tag="008">.{6}iuuuu1950#', $xml) === 1, 'MARC21: 008 has an unknown first date and 1950');
$t->check($t->call('validateMarcXmlSchema', $xml) === [], 'MARC21: the file is still valid');
$xw = new XMLWriter();
$xw->openMemory();
$t->call('writeEad3Document', $xw, $row, [], []);
$ead = $xw->outputMemory();
$t->check(str_contains($ead, '<todate standarddate="1950">1950</todate>') && !str_contains($ead, '<fromdate'), 'EAD3: a range with only its end');

$t->cleanup();
$t->import($xml);
foreach ($cases as $suffix => $dates) {
    $r = $t->row($suffix) ?? ['date_start' => 'missing', 'date_end' => 'missing'];
    $t->same(
        $dates,
        [$r['date_start'] === null ? null : (int) $r['date_start'], $r['date_end'] === null ? null : (int) $r['date_end']],
        'MARC21 round trip: ' . json_encode($dates)
    );
}
$t->finish();
