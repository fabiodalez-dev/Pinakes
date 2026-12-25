<?php
declare(strict_types=1);

/**
 * Archives: a title keeps its final punctuation through export and import.
 * Only the ISBD separators of other catalogues' records are removed.
 *
 * Run: php tests/archives-import-title-punctuation.unit.php
 */

/** @var ArchivesRoundtrip $t */
$t = require __DIR__ . '/helpers/archives-roundtrip.php';

$titles = ['Carte varie, ecc.', 'Lettere A/', 'Atti e memorie:', 'Verbali;'];
$ids = [];
foreach ($titles as $i => $title) {
    $ids[] = $t->unit("-{$i}", ['constructed_title' => $title]);
}
$xml = $t->export($ids);
$t->cleanup();
$t->import($xml);
foreach ($titles as $i => $title) {
    $t->same($title, $t->row("-{$i}")['constructed_title'] ?? null, "'{$title}' is unchanged");
}

foreach (['Papers,' => 'Papers', 'Papers /' => 'Papers', 'Papers :' => 'Papers', 'Letters, etc.' => 'Letters, etc.'] as $in => $out) {
    $t->import(ArchivesRoundtrip::collection(
        '<record><leader>00000npcaa2200000 i 4500</leader><controlfield tag="001">' . $t->tag . '-X</controlfield>'
        . '<datafield tag="245" ind1="0" ind2="0"><subfield code="a">' . $in . '</subfield></datafield></record>'
    ));
    $t->same($out, $t->row('-X')['constructed_title'] ?? null, "another catalogue's '{$in}' becomes '{$out}'");
}
$t->finish();
