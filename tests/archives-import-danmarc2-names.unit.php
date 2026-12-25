<?php
declare(strict_types=1);

/**
 * Archives: the names of a danMARC2 record (100-710) become linked
 * authorities, as they do for MARC21.
 *
 * Run: php tests/archives-import-danmarc2-names.unit.php
 */

/** @var ArchivesRoundtrip $t */
$t = require __DIR__ . '/helpers/archives-roundtrip.php';

$unit = $t->unit('-D');
foreach ([['creator', 'person', 'Stauning'], ['subject', 'corporate', 'Partiet'], ['custodian', 'corporate', 'Arkivet'], ['associated', 'person', 'Andersen']] as [$role, $type, $name]) {
    $authority = $t->insert('authority_records', ['type' => $type, 'authorised_form' => "{$name} {$t->tag}", 'dates_of_existence' => '1873-1942']);
    $t->insert('archival_unit_authority', ['archival_unit_id' => $unit, 'authority_id' => $authority, 'role' => $role]);
}
$before = $t->links('-D');
$xml = $t->export([$unit], 'danmarc2');
$t->cleanup();
$t->import($xml);
$t->same(4, count($before), 'fixture: four names');
$t->same($before, $t->links('-D'), 'every name is linked with its role and type');
$t->same('1873-1942', $t->authority("Stauning {$t->tag}")['dates_of_existence'] ?? null, 'the dates of the person are kept');
$t->import($xml);
$t->same($before, $t->links('-D'), 'a second import adds nothing');

// danMARC2 proper keeps the forename in *h.
$t->import(str_replace(
    '</record>',
    '<datafield tag="700" ind1=" " ind2=" "><subfield code="a">Hansen ' . $t->tag . '</subfield><subfield code="h">Peter</subfield></datafield></record>',
    $xml
));
$t->check(in_array("associated|person|Hansen {$t->tag}, Peter", $t->links('-D'), true), 'surname *a and forename *h make one name');
$t->finish();
