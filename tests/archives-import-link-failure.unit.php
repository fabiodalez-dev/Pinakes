<?php
declare(strict_types=1);

/**
 * Archives: a name that cannot be linked fails its record, so the transaction
 * around it takes the unit back; a link already there is not a failure.
 *
 * Run: php tests/archives-import-link-failure.unit.php
 */

/** @var ArchivesRoundtrip $t */
$t = require __DIR__ . '/helpers/archives-roundtrip.php';

$link = [['type' => 'person', 'authorised_form' => "Rossi {$t->tag}", 'dates_of_existence' => null, 'role' => 'creator']];
$unit = $t->unit('-1');
$t->call('linkImportedAuthorities', $unit, $link);
$t->call('linkImportedAuthorities', $unit, $link);
$t->same(["creator|person|Rossi {$t->tag}"], $t->links('-1'), 'linking twice leaves one link');

$t->db->query("DELETE FROM archival_units WHERE id = {$unit}");
$thrown = false;
try {
    $t->call('linkImportedAuthorities', $unit, $link); // the foreign key refuses it
} catch (Throwable) {
    $thrown = true;
}
$t->check($thrown, 'a link the database refuses reaches the caller');
$t->finish();
