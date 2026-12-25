<?php
declare(strict_types=1);

/**
 * Archives: what somebody else writes in an authority while the import is
 * completing it stays. A second process completes the record while this one
 * holds the row with an unsaved change, then saves it.
 *
 * Run: php tests/archives-import-authority-race.unit.php
 */

/** @var ArchivesRoundtrip $t */
$t = require __DIR__ . '/helpers/archives-roundtrip.php';

if (($argv[1] ?? '') === 'complete') {
    echo "ready\n";
    fgets(STDIN);
    $t->call('completeImportedAuthority', (int) $argv[2], ['type' => 'person', 'authorised_form' => $argv[3], 'history' => 'Dal file', 'places' => 'Dal file']);
    exit(0);
}

$name = "Rossi {$t->tag}";
$id = $t->insert('authority_records', ['type' => 'person', 'authorised_form' => $name]);
$process = proc_open([PHP_BINARY, __FILE__, 'complete', (string) $id, $name], [['pipe', 'r'], ['pipe', 'w'], STDERR], $pipes);
fgets($pipes[1]); // connected, and past the check of the schema
$t->db->begin_transaction();
$t->db->query("UPDATE authority_records SET history = 'Del redattore' WHERE id = {$id}");
fwrite($pipes[0], "go\n");

// Until the other process is waiting for the row.
$own = $t->db->thread_id;
$schema = $t->db->query('SELECT DATABASE()')->fetch_row()[0];
$waiting = false;
for ($i = 0; $i < 200 && !$waiting && proc_get_status($process)['running']; $i++) {
    usleep(50000);
    foreach ($t->db->query('SHOW FULL PROCESSLIST') as $row) {
        $waiting = $waiting || ((int) $row['Id'] !== $own && $row['db'] === $schema
            && str_contains((string) $row['Info'], 'authority_records'));
    }
}
$t->check($waiting, 'the other process waits for the row');
$t->db->commit();
$t->same(0, proc_close($process), 'and then ends');
$t->same('Del redattore', $t->authority($name)['history'], 'the text just saved is kept');
$t->same('Dal file', $t->authority($name)['places'], 'the field still empty is filled');
$t->finish();
