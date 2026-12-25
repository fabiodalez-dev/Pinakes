<?php
declare(strict_types=1);

/**
 * Archives: strict XSD mode accepts every file the plugin writes, and still
 * refuses a file that is wrong.
 *
 * Run: php tests/archives-import-strict-own-files.unit.php
 */

/** @var ArchivesRoundtrip $t */
$t = require __DIR__ . '/helpers/archives-roundtrip.php';

$id = $t->unit('-D');
$name = "Rossi {$t->tag}";
$authorityId = $t->insert('authority_records', ['type' => 'person', 'authorised_form' => $name, 'history' => 'Storia']);
$request = (new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest('GET', '/');
$danmarc = $t->export([$id], 'danmarc2');
$authority = (string) $t->plugin->exportAuthorityAction($request, new \Slim\Psr7\Response(), $authorityId)->getBody();
$t->cleanup();

$t->import($danmarc, true);
$t->check($t->row('-D') !== null, 'strict mode imports the danMARC2 export');
$t->import($authority, true);
$t->same('Storia', $t->authority($name)['history'] ?? null, 'strict mode imports the authority export');

// The authority export is a MARC21 authority record by itself.
$doc = new DOMDocument();
$doc->loadXML($authority);
libxml_use_internal_errors(true);
$t->check($doc->schemaValidate(dirname(__DIR__) . '/storage/plugins/archives/schemas/MARC21slim.xsd'), 'the authority export validates against MARC21slim.xsd');

// An authority file written before the fix: 001 as a datafield, no leader.
$t->cleanup();
$t->import(ArchivesRoundtrip::collection('<record type="Authority">'
    . '<datafield tag="001" ind1=" " ind2=" "><subfield code="a">authority_1</subfield></datafield>'
    . '<datafield tag="100" ind1=" " ind2=" "><subfield code="a">' . $name . '</subfield></datafield></record>'), true);
$t->check($t->authority($name) !== null, 'strict mode imports an older authority export');

// Still strict.
$t->cleanup();
$bad = preg_replace('#<datafield tag="245" ind1=" "#', '<datafield tag="245" ind1="XX"', $danmarc);
$page = $t->import($bad, true);
$t->check($t->row('-D') === null && str_contains($page, 'Errori XSD'), 'a danMARC2 record with a bad indicator is refused');
$noLeader = '<record><controlfield tag="001">' . $t->tag . '-N</controlfield>'
    . '<datafield tag="245" ind1="0" ind2="0"><subfield code="a">Titolo</subfield></datafield>'
    . '<datafield tag="351" ind1=" " ind2=" "><subfield code="c">Fonds</subfield></datafield></record>';
$t->import(ArchivesRoundtrip::collection($noLeader), true);
$t->same(null, $t->row('-N'), 'a MARC21 record without its leader is refused');
$t->finish();
