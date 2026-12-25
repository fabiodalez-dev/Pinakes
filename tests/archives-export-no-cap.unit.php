<?php
declare(strict_types=1);

/**
 * Archives: the MARCXML and EAD3 bulk exports hold every live unit, not the
 * first thousand.
 *
 * Run: php tests/archives-export-no-cap.unit.php
 */

/** @var ArchivesRoundtrip $t */
$t = require __DIR__ . '/helpers/archives-roundtrip.php';

$values = [];
for ($i = 0; $i < 1101; $i++) {
    $values[] = sprintf("('%s-%04d', 'item', 'Documento %d')", $t->tag, $i, $i);
}
$t->db->query('INSERT INTO archival_units (reference_code, level, constructed_title) VALUES ' . implode(',', $values));
$t->db->query("UPDATE archival_units SET deleted_at = NOW() WHERE reference_code = '{$t->tag}-1100'");

$request = (new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest('GET', '/');
$live = (int) $t->db->query('SELECT COUNT(*) FROM archival_units WHERE deleted_at IS NULL')->fetch_row()[0];
foreach ([
    'MARCXML' => ['exportCollectionAction', '#<controlfield tag="001">(.*?)<#'],
    'EAD3'    => ['exportEad3CollectionAction', '#<recordid>(.*?)<#'],
] as $label => [$method, $pattern]) {
    $xml = (string) $t->plugin->{$method}($request, new \Slim\Psr7\Response())->getBody();
    preg_match_all($pattern, $xml, $m);
    $mine = array_values(array_filter($m[1], static fn(string $ref): bool => str_starts_with($ref, $t->tag)));
    $t->same($live, count($m[1]), "{$label}: every live unit is in the file");
    $t->same(1100, count(array_unique($mine)), "{$label}: none is missing or repeated");
    $sorted = $mine;
    sort($sorted);
    $t->same($sorted, $mine, "{$label}: in reference code order");
    $t->check((new DOMDocument())->loadXML($xml), "{$label}: the document is well formed");
}
$t->finish();
