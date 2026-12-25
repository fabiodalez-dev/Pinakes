<?php
declare(strict_types=1);

/**
 * Archives: every specific material survives a danMARC2 export and import.
 *
 * Run: php tests/archives-import-danmarc2-materials.unit.php
 */

use App\Plugins\Archives\ArchivesPlugin;

/** @var ArchivesRoundtrip $t */
$t = require __DIR__ . '/helpers/archives-roundtrip.php';

$ids = [];
foreach (array_keys(ArchivesPlugin::SPECIFIC_MATERIALS) as $material) {
    $ids[] = $t->unit("-{$material}", ['level' => 'item', 'specific_material' => $material]);
}
$xml = $t->export($ids, 'danmarc2');
// 001 *a => 009 *g of the same record: two swapped codes would survive the way back.
$codes = [];
$doc = new SimpleXMLElement($xml);
$doc->registerXPathNamespace('m', ArchivesRoundtrip::NS);
foreach ($doc->xpath('//m:record') ?: [] as $record) {
    $field = [];
    foreach ($record->children(ArchivesRoundtrip::NS)->datafield as $datafield) {
        foreach ($datafield->children(ArchivesRoundtrip::NS)->subfield as $subfield) {
            $field[$datafield->attributes()['tag'] . $subfield->attributes()['code']] ??= (string) $subfield;
        }
    }
    $codes[$field['001a'] ?? ''] = $field['009g'] ?? null;
}
$t->cleanup();
$t->import($xml);
foreach (ArchivesPlugin::SPECIFIC_MATERIALS as $material => $label) {
    $t->same($material, $t->row("-{$material}")['specific_material'] ?? null, "{$material} stays {$material}");
    // The code in the label is the one the file must carry ("Map / cartographic (hk)").
    if (preg_match('/\((\w{2})\)$/', $label, $m) === 1) {
        $t->same($m[1], $codes["{$t->tag}-{$material}"] ?? null, "{$material} is written as {$m[1]}");
    }
}

// Files written before the fix: 009 *g bf, with the material only in 245 *m.
$old = $t->export([$t->unit('-OLD', ['level' => 'item', 'specific_material' => 'map'])], 'danmarc2');
$old = preg_replace('#<subfield code="a">.</subfield>(\s*)<subfield code="g">\w\w</subfield>#', '<subfield code="a">b</subfield>$1<subfield code="g">bf</subfield>', $old);
$t->cleanup();
$t->import($old);
$t->same('map', $t->row('-OLD')['specific_material'] ?? null, 'an older file is read from 245 *m');
$t->finish();
