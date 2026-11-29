<?php
declare(strict_types=1);

/**
 * Run the REAL migrate_0.9.7-beta.2.sql, twice, the way the Updater does
 * (comment lines dropped, split on ';'), against a sandbox database whose
 * calendario_chiusure is the table of 0.9.6 and 0.9.7-beta.1 (the two
 * releases an install upgrades from), with rows in it.
 *
 * The migration adds calendario_chiusure.eccezioni_annuali: the years a
 * yearly closure skips, written by the calendar import (ICS) when a file
 * moves or cancels one occurrence of a recurring event.
 *
 *   A. The old table is schema.sql minus exactly that column, so "old +
 *      migration" and a fresh install can be compared.
 *   B. Before the migration the application sees the column as missing.
 *   C. After it the upgraded table has the columns of a fresh install, in the
 *      same order, and the rows that were there are untouched (NULL = no
 *      exception year).
 *   D. A second run changes nothing.
 *   E. The file name is one the Updater runs: on the upgrade from 0.9.6, on
 *      the upgrade from 0.9.7-beta.1, and on the upgrade to the release in
 *      version.json.
 *
 * Needs a user allowed to create the sandbox database (E2E_MIG_DB, default
 * "<DB_NAME>_migtest_calexc"). Run: php tests/migration-0.9.7-beta.2.unit.php
 */

use App\Support\LibraryCalendar;

require dirname(__DIR__) . '/vendor/autoload.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$root = dirname(__DIR__);
$env = Dotenv\Dotenv::parse((string) file_get_contents($root . '/.env'));
$socket = getenv('E2E_DB_SOCKET') ?: ($env['DB_SOCKET'] ?? null);
$sandbox = getenv('E2E_MIG_DB') ?: preg_replace('/^fabiodal_biblioteca_/', 'fabiodal_', (string) $env['DB_NAME']) . '_migtest_calexc';
if (preg_match('/^[A-Za-z0-9_]+$/', $sandbox) !== 1) {
    fwrite(STDERR, "invalid sandbox name\n");
    exit(1);
}

$checks = 0;
$check = static function (bool $ok, string $label) use (&$checks): void {
    if (!$ok) {
        throw new RuntimeException('FAIL ' . $label);
    }
    $checks++;
    echo "OK {$label}\n";
};

$migrationVersion = '0.9.7-beta.2';
$migration = (string) file_get_contents($root . "/installer/database/migrations/migrate_{$migrationVersion}.sql");
if ($migration === '') {
    fwrite(STDERR, "migrate_{$migrationVersion}.sql not found\n");
    exit(1);
}

// The table as 0.9.6 and 0.9.7-beta.1 shipped it (their schema.sql, verbatim).
$oldTable = <<<'SQL'
CREATE TABLE `calendario_chiusure` (
  `id` int NOT NULL AUTO_INCREMENT,
  `data_inizio` date NOT NULL,
  `data_fine` date NOT NULL,
  `descrizione` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `ricorrente_annuale` tinyint(1) NOT NULL DEFAULT '0',
  `sede_id` int DEFAULT NULL,
  `regola_festivita` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `attiva` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_calendario_chiusure_range` (`data_inizio`,`data_fine`),
  KEY `idx_calendario_chiusure_sede` (`sede_id`),
  KEY `idx_calendario_chiusure_regola` (`regola_festivita`),
  CONSTRAINT `fk_calendario_chiusure_sede` FOREIGN KEY (`sede_id`) REFERENCES `sedi` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=1 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
SQL;

$schema = (string) file_get_contents($root . '/installer/database/schema.sql');
$tableOf = static function (string $name) use ($schema): string {
    if (preg_match('/CREATE TABLE `' . $name . '` \(.*?\) ENGINE=InnoDB[^;]*;/s', $schema, $m) !== 1) {
        fwrite(STDERR, "{$name} not found in schema.sql\n");
        exit(1);
    }
    return $m[0];
};
$freshTable = $tableOf('calendario_chiusure');
$sedi = $tableOf('sedi');

$host = $env['DB_HOST'] ?? 'localhost';
$port = (int) ($env['DB_PORT'] ?? 3306);
$admin = new mysqli($host, $env['DB_USER'], $env['DB_PASS'] ?? '', '', $port, $socket);

/** Execute SQL the way the Updater does. */
$run = static function (mysqli $db, string $sql): void {
    $sql = implode("\n", array_filter(explode("\n", $sql), static fn (string $l): bool => !str_starts_with(trim($l), '--')));
    foreach (explode(';', $sql) as $statement) {
        if (trim($statement) !== '') {
            $result = $db->query($statement);
            if ($result instanceof mysqli_result) {
                $result->free();
            }
        }
    }
};
/** @return list<array<string, ?string>> the columns of a table, in order, as the server describes them */
$columns = static function (mysqli $db, string $table): array {
    $stmt = $db->prepare('SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, COLLATION_NAME, EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION');
    $stmt->bind_param('s', $table);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
};

$exit = 1;
try {
    // ── A. Old table = fresh table minus the new column ──────────────────────
    $withoutColumn = preg_replace('/^\s*`eccezioni_annuali` [^\n]*\n/m', '', $freshTable);
    $check($withoutColumn === $oldTable, 'schema.sql minus eccezioni_annuali is the table 0.9.6 and 0.9.7-beta.1 shipped');
    $check(substr_count($freshTable, "\n") - substr_count($oldTable, "\n") === 1, 'the fresh table has exactly one more line');

    $admin->query("DROP DATABASE IF EXISTS `{$sandbox}`");
    $admin->query("CREATE DATABASE `{$sandbox}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $db = new mysqli($host, $env['DB_USER'], $env['DB_PASS'] ?? '', $sandbox, $port, $socket);
    $db->set_charset('utf8mb4');
    $db->query($sedi);
    $db->query($oldTable);
    // The fresh-install table, under another name, to compare columns with.
    $db->query(str_replace(
        ['`calendario_chiusure`', '`fk_calendario_chiusure_sede`'],
        ['`calendario_chiusure_fresh`', '`fk_calendario_chiusure_fresh_sede`'],
        $freshTable
    ));

    $db->query("INSERT INTO sedi (nome) VALUES ('Succursale')");
    $sede = (int) $db->insert_id;
    $db->query("INSERT INTO calendario_chiusure (data_inizio, data_fine, descrizione, ricorrente_annuale) VALUES ('2026-08-15', '2026-08-15', 'Ferragosto', 1)");
    $db->query("INSERT INTO calendario_chiusure (data_inizio, data_fine, descrizione, sede_id, regola_festivita, attiva) VALUES ('2026-12-24', '2026-12-26', 'Natale', {$sede}, 'it:natale', 0)");
    $before = $db->query('SELECT id, data_inizio, data_fine, descrizione, ricorrente_annuale, sede_id, regola_festivita, attiva, created_at FROM calendario_chiusure ORDER BY id')->fetch_all(MYSQLI_ASSOC);
    $check(count($before) === 2, 'the old table holds two closures');

    // ── B. Before the migration ──────────────────────────────────────────────
    $check(LibraryCalendar::hasAnnualExceptionsColumn($db) === false, 'before the migration the application sees no eccezioni_annuali column');
    $check($columns($db, 'calendario_chiusure') !== $columns($db, 'calendario_chiusure_fresh'), 'the old table differs from a fresh install');

    // ── C. The migration ─────────────────────────────────────────────────────
    $run($db, $migration);
    $check(LibraryCalendar::hasAnnualExceptionsColumn($db) === true, 'after the migration the application sees the column');
    $upgraded = $columns($db, 'calendario_chiusure');
    $check($upgraded === $columns($db, 'calendario_chiusure_fresh'), 'the upgraded table has the columns of a fresh install, in the same order');
    $names = array_column($upgraded, 'COLUMN_NAME');
    $position = array_search('eccezioni_annuali', $names, true);
    $check($position !== false && $names[$position - 1] === 'ricorrente_annuale', 'eccezioni_annuali follows ricorrente_annuale');
    $column = $upgraded[(int) $position];
    $check($column['COLUMN_TYPE'] === 'text' && $column['IS_NULLABLE'] === 'YES' && $column['COLLATION_NAME'] === 'utf8mb4_unicode_ci', 'it is a nullable utf8mb4_unicode_ci text');
    $after = $db->query('SELECT id, data_inizio, data_fine, descrizione, ricorrente_annuale, sede_id, regola_festivita, attiva, created_at FROM calendario_chiusure ORDER BY id')->fetch_all(MYSQLI_ASSOC);
    $check($after === $before, 'the closures that were there are unchanged');
    $check((int) $db->query('SELECT COUNT(*) FROM calendario_chiusure WHERE eccezioni_annuali IS NOT NULL')->fetch_row()[0] === 0, 'they have no exception year (NULL)');

    // What the import writes, read back the way the calendar reads it.
    $db->query("UPDATE calendario_chiusure SET eccezioni_annuali = '[2027,2031]' WHERE descrizione = 'Ferragosto'");
    $stored = $db->query("SELECT eccezioni_annuali FROM calendario_chiusure WHERE descrizione = 'Ferragosto'")->fetch_row()[0];
    $check(json_decode((string) $stored, true) === [2027, 2031], 'a list of years is stored and read back');

    // ── D. Idempotency ───────────────────────────────────────────────────────
    $run($db, $migration);
    $check($columns($db, 'calendario_chiusure') === $upgraded, 'a second run leaves the columns as they are');
    $check((int) $db->query('SELECT COUNT(*) FROM calendario_chiusure')->fetch_row()[0] === 2, 'and keeps the rows');
    $check($db->query("SELECT eccezioni_annuali FROM calendario_chiusure WHERE descrizione = 'Ferragosto'")->fetch_row()[0] === $stored, 'and the exception years already stored');

    // ── E. The Updater runs this file ────────────────────────────────────────
    // Updater: a migration runs when from < its version <= to.
    $runsOn = static fn (string $from, string $to): bool => version_compare($migrationVersion, $from, '>') && version_compare($migrationVersion, $to, '<=');
    $version = (string) json_decode((string) file_get_contents($root . '/version.json'), true)['version'];
    $check(version_compare($migrationVersion, $version, '<='), "the release in version.json ({$version}) includes the migration");
    $check($runsOn('0.9.6', $version), 'it runs on the upgrade from 0.9.6');
    $check($runsOn('0.9.7-beta.1', $version), 'it runs on the upgrade from 0.9.7-beta.1');
    $check($runsOn('0.9.6', '0.9.7'), 'it still runs on the upgrade from 0.9.6 to the stable 0.9.7');
    $check(!$runsOn($migrationVersion, '0.9.7'), 'it does not run again on an install already at 0.9.7-beta.2');

    $db->close();
    echo "SUCCESS {$checks} migration checks\n";
    $exit = 0;
} catch (\Throwable $e) {
    echo $e->getMessage() . "\n";
} finally {
    $admin->query("DROP DATABASE IF EXISTS `{$sandbox}`");
}
exit($exit);
