<?php
declare(strict_types=1);

/**
 * Archives: the import page says of each record what happened to that record,
 * also when two of them share the name or the reference code.
 *
 * Run: php tests/archives-import-row-status.unit.php
 */

/** @var ArchivesRoundtrip $t */
$t = require __DIR__ . '/helpers/archives-roundtrip.php';

$name = "Rossi {$t->tag}";
$t->insert('authority_records', ['type' => 'person', 'authorised_form' => $name]);
$authority = static fn(string $dates): string => '<record type="Authority"><datafield tag="100" ind1=" " ind2=" ">'
    . "<subfield code=\"a\">{$name}</subfield><subfield code=\"d\">{$dates}</subfield></datafield></record>";
$unit = static fn(string $title): string => '<record type="Bibliographic">'
    . "<datafield tag=\"001\" ind1=\" \" ind2=\" \"><subfield code=\"a\">{$t->tag}-1</subfield></datafield>"
    . '<datafield tag="008" ind1=" " ind2=" "><subfield code="c">a</subfield></datafield>'
    . "<datafield tag=\"245\" ind1=\" \" ind2=\" \"><subfield code=\"a\">{$title}</subfield></datafield></record>";
$page = preg_replace('/\s+/u', ' ', $t->import(ArchivesRoundtrip::collection(
    $authority('1900-1980') . $authority('1950-2020') . $unit('Prima') . $unit('Seconda')
)));
$t->same('1900-1980', $t->authority($name)['dates_of_existence'] ?? null, 'the first one completes the name on file');
$t->check(str_contains($page, "{$name} 1900-1980 aggiornato"), 'and is shown as updated');
$t->check(str_contains($page, "{$name} 1950-2020 duplicato (saltato)"), 'the namesake is shown as left out');
$t->check(str_contains($page, 'Prima inserito'), 'the first record of a unit is shown as inserted');
$t->check(str_contains($page, 'Seconda aggiornato'), 'the second one as updated');
$t->finish();
