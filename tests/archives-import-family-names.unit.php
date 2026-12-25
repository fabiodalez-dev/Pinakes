<?php
declare(strict_types=1);

/**
 * Archives: a family stays a family through the authority export and the
 * danMARC2 export, and its RiC type follows.
 *
 * Run: php tests/archives-import-family-names.unit.php
 */

/** @var ArchivesRoundtrip $t */
$t = require __DIR__ . '/helpers/archives-roundtrip.php';

$exportAuthority = static function (int $id) use ($t): string {
    $request = (new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest('GET', '/');
    return (string) $t->plugin->exportAuthorityAction($request, new \Slim\Psr7\Response(), $id)->getBody();
};

foreach (['family' => 'Family', 'corporate' => 'CorporateBody', 'person' => 'Person'] as $type => $ricType) {
    $name = "Bianchi {$type} {$t->tag}";
    $xml = $exportAuthority($t->insert('authority_records', ['type' => $type, 'authorised_form' => $name]));
    $t->cleanup();
    $t->import($xml);
    $t->same($type, $t->authority($name)['type'] ?? null, "authority file: {$type} stays {$type}");
    $t->same($ricType, $t->authority($name)['ric_type'] ?? null, "authority file: {$type} has RiC type {$ricType}");
}

$t->cleanup();
$unit = $t->unit('-D');
$family = $t->insert('authority_records', ['type' => 'family', 'authorised_form' => "Famiglia Bianchi {$t->tag}"]);
$t->insert('archival_unit_authority', ['archival_unit_id' => $unit, 'authority_id' => $family, 'role' => 'creator']);
$xml = $t->export([$unit], 'danmarc2');
$t->cleanup();
$t->import($xml);
$t->same(["creator|family|Famiglia Bianchi {$t->tag}"], $t->links('-D'), 'danMARC2: a family creator is linked as a family');
$t->finish();
