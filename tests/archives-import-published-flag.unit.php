<?php
declare(strict_types=1);

/**
 * Archives: a unit kept off the site stays off the site after an export and
 * an import. The `published` column defaults to 1, so a file that does not say
 * "unpublished" makes the copy public.
 *
 * Run: php tests/archives-import-published-flag.unit.php
 */

/** @var ArchivesRoundtrip $t */
$t = require __DIR__ . '/helpers/archives-roundtrip.php';

foreach (['' => 'MARC21', 'danmarc2' => 'danMARC2'] as $format => $label) {
    $hidden = $t->unit("-H{$format}", ['published' => 0]);
    $public = $t->unit("-P{$format}", ['published' => 1]);
    $xml = $t->export([$hidden, $public], $format);
    $t->cleanup();

    $t->import($xml);
    $t->same(0, (int) ($t->row("-H{$format}")['published'] ?? -1), "{$label}: an unpublished unit is imported unpublished");
    $t->same(1, (int) ($t->row("-P{$format}")['published'] ?? -1), "{$label}: a published unit is imported published");

    // A file with nothing to say about visibility does not change the unit.
    $t->db->query("UPDATE archival_units SET published = 0 WHERE reference_code = '{$t->tag}-P{$format}'");
    $t->import($xml);
    $t->same(0, (int) ($t->row("-P{$format}")['published'] ?? -1), "{$label}: a re-import does not publish a unit withdrawn since");
}

// Somebody else's local 990 is not the flag.
$t->import(ArchivesRoundtrip::collection(
    '<record><leader>00000npcaa2200000 i 4500</leader><controlfield tag="001">' . $t->tag . '-X</controlfield>'
    . '<datafield tag="245" ind1="0" ind2="0"><subfield code="a">Papers</subfield></datafield>'
    . '<datafield tag="990" ind1=" " ind2=" "><subfield code="a">unpublished</subfield></datafield></record>'
));
$t->same(1, (int) ($t->row('-X')['published'] ?? -1), 'a foreign 990 without the source code is ignored');
$t->finish();
