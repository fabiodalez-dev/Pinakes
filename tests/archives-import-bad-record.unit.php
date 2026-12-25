<?php
declare(strict_types=1);

/**
 * Archives: a record the database refuses is reported and left out; the
 * records around it are imported, and nothing of the refused one stays.
 *
 * Run: php tests/archives-import-bad-record.unit.php
 */

/** @var ArchivesRoundtrip $t */
$t = require __DIR__ . '/helpers/archives-roundtrip.php';

$record = static fn(string $suffix, string $year, string $extent = '1 busta'): string => '<record type="Bibliographic">'
    . '<datafield tag="001" ind1=" " ind2=" "><subfield code="a">' . $t->tag . $suffix . '</subfield></datafield>'
    . '<datafield tag="008" ind1=" " ind2=" "><subfield code="a">' . $year . '</subfield><subfield code="c">a</subfield></datafield>'
    . '<datafield tag="245" ind1=" " ind2=" "><subfield code="a">Titolo ' . $suffix . '</subfield></datafield>'
    . '<datafield tag="300" ind1=" " ind2=" "><subfield code="a">' . $extent . '</subfield></datafield></record>';
$xml = ArchivesRoundtrip::collection($record('-1', '1900') . $record('-2', '19500101') . $record('-3', '1910', str_repeat('x', 600)) . $record('-4', '1920'));
$import = static function (bool $dryRun) use ($t, $xml): string {
    try {
        return $t->import($xml, false, $dryRun);
    } catch (Throwable $e) {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        return 'THROWN ' . $e->getMessage();
    }
};

$page = $import(true);
$t->check(str_contains($page, "{$t->tag}-2: Anno fuori intervallo"), 'the dry run already names the record with the bad year');
$t->same(null, $t->row('-1'), 'the dry run writes nothing');

$page = $import(false);
$t->check(!str_starts_with($page, 'THROWN'), 'the import ends with its report' . (str_starts_with($page, 'THROWN') ? ": {$page}" : ''));
$t->check($t->row('-1') !== null && $t->row('-4') !== null, 'the records before and after are imported');
$t->check($t->row('-2') === null && $t->row('-3') === null, 'the refused records are not');
$t->check(str_contains($page, "{$t->tag}-2: Anno fuori intervallo"), 'the year out of range is reported with its record');
$t->check(str_contains($page, "Failed to upsert: {$t->tag}-3"), 'so is the value too long for its column');

// All or nothing for one record: the unit goes when its names cannot be read.
$t->cleanup();
$page = '';
try {
    $page = $t->import(ArchivesRoundtrip::collection(
        '<record><leader>00000npcaa2200000 i 4500</leader><controlfield tag="001">' . $t->tag . '-N</controlfield>'
        . '<datafield tag="245" ind1="0" ind2="0"><subfield code="a">Titolo</subfield></datafield>'
        . '<datafield tag="700" ind1="1" ind2=" "><subfield code="a">' . $t->tag . str_repeat('n', 600) . '</subfield></datafield></record>'
        . '<record type="Authority"><datafield tag="100" ind1=" " ind2=" "><subfield code="a">' . $t->tag . str_repeat('a', 600) . '</subfield></datafield></record>'
        . '<record type="Authority"><datafield tag="100" ind1=" " ind2=" "><subfield code="a">Buono ' . $t->tag . '</subfield></datafield></record>'
    ));
} catch (Throwable) {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
}
$t->same(null, $t->row('-N'), 'a unit whose name cannot be stored leaves nothing behind');
$t->check(str_contains($page, "Failed to upsert: {$t->tag}-N"), 'and is reported');
$t->check($t->authority("Buono {$t->tag}") !== null, 'a bad authority does not stop the next one');
$t->finish();
