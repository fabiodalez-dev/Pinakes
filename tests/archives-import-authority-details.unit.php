<?php
declare(strict_types=1);

/**
 * Archives: the full description of an authority is imported even when the
 * name already exists as the bare record a linked unit created, and never
 * replaces what is already written.
 *
 * Run: php tests/archives-import-authority-details.unit.php
 */

/** @var ArchivesRoundtrip $t */
$t = require __DIR__ . '/helpers/archives-roundtrip.php';

$name = "Rossi, Mario {$t->tag}";
$unit = '<record><leader>00000npcaa2200000 i 4500</leader><controlfield tag="001">' . $t->tag . '-U</controlfield>'
    . '<datafield tag="100" ind1="1" ind2=" "><subfield code="a">' . $name . '</subfield></datafield>'
    . '<datafield tag="245" ind1="1" ind2="0"><subfield code="a">Carte</subfield></datafield></record>';
$authority = static fn(string $dates, string $history): string => '<record type="Authority">'
    . '<datafield tag="100" ind1="1" ind2=" "><subfield code="a">' . $name . '</subfield><subfield code="d">' . $dates . '</subfield></datafield>'
    . '<datafield tag="372" ind1=" " ind2=" "><subfield code="a">Archivista</subfield></datafield>'
    . '<datafield tag="678" ind1=" " ind2=" "><subfield code="a">' . $history . '</subfield></datafield></record>';
$count = static fn(): int => (int) $t->db->query("SELECT COUNT(*) FROM authority_records WHERE authorised_form = '{$name}'")->fetch_row()[0];

$t->import(ArchivesRoundtrip::collection($unit . $authority('1880-1950', 'Sindacalista.')));
$t->same('Sindacalista.', $t->authority($name)['history'] ?? null, 'same file: the history is imported');
$t->same(1, $count(), 'same file: one authority');
$t->same(["creator|person|{$name}"], $t->links('-U'), 'same file: the unit is linked to it');

$t->cleanup();
$t->import(ArchivesRoundtrip::collection($unit));
$page = $t->import(ArchivesRoundtrip::collection($authority('1880-1950', 'Sindacalista.')));
$row = $t->authority($name) ?? [];
$t->same(['1880-1950', 'Archivista', 'Sindacalista.'], [$row['dates_of_existence'] ?? null, $row['functions'] ?? null, $row['history'] ?? null], 'a later file completes the bare record');
$t->same(1, $count(), 'a later file: one authority');
$t->check(str_contains($page, 'Authority completati'), 'the completed authority is reported');

$t->db->query("UPDATE authority_records SET history = 'Testo curato', functions = NULL WHERE authorised_form = '{$name}'");
$t->import(ArchivesRoundtrip::collection($authority('1880-1950', 'Sindacalista.')));
$row = $t->authority($name) ?? [];
$t->same(['Testo curato', 'Archivista'], [$row['history'] ?? null, $row['functions'] ?? null], 'what is written is kept, what is empty is filled');

$t->db->query("UPDATE authority_records SET functions = NULL WHERE authorised_form = '{$name}'");
$t->import(ArchivesRoundtrip::collection($authority('1920-1999', 'Un omonimo.')));
$t->same(null, ($t->authority($name) ?? ['functions' => ''])['functions'], 'other dates of existence: a namesake does not fill the record');

// 400 and 678 each carry two fields: read back, the text of one is not copied into the other.
$t->cleanup();
$id = $t->insert('authority_records', ['type' => 'person', 'authorised_form' => $name, 'other_forms' => 'Il Rosso', 'general_context' => 'Il biennio rosso.']);
$xw = new XMLWriter();
$xw->openMemory();
$t->call('writeAuthorityMarcRecord', $xw, $t->authority($name));
$t->import(ArchivesRoundtrip::collection($xw->outputMemory()));
$row = $t->authority($name) ?? [];
$t->same([null, 'Il Rosso', null, 'Il biennio rosso.'], [$row['parallel_forms'], $row['other_forms'], $row['history'], $row['general_context']], 'its own export changes nothing');
$t->finish();
