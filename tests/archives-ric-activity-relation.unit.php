<?php
declare(strict_types=1);

/**
 * Archives RiC-O: the relation between a unit and an activity has one @id, so
 * the unit document and the activity document must describe the same thing:
 * same source, same target, same predicate.
 *
 * Run: php tests/archives-ric-activity-relation.unit.php
 */

require dirname(__DIR__) . '/vendor/autoload.php';
require_once dirname(__DIR__) . '/storage/plugins/archives/RicJsonLdBuilder.php';

$builder = new \App\Plugins\Archives\RicJsonLdBuilder('https://example.test');
$link = ['ric_predicate' => 'ric:resultsOrResultedFrom'];
$unitDoc = $builder->buildUnit(['id' => 100, 'level' => 'fonds', 'constructed_title' => 'Fondo'], [], [], [$link + ['activity_id' => 10, 'title' => 'Censimento']]);
$activityDoc = $builder->buildActivity(['id' => 10, 'title' => 'Censimento', 'activity_type' => 'function'], [$link + ['unit_id' => 100, 'level' => 'fonds', 'constructed_title' => 'Fondo']]);

$triple = static function (array $doc): array {
    $relation = $doc['ric:isOrWasRelatedTo'][0];
    return [$relation['@id'], $relation['ric:relationHasSource']['@id'], $relation['ric:relationType'], $relation['ric:relationHasTarget']['@id']];
};
$expected = ['https://example.test/archives/unit-activity-relations/100-10-ric-resultsorresultedfrom', 'https://example.test/archives/100', 'ric:resultsOrResultedFrom', 'https://example.test/archives/activities/10'];
$failed = 0;
foreach (['unit' => $unitDoc, 'activity' => $activityDoc] as $label => $doc) {
    $ok = $triple($doc) === $expected;
    $failed += $ok ? 0 : 1;
    echo ($ok ? '  OK   ' : '  FAIL ') . "the {$label} document says: the unit resulted from the activity\n";
}
$ok = ($activityDoc['ric:isOrWasRelatedTo'][0]['ric:relationHasSource']['rdfs:label'] ?? null) === 'Fondo';
$failed += $ok ? 0 : 1;
echo ($ok ? '  OK   ' : '  FAIL ') . "the activity document still names the unit\n";
echo "\nFailed: {$failed}\n";
exit($failed === 0 ? 0 : 1);
