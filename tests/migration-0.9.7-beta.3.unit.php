<?php
declare(strict_types=1);

/**
 * Run the REAL migrate_0.9.7-beta.3.sql, twice, the way the Updater does
 * (comment lines dropped, split with Updater::splitSqlStatements()), against a
 * sandbox built from schema.sql and seeded with the state an installation of
 * 0.9.6 or 0.9.7-beta.2 can be in.
 *
 * The migration is data only (flows review 0.9.7):
 *   A. Accounts: an account that is not active loses its signed-in devices;
 *      a deleted account ("[ELIMINATO IL ...]" in its notes) loses its
 *      pending password-reset link; an active account keeps both.
 *   B. Catalogue: a sub-genre equal to the book's genre is cleared; a real
 *      sub-genre is kept.
 *   C. Platform: email.type is written from email.driver_mode where missing
 *      and never rewritten; the Italian default texts of a German install
 *      become German; the names the old installer stored with HTML entities
 *      are decoded.
 *   D. The schema is unchanged, and a second run changes no row.
 *   E. The file name is one the Updater runs: on the upgrade from 0.9.6 and
 *      from 0.9.7-beta.2 to the release in version.json, and on the stable
 *      0.9.7.
 *
 * The behaviour of each section is covered in depth by
 * tests/flows-d1-auth-migration.unit.php,
 * tests/flows-d3-migration-genre-equals-subgenre.unit.php and
 * tests/flows-d5-platform-migration.unit.php; this suite runs the whole file
 * through the Updater's own splitter.
 *
 * Run: php tests/migration-0.9.7-beta.3.unit.php
 */

use App\Support\Updater;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
require __DIR__ . '/helpers/hardening-sandbox-db.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$migrationVersion = '0.9.7-beta.3';
$migration = (string) @file_get_contents($root . "/installer/database/migrations/migrate_{$migrationVersion}.sql");
if ($migration === '') {
    fwrite(STDERR, "FAIL: migrate_{$migrationVersion}.sql not found in installer/database/migrations/\n");
    exit(1);
}

$checks = 0;
$failed = 0;
$check = static function (bool $ok, string $label, string $detail = '') use (&$checks, &$failed): void {
    $checks++;
    if (!$ok) {
        $failed++;
    }
    echo ($ok ? 'OK   ' : 'FAIL ') . $label . ($ok || $detail === '' ? '' : "  [{$detail}]") . "\n";
};

try {
    $sandbox = hardeningSandboxDb('mig097b3');
} catch (Throwable $e) {
    fwrite(STDERR, 'FAIL: sandbox database could not be created: ' . $e->getMessage() . "\n");
    exit(1);
}
if ($sandbox === null) {
    fwrite(STDERR, "FAIL: no database configured (E2E_DB_* or .env) — this suite is mandatory\n");
    exit(1);
}
$db = $sandbox['db'];

/** The statements exactly as Updater::runMigrations() builds them. */
$split = (new ReflectionClass(Updater::class))->getMethod('splitSqlStatements');
$updater = (new ReflectionClass(Updater::class))->newInstanceWithoutConstructor();
$lines = array_filter(explode("\n", $migration), static fn (string $l): bool => preg_match('/^\s*--/', $l) !== 1);
/** @var list<string> $statements */
$statements = $split->invoke($updater, implode("\n", $lines));
$migrate = static function () use ($db, $statements): void {
    foreach ($statements as $statement) {
        if (trim($statement) === '') {
            continue;
        }
        $result = $db->query($statement);
        if ($result instanceof mysqli_result) {
            $result->free();
        }
    }
};
$scalar = static function (string $sql) use ($db): ?string {
    $row = $db->query($sql)->fetch_row();
    return $row === null || $row[0] === null ? null : (string) $row[0];
};
$snapshot = static function () use ($db): string {
    $out = [];
    foreach (['utenti', 'user_sessions', 'libri', 'system_settings'] as $table) {
        $rows = $db->query("SELECT * FROM `{$table}` ORDER BY id")->fetch_all(MYSQLI_ASSOC);
        foreach ($rows as &$r) {
            unset($r['updated_at']);
        }
        $out[$table] = $rows;
    }
    return md5((string) json_encode($out));
};
$schemaOf = static function () use ($db): string {
    return md5((string) json_encode($db->query("SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME, ORDINAL_POSITION")->fetch_all(MYSQLI_NUM)));
};

$exit = 1;
try {
    $check(count($statements) > 10, 'the Updater splitter cuts the file into statements (' . count($statements) . ')');

    // ── Seed the old state ────────────────────────────────────────────────
    $active = hardeningSeedUser($db, 'active@mig.example.invalid', 'x', 'standard');
    $suspended = hardeningSeedUser($db, 'suspended@mig.example.invalid', 'x', 'standard');
    $deleted = hardeningSeedUser($db, 'deleted@mig.example.invalid', 'x', 'standard');
    $db->query("UPDATE utenti SET stato = 'attivo', token_reset_password = 'keep', data_token_reset = NOW() WHERE id = {$active}");
    $db->query("UPDATE utenti SET stato = 'sospeso' WHERE id = {$suspended}");
    $db->query("UPDATE utenti SET stato = 'sospeso', token_reset_password = 'drop', data_token_reset = NOW(), note_utente = '[ELIMINATO IL 2026-11-01]' WHERE id = {$deleted}");
    foreach ([$active, $suspended] as $uid) {
        $token = hash('sha256', 'session-' . $uid);
        $db->query("INSERT INTO user_sessions (utente_id, token_hash, expires_at, is_revoked) VALUES ({$uid}, '{$token}', DATE_ADD(NOW(), INTERVAL 30 DAY), 0)");
    }
    $db->query("INSERT INTO generi (nome) VALUES ('MigGenre')");
    $genre = (int) $db->insert_id;
    $db->query("INSERT INTO generi (nome, parent_id) VALUES ('MigSub', {$genre})");
    $sub = (int) $db->insert_id;
    $db->query("INSERT INTO libri (titolo, genere_id, sottogenere_id) VALUES ('MigSame', {$genre}, {$genre}), ('MigReal', {$genre}, {$sub})");
    $db->query('DELETE FROM system_settings');
    $db->query("INSERT INTO system_settings (category, setting_key, setting_value) VALUES
        ('app', 'locale', 'de_DE'),
        ('app', 'name', 'Biblioteca dell&#039;Orto'),
        ('email', 'from_name', 'A &amp; B'),
        ('email', 'driver_mode', 'smtp'),
        ('contacts', 'page_title', 'Contattaci')");
    $schemaBefore = $schemaOf();

    // ── Run ──────────────────────────────────────────────────────────────
    $migrate();

    echo "A. Accounts\n";
    $check($scalar("SELECT is_revoked FROM user_sessions WHERE utente_id = {$suspended}") === '1', 'A.1 a suspended account loses its signed-in devices');
    $check($scalar("SELECT is_revoked FROM user_sessions WHERE utente_id = {$active}") === '0', 'A.2 an active account keeps them');
    $check($scalar("SELECT token_reset_password FROM utenti WHERE id = {$deleted}") === null, 'A.3 a deleted account loses its pending reset link');
    $check($scalar("SELECT token_reset_password FROM utenti WHERE id = {$active}") === 'keep', 'A.4 an active account keeps its reset link');

    echo "B. Catalogue\n";
    $check($scalar("SELECT sottogenere_id FROM libri WHERE titolo = 'MigSame'") === null, 'B.1 a sub-genre equal to the genre is cleared');
    $check($scalar("SELECT sottogenere_id FROM libri WHERE titolo = 'MigReal'") === (string) $sub, 'B.2 a real sub-genre is kept');
    $check($scalar("SELECT genere_id FROM libri WHERE titolo = 'MigSame'") === (string) $genre, 'B.3 the genre is never touched');

    echo "C. Platform\n";
    $check($scalar("SELECT setting_value FROM system_settings WHERE category = 'email' AND setting_key = 'type'") === 'smtp', 'C.1 email.type follows the installer\'s SMTP choice');
    $check($scalar("SELECT setting_value FROM system_settings WHERE category = 'contacts' AND setting_key = 'page_title'") === 'Kontakt', 'C.2 a German install gets the German default text');
    $check($scalar("SELECT setting_value FROM system_settings WHERE category = 'app' AND setting_key = 'name'") === "Biblioteca dell'Orto", 'C.3 the library name is decoded');
    $check($scalar("SELECT setting_value FROM system_settings WHERE category = 'email' AND setting_key = 'from_name'") === 'A & B', 'C.4 the sender name is decoded');

    echo "D. Data only, idempotent\n";
    $check($schemaOf() === $schemaBefore, 'D.1 the schema is unchanged');
    $after = $snapshot();
    $migrate();
    $check($snapshot() === $after, 'D.2 a second run changes no row');

    echo "E. The Updater runs this file\n";
    // Updater: a migration runs when from < its version <= to.
    $runsOn = static fn (string $from, string $to): bool => version_compare($migrationVersion, $from, '>') && version_compare($migrationVersion, $to, '<=');
    $version = (string) json_decode((string) file_get_contents($root . '/version.json'), true)['version'];
    $check(version_compare($migrationVersion, $version, '<='), "E.1 the release in version.json ({$version}) includes the migration");
    $check($runsOn('0.9.6', $version), 'E.2 it runs on the upgrade from 0.9.6');
    $check($runsOn('0.9.7-beta.2', $version), 'E.3 it runs on the upgrade from 0.9.7-beta.2');
    $check($runsOn('0.9.6', '0.9.7'), 'E.4 it still runs on the upgrade from 0.9.6 to the stable 0.9.7');
    $check(!$runsOn($migrationVersion, '0.9.7'), 'E.5 it does not run again on an install already at 0.9.7-beta.3');
    $check(!is_file($root . "/installer/database/migrations/pending/migrate_{$migrationVersion}.sql"), 'E.6 no copy is left waiting in pending/');

    $exit = $failed === 0 ? 0 : 1;
} catch (Throwable $e) {
    echo 'FAIL ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . "\n";
} finally {
    ($sandbox['drop'])();
}

echo ($exit === 0 ? "SUCCESS {$checks} migration checks" : "{$failed} of {$checks} checks failed") . "\n";
exit($exit);
