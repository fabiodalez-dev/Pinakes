<?php
declare(strict_types=1);

/**
 * Archives: an ARK that belongs to another unit never makes the import write
 * on that unit, even when it was taken after the file was read.
 *
 * Run: php tests/archives-import-ark-conflict.unit.php
 */

/** @var ArchivesRoundtrip $t */
$t = require __DIR__ . '/helpers/archives-roundtrip.php';

$ark = "ark:/12345/{$t->tag}";
$t->unit('-HOLDER', ['ark_identifier' => $ark, 'published' => 0, 'deleted_at' => '2026-01-01 00:00:00']);
$before = $t->row('-HOLDER');
$record = [
    'reference_code' => "{$t->tag}-NEW", 'institution_code' => 'PINAKES', 'level' => 'fonds',
    'constructed_title' => 'Nuovo', 'ark_identifier' => $ark, 'published' => 1,
];
$outcome = $t->call('importArchivalUnitRecord', $record);
$t->same($before, $t->row('-HOLDER'), 'the unit that has the ARK is untouched');
$t->same('Nuovo', $t->row('-NEW')['constructed_title'] ?? null, 'the unit of the record is imported');
$t->same(null, $t->row('-NEW')['ark_identifier'] ?? null, 'without the ARK');
$t->same('inserted', $outcome['action'], 'and counted as inserted');

$record['ark_identifier'] = $ark . 'x';
$t->call('importArchivalUnitRecord', $record);
$t->same($ark . 'x', $t->row('-NEW')['ark_identifier'] ?? null, 'a free ARK is written on a unit already there');
$t->finish();
