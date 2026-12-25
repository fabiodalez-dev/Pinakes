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
$t->cleanup();
$t->import($xml);
foreach (ArchivesPlugin::SPECIFIC_MATERIALS as $material => $label) {
    $t->same($material, $t->row("-{$material}")['specific_material'] ?? null, "{$material} stays {$material}");
    // The code in the label is the one the file must carry ("Map / cartographic (hk)").
    if (preg_match('/\((\w{2})\)$/', $label, $m) === 1) {
        $t->check(
            preg_match('#<subfield code="a">' . $t->tag . '-' . $material . '<#', $xml) === 1
            && preg_match('#<subfield code="g">' . $m[1] . '</subfield>#', $xml) === 1,
            "{$material} is written as {$m[1]}"
        );
    }
}

// Files written before the fix: 009 *g bf, with the material only in 245 *m.
$old = $t->export([$t->unit('-OLD', ['level' => 'item', 'specific_material' => 'map'])], 'danmarc2');
$old = preg_replace('#<subfield code="a">.</subfield>(\s*)<subfield code="g">\w\w</subfield>#', '<subfield code="a">b</subfield>$1<subfield code="g">bf</subfield>', $old);
$t->cleanup();
$t->import($old);
$t->same('map', $t->row('-OLD')['specific_material'] ?? null, 'an older file is read from 245 *m');
$t->finish();
