<?php
declare(strict_types=1);

/**
 * Archives: EAD3 marks the years before the common era as such.
 *
 * Run: php tests/archives-export-ead3-era.unit.php
 */

/** @var ArchivesRoundtrip $t */
$t = require __DIR__ . '/helpers/archives-roundtrip.php';

foreach ([
    [[1900, 1950], 'ce'], [[1900, null], 'ce'],
    [[-300, -50], 'bce'], [[-50, null], 'bce'],
    // One attribute covers the whole range: across the two eras it would be
    // wrong for one of the dates, so it is left out.
    [[-50, 100], null],
] as [[$start, $end], $era]) {
    $xw = new XMLWriter();
    $xw->openMemory();
    $t->call('writeEad3Document', $xw, ['id' => 0, 'reference_code' => 'X', 'level' => 'fonds', 'constructed_title' => 'X', 'date_start' => $start, 'date_end' => $end], [], []);
    $label = json_encode([$start, $end]);
    $t->same(1, preg_match('#<unitdatestructured[^>]*>#', $xw->outputMemory(), $m), "{$label} → the dates are there");
    $actual = preg_match('#era="(\w+)"#', $m[0] ?? '', $e) === 1 ? $e[1] : null;
    $t->same($era, $actual, $label . ' → era ' . ($era ?? 'omitted'));
}
$t->finish();
