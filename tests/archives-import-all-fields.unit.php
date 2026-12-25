<?php
declare(strict_types=1);

/**
 * Archives: every field the MARCXML export writes comes back on import, the
 * position in the tree included.
 *
 * Run: php tests/archives-import-all-fields.unit.php
 */

/** @var ArchivesRoundtrip $t */
$t = require __DIR__ . '/helpers/archives-roundtrip.php';

$common = [
    'predominant_dates' => '1910-1920', 'date_gaps' => 'Manca il 1915', 'arrangement_system' => 'Cronologico',
    'originals_location' => 'Archivio di Stato', 'copies_location' => 'Microfilm', 'physical_location' => 'Scaffale 3',
    'material_status' => 'completed', 'registration_date' => '2024-05-01',
];
$marc21Only = [
    'appraisal' => 'Scartati i duplicati', 'ark_identifier' => 'ark:/12345/' . $t->tag,
    'rights_statement_url' => 'https://rightsstatements.org/vocab/InC/1.0/',
];

// ── MARC21 ──────────────────────────────────────────────────────────────────
$root = $t->unit('-R');
$child = $t->unit('-C', ['level' => 'series', 'parent_id' => $root] + $common + $marc21Only);
$grandchild = $t->unit('-G', ['level' => 'item', 'parent_id' => $child]);
$xml = $t->export([$root, $child, $grandchild]);
$t->cleanup();
$t->import($xml);
$row = $t->row('-C') ?? [];
foreach ($common + $marc21Only as $column => $value) {
    $t->same($value, $row[$column] ?? null, "MARC21: {$column}");
}
$t->same((int) ($t->row('-R')['id'] ?? -1), (int) ($row['parent_id'] ?? 0), 'MARC21: the series is under its fonds');
$t->same((int) ($row['id'] ?? -1), (int) ($t->row('-G')['parent_id'] ?? 0), 'MARC21: the item is under its series');

// Children listed before their parent.
$t->cleanup();
preg_match_all('#<record .*?</record>#s', $xml, $m);
$t->import(ArchivesRoundtrip::collection(implode('', array_reverse($m[0]))));
$t->same((int) ($t->row('-R')['id'] ?? -1), (int) ($t->row('-C')['parent_id'] ?? 0), 'the order of the records does not matter');

// A parent that is not there is reported, and the unit still imported.
$t->cleanup();
$page = $t->import(ArchivesRoundtrip::collection($m[0][1]));
$t->check($t->row('-C') !== null && ($t->row('-C')['parent_id'] ?? null) === null, 'without its parent the unit is imported at the top level');
$t->check(str_contains($page, 'Unità superiore ' . $t->tag . '-R non trovata'), 'and the missing parent is reported');

// A file cannot close a loop in the tree.
$t->cleanup();
$t->import($xml);
$t->db->query("UPDATE archival_units SET parent_id = NULL WHERE reference_code = '{$t->tag}-C'");
$t->db->query("UPDATE archival_units SET parent_id = " . (int) $t->row('-G')['id'] . " WHERE reference_code = '{$t->tag}-R'");
$t->import($xml);
$t->same(null, $t->row('-C')['parent_id'] ?? null, 'a parent that sits below the unit is refused');

// An ARK belongs to one unit: the record must not land on the other one.
$t->cleanup();
$t->unit('-OTHER', ['constructed_title' => 'Altra unità', 'ark_identifier' => $marc21Only['ark_identifier']]);
$page = $t->import($xml);
$t->same('Altra unità', $t->row('-OTHER')['constructed_title'] ?? null, 'an ARK in use does not overwrite the unit that has it');
$t->check($t->row('-C') !== null && ($t->row('-C')['ark_identifier'] ?? null) === null, 'the record is imported without the ARK');
$t->check(str_contains($page, 'Identificatore ARK già utilizzato'), 'and the ARK in use is reported');

// ── danMARC2 ────────────────────────────────────────────────────────────────
$t->cleanup();
$id = $t->unit('-D', $common);
$xml = $t->export([$id], 'danmarc2');
$t->cleanup();
$t->import($xml);
$row = $t->row('-D') ?? [];
foreach ($common as $column => $value) {
    $t->same($value, $row[$column] ?? null, "danMARC2: {$column}");
}

// A file without these fields leaves what the unit has.
$t->import(preg_replace('#<datafield tag="(501|512|529|852)".*?</datafield>#s', '', $xml));
$t->same('Scaffale 3', $t->row('-D')['physical_location'] ?? null, 'a file without the field does not erase it');

// A general note in somebody else's record is not a list of date gaps, and a
// note longer than the column does not stop the record.
$t->import(ArchivesRoundtrip::collection(
    '<record><leader>00000npcaa2200000 i 4500</leader><controlfield tag="001">' . $t->tag . '-X</controlfield>'
    . '<datafield tag="245" ind1="0" ind2="0"><subfield code="a">Papers</subfield></datafield>'
    . '<datafield tag="500" ind1=" " ind2=" "><subfield code="a">Title from box.</subfield></datafield>'
    . '<datafield tag="535" ind1="1" ind2=" "><subfield code="a">' . str_repeat('x', 600) . '</subfield></datafield></record>'
));
$t->check($t->row('-X') !== null && $t->row('-X')['date_gaps'] === null, 'a foreign 500 is not read as date gaps');
$t->finish();
