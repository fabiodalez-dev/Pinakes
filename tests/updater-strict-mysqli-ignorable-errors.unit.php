<?php
declare(strict_types=1);

/**
 * Updater — the "ignorable error" rules must hold under MYSQLI_REPORT_STRICT.
 *
 * The application opens its connection with MYSQLI_REPORT_ERROR | STRICT
 * (config/container.php), so mysqli::query() never returns false: it throws
 * mysqli_sql_exception. Updater::runMigrations(), reapplyTriggers() and
 * executePostInstallSql() tested `$result === false`, which is dead code in
 * that mode. A re-run ADD COLUMN (1060), an index that already exists (1061)
 * or a CREATE TRIGGER refused for a missing privilege went straight to the
 * outer catch and failed the whole upgrade, which then restored the old files.
 *
 * This drives the REAL Updater, on a strict connection, against a sandbox
 * database and a temporary root holding the migration files under test.
 *
 *   A. A migration whose statements hit ignorable errors completes and is recorded.
 *   B. A trigger statement that fails is not fatal: the migration completes.
 *   C. A genuinely broken statement still fails the migration, is not recorded,
 *      and the error names the file.
 *   D. reapplyTriggers() survives a failing statement and applies the others.
 *   E. executePostInstallSql(): ignorable => success, real error => failure.
 *   F. runMigrations() runs the 0.9.7 settings backfills.
 *   G. A missing table (1146) is ignorable only for a DROP: dropping something
 *      from a table that is not there leaves the schema as wanted, while an
 *      UPDATE / INSERT / ALTER ... ADD on it means the migration did NOT do
 *      its work: the upgrade fails and the migration is not recorded (also
 *      through executePostInstallSql()).
 *   H. scripts/manual-upgrade.php applies the same rule to the same
 *      statements (its function is loaded from the script's source).
 *   I. applyPostInstallPatch(): a post-install patch whose SQL really fails
 *      (1064) is reported (success=false, the SQL error in the result), so the
 *      update shows a warning, and the patch stops there: the statements
 *      after it do not run and a transaction it opened is rolled back (no
 *      COMMIT persists half of it). After an ignorable error the patch goes
 *      on; a patch with only ignorable errors stays a success. The release lookup and the download are replaced through the
 *      class's protected seams; the digest check is the real one.
 *
 * Needs a user allowed to create the sandbox database (E2E_MIG_DB, default
 * derived from DB_NAME). Run: php tests/updater-strict-mysqli-ignorable-errors.unit.php
 */

require dirname(__DIR__) . '/vendor/autoload.php';
// Exactly what config/container.php sets for the running application.
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$root = dirname(__DIR__);
$dotenv = Dotenv\Dotenv::parse((string) file_get_contents($root . '/.env'));
// E2E_DB_* first, then .env: the resolution the other suites use.
$cfg = static function (string $part) use ($dotenv): string {
    $override = getenv('E2E_DB_' . $part);
    return $override !== false && $override !== '' ? $override : (string) ($dotenv['DB_' . $part] ?? '');
};
$socket = $cfg('SOCKET') !== '' ? $cfg('SOCKET') : null;
$configuredDb = $cfg('NAME');
// An override is taken as given, "0" included (false or '' mean "none").
$migOverride = getenv('E2E_MIG_DB');
$sandbox = $migOverride !== false && $migOverride !== ''
    ? $migOverride
    : preg_replace('/^fabiodal_biblioteca_/', 'fabiodal_', $configuredDb) . '_updstrict';
// The sandbox is dropped, recreated and dropped again: refuse any name that is
// the application's database (E2E_DB_NAME, the .env DB_NAME, a DB_NAME the
// process environment carries) before a DROP. Only empty names are dropped
// from the list: "0" is a database name like any other.
$realNames = array_map('strtolower', array_filter(
    [$configuredDb, (string) ($dotenv['DB_NAME'] ?? ''), (string) (getenv('DB_NAME') ?: '')],
    static fn (string $n): bool => $n !== ''
));
if (preg_match('/^[A-Za-z0-9_]{1,64}$/', $sandbox) !== 1 || in_array(strtolower($sandbox), $realNames, true)) {
    fwrite(STDERR, "refusing sandbox database name '{$sandbox}': invalid, or the configured database\n");
    exit(1);
}

$failed = 0;
$passed = 0;
$check = static function (bool $cond, string $label) use (&$failed, &$passed): void {
    if ($cond) { $passed++; echo "  OK   $label\n"; }
    else       { $failed++; echo "  FAIL $label\n"; }
};

$tmpRoot = sys_get_temp_dir() . '/pk_updstrict_' . bin2hex(random_bytes(5));
$migrations = $tmpRoot . '/installer/database/migrations';
mkdir($migrations, 0700, true);

$host = $cfg('HOST') !== '' ? $cfg('HOST') : 'localhost';
$port = (int) ($cfg('PORT') !== '' ? $cfg('PORT') : 3306);
$admin = new mysqli($host, $cfg('USER'), $cfg('PASS'), '', $port, $socket);
$admin->query("DROP DATABASE IF EXISTS `{$sandbox}`");
$admin->query("CREATE DATABASE `{$sandbox}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

$exit = 1;
$db = null;
try {
    $db = new mysqli($host, $cfg('USER'), $cfg('PASS'), $sandbox, $port, $socket);
    $db->set_charset('utf8mb4');
    $db->query('CREATE TABLE pk_strict_t (id INT PRIMARY KEY, a INT NULL, KEY idx_a (a)) ENGINE=InnoDB');

    // The Updater's constructor reads its GitHub token from the settings table.
    $db->query('CREATE TABLE system_settings (id INT AUTO_INCREMENT PRIMARY KEY, category VARCHAR(50) NOT NULL, setting_key VARCHAR(100) NOT NULL, setting_value TEXT NULL, updated_at TIMESTAMP NULL, UNIQUE KEY uq_cat_key (category, setting_key)) ENGINE=InnoDB');

    $updater = new \App\Support\Updater($db);
    $rootProp = new ReflectionProperty(\App\Support\Updater::class, 'rootPath');
    $rootProp->setAccessible(true);
    $rootProp->setValue($updater, $tmpRoot);

    $recorded = static function (string $version) use ($db): bool {
        $exists = $db->query("SHOW TABLES LIKE 'migrations'");
        if ($exists->num_rows === 0) {
            return false;
        }
        $stmt = $db->prepare('SELECT 1 FROM migrations WHERE version = ?');
        $stmt->bind_param('s', $version);
        $stmt->execute();
        return $stmt->get_result()->num_rows > 0;
    };
    $hasColumn = static function (string $column) use ($db, $sandbox): bool {
        $stmt = $db->prepare('SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?');
        $table = 'pk_strict_t';
        $stmt->bind_param('sss', $sandbox, $table, $column);
        $stmt->execute();
        return $stmt->get_result()->num_rows > 0;
    };

    // -----------------------------------------------------------------------
    echo "A. Ignorable errors do not fail a migration\n";
    // -----------------------------------------------------------------------
    file_put_contents($migrations . '/migrate_0.0.2.sql', implode("\n", [
        '-- every statement below collides with what is already there',
        'ALTER TABLE pk_strict_t ADD COLUMN a INT NULL;',          // 1060 duplicate column
        'ALTER TABLE pk_strict_t ADD INDEX idx_a (a);',            // 1061 duplicate key name
        'CREATE TABLE pk_strict_t (id INT PRIMARY KEY);',          // 1050 table exists
        'ALTER TABLE pk_strict_t DROP COLUMN never_there;',        // 1091 cannot drop
        'ALTER TABLE pk_strict_t ADD COLUMN after_ignorable INT NULL;',
        '',
    ]));
    $result = $updater->runMigrations('0.0.1', '0.0.2');
    $check(($result['success'] ?? null) === true, 'runMigrations reports success (error: ' . var_export($result['error'] ?? null, true) . ')');
    $check(in_array('migrate_0.0.2.sql', $result['executed'] ?? [], true), 'the migration is in the executed list');
    $check($recorded('0.0.2'), 'the migration is recorded');
    $check($hasColumn('after_ignorable'), 'the statement after the ignorable errors ran');

    // -----------------------------------------------------------------------
    echo "B. A failing trigger statement is not fatal\n";
    // -----------------------------------------------------------------------
    file_put_contents($migrations . '/migrate_0.0.3.sql', implode("\n", [
        'DELIMITER $$',
        // 1054: the trigger body names a column the table does not have.
        'CREATE TRIGGER pk_strict_bad BEFORE INSERT ON pk_strict_t FOR EACH ROW',
        'BEGIN',
        '    SET NEW.no_such_column = 1;',
        'END$$',
        'DELIMITER ;',
        'ALTER TABLE pk_strict_t ADD COLUMN after_trigger INT NULL;',
        '',
    ]));
    $result = $updater->runMigrations('0.0.2', '0.0.3');
    $check(($result['success'] ?? null) === true, 'runMigrations reports success (error: ' . var_export($result['error'] ?? null, true) . ')');
    $check($recorded('0.0.3'), 'the migration is recorded');
    $check($hasColumn('after_trigger'), 'the statement after the failed trigger ran');

    // -----------------------------------------------------------------------
    echo "C. A real error still fails the migration\n";
    // -----------------------------------------------------------------------
    file_put_contents($migrations . '/migrate_0.0.4.sql', implode("\n", [
        'UPDATE pk_strict_t SET no_such_column = 1;',              // 1054, not ignorable
        'ALTER TABLE pk_strict_t ADD COLUMN after_fatal INT NULL;',
        '',
    ]));
    $result = $updater->runMigrations('0.0.3', '0.0.4');
    $check(($result['success'] ?? null) === false, 'runMigrations reports failure');
    $check(str_contains((string) ($result['error'] ?? ''), 'migrate_0.0.4.sql'), 'the error names the migration file');
    $check(!$recorded('0.0.4'), 'the failed migration is not recorded');
    $check(!$hasColumn('after_fatal'), 'no statement runs after the failure');
    unlink($migrations . '/migrate_0.0.4.sql');

    // -----------------------------------------------------------------------
    echo "D. reapplyTriggers() survives a failing statement\n";
    // -----------------------------------------------------------------------
    file_put_contents($tmpRoot . '/installer/database/triggers.sql', implode("\n", [
        'DELIMITER $$',
        'DROP TRIGGER IF EXISTS pk_strict_good$$',
        'CREATE TRIGGER pk_strict_bad2 BEFORE INSERT ON pk_strict_t FOR EACH ROW',
        'BEGIN',
        '    SET NEW.no_such_column = 1;',
        'END$$',
        'CREATE TRIGGER pk_strict_good BEFORE INSERT ON pk_strict_t FOR EACH ROW',
        'BEGIN',
        '    SET NEW.a = COALESCE(NEW.a, 7);',
        'END$$',
        'DELIMITER ;',
        '',
    ]));
    $reapply = new ReflectionMethod(\App\Support\Updater::class, 'reapplyTriggers');
    $reapply->setAccessible(true);
    $threw = null;
    try {
        $reapply->invoke($updater);
    } catch (\Throwable $e) {
        $threw = $e;
    }
    $check($threw === null, 'reapplyTriggers() does not throw' . ($threw ? ' (' . $threw->getMessage() . ')' : ''));
    $triggers = [];
    $res = $db->query('SHOW TRIGGERS');
    while ($row = $res->fetch_assoc()) {
        $triggers[] = $row['Trigger'];
    }
    $check(in_array('pk_strict_good', $triggers, true), 'the trigger after the failing one is created');
    $check(!in_array('pk_strict_bad2', $triggers, true), 'the failing trigger is not there');

    // -----------------------------------------------------------------------
    echo "E. executePostInstallSql()\n";
    // -----------------------------------------------------------------------
    $post = new ReflectionMethod(\App\Support\Updater::class, 'executePostInstallSql');
    $post->setAccessible(true);
    $call = static function (string $sql) use ($post, $updater): array {
        try {
            return $post->invoke($updater, $sql);
        } catch (\Throwable $e) {
            return ['success' => null, 'error' => 'THROWN: ' . $e->getMessage()];
        }
    };
    $r = $call('ALTER TABLE pk_strict_t ADD COLUMN a INT NULL');
    $check($r['success'] === true, 'an ignorable error (1060) is a success (' . var_export($r['error'], true) . ')');
    $r = $call('UPDATE pk_strict_t SET no_such_column = 1');
    $check($r['success'] === false && is_string($r['error']) && $r['error'] !== '' && !str_starts_with($r['error'], 'THROWN'), 'a real error is reported, not thrown (' . var_export($r['error'], true) . ')');
    $r = $call('ALTER TABLE pk_strict_t ADD COLUMN post_ok INT NULL');
    $check($r['success'] === true && $hasColumn('post_ok'), 'a valid statement runs');

    // -----------------------------------------------------------------------
    echo "F. runMigrations() runs the 0.9.7 settings backfills\n";
    // -----------------------------------------------------------------------
    // A reCAPTCHA secret saved in clear text by an earlier release is
    // encrypted by the upgrade itself (RecaptchaSecretEncryptionBackfill),
    // and a backfill that cannot run (no plugin tables here, for the SRU
    // switch one) does not fail the upgrade.
    $keyBefore = $_ENV['PLUGIN_ENCRYPTION_KEY'] ?? null;
    $_ENV['PLUGIN_ENCRYPTION_KEY'] = bin2hex(random_bytes(32));
    try {
        $secret = 'legacy-clear-text-secret-' . bin2hex(random_bytes(4));
        $stmt = $db->prepare("INSERT INTO system_settings (category, setting_key, setting_value) VALUES ('contacts', 'recaptcha_secret_key', ?)");
        $stmt->bind_param('s', $secret);
        $stmt->execute();
        file_put_contents($migrations . '/migrate_0.0.5.sql', "ALTER TABLE pk_strict_t ADD COLUMN with_backfills INT NULL;\n");
        $result = $updater->runMigrations('0.0.3', '0.0.5');
        $check(($result['success'] ?? null) === true, 'runMigrations reports success (error: ' . var_export($result['error'] ?? null, true) . ')');
        $stored = (string) $db->query("SELECT setting_value FROM system_settings WHERE category = 'contacts' AND setting_key = 'recaptcha_secret_key'")->fetch_row()[0];
        $check(str_starts_with($stored, 'ENC:v2:') && !str_contains($stored, $secret), 'the clear-text reCAPTCHA secret is now stored encrypted');
        $check(\App\Support\SettingsEncryption::decrypt($stored, 'contacts', 'recaptcha_secret_key') === $secret, 'and still decrypts to the same secret');
        $result = $updater->runMigrations('0.0.3', '0.0.5');
        $again = (string) $db->query("SELECT setting_value FROM system_settings WHERE category = 'contacts' AND setting_key = 'recaptcha_secret_key'")->fetch_row()[0];
        $check(($result['success'] ?? null) === true && $again === $stored, 'a second run leaves the encrypted value untouched');
    } finally {
        if ($keyBefore === null) {
            unset($_ENV['PLUGIN_ENCRYPTION_KEY']);
        } else {
            $_ENV['PLUGIN_ENCRYPTION_KEY'] = $keyBefore;
        }
    }

    // -----------------------------------------------------------------------
    echo "G. A missing table is ignorable only when the statement drops something\n";
    // -----------------------------------------------------------------------
    file_put_contents($migrations . '/migrate_0.0.6.sql', implode("\n", [
        'ALTER TABLE pk_never_created DROP COLUMN old_col;',      // 1146 on a DROP
        'DROP INDEX idx_old ON pk_never_created;',                // 1146 on a DROP
        'ALTER TABLE pk_strict_t ADD COLUMN after_missing_drop INT NULL;',
        '',
    ]));
    $result = $updater->runMigrations('0.0.5', '0.0.6');
    $check(($result['success'] ?? null) === true && $recorded('0.0.6') && $hasColumn('after_missing_drop'),
        'DROP on a missing table: the migration completes (error: ' . var_export($result['error'] ?? null, true) . ')');

    foreach ([
        '0.0.7' => 'UPDATE pk_never_created SET a = 1;',
        '0.0.8' => "INSERT INTO pk_never_created (a) VALUES (1);",
        '0.0.9' => 'ALTER TABLE pk_never_created ADD COLUMN b INT NULL;',
    ] as $version => $statement) {
        $file = $migrations . '/migrate_' . $version . '.sql';
        file_put_contents($file, $statement . "\nALTER TABLE pk_strict_t ADD COLUMN after_{$version[4]} INT NULL;\n");
        $result = $updater->runMigrations('0.0.6', $version);
        $verb = strtok($statement, ' ');
        $check(($result['success'] ?? null) === false && !$recorded($version) && !$hasColumn('after_' . $version[4]),
            "{$verb} on a missing table fails the upgrade and is not recorded (error: " . var_export($result['error'] ?? null, true) . ')');
        unlink($file);
    }
    $r = $call('UPDATE pk_never_created SET a = 1');
    $check($r['success'] === false, 'executePostInstallSql(): UPDATE on a missing table is a failure');
    $r = $call('DROP INDEX idx_old ON pk_never_created');
    $check($r['success'] === true, 'executePostInstallSql(): DROP on a missing table is a success');

    // -----------------------------------------------------------------------
    echo "H. The standalone upgrader skips the same errors, and only those\n";
    // -----------------------------------------------------------------------
    $source = (string) file_get_contents($root . '/scripts/manual-upgrade.php');
    $from = strpos($source, '// MIGRATION ERRORS');
    $to = strpos($source, '// POST-UPGRADE SETTINGS BACKFILLS');
    $cliRule = null;
    if ($from !== false && $to !== false && $to > $from) {
        $fixture = tempnam(sys_get_temp_dir(), 'mu_ignorable_');
        file_put_contents($fixture, "<?php\nnamespace ManualUpgradeIgnorable;\n" . substr($source, $from, $to - $from));
        require $fixture;
        unlink($fixture);
        $cliRule = function_exists('ManualUpgradeIgnorable\\migrationErrorIsIgnorable') ? 'ManualUpgradeIgnorable\\migrationErrorIsIgnorable' : null;
    }
    $check($cliRule !== null, 'manual-upgrade.php has its migration-error rule');
    foreach ([
        [1146, 'ALTER TABLE pk_never_created DROP COLUMN old_col', true],
        [1146, "-- comment\nDROP INDEX idx_old ON pk_never_created", true],
        [1146, 'UPDATE pk_never_created SET a = 1', false],
        [1146, 'INSERT INTO pk_never_created (a) VALUES (1)', false],
        [1146, 'ALTER TABLE pk_never_created ADD COLUMN b INT NULL', false],
        [1146, 'ALTER TABLE pk_never_created DROP COLUMN a, ADD COLUMN b INT', false],
        [1060, 'ALTER TABLE pk_strict_t ADD COLUMN a INT NULL', true],
        [1054, 'UPDATE pk_strict_t SET no_such_column = 1', false],
    ] as [$errno, $statement, $expected]) {
        $verdict = $cliRule === null ? null : $cliRule($errno, $statement);
        $check($verdict === $expected, sprintf('CLI: %d on "%s" is %s', $errno, strtok($statement, "\n") === '-- comment' ? 'DROP INDEX (after a comment)' : $statement, $expected ? 'skipped' : 'fatal'));
    }

    // -----------------------------------------------------------------------
    echo "I. A post-install patch whose SQL fails is reported\n";
    // -----------------------------------------------------------------------
    $patchUpdater = static function (string $patchPhp) use ($db, $tmpRoot): \App\Support\Updater {
        $u = new class ($db) extends \App\Support\Updater {
            public string $patchPhp = '';
            protected function getReleaseByVersion(string $version): ?array
            {
                return ['assets' => [[
                    'name' => 'post-install-patch.php',
                    'browser_download_url' => 'https://example.invalid/post-install-patch.php',
                    'digest' => 'sha256:' . hash('sha256', $this->patchPhp),
                ]]];
            }
            protected function downloadPatchFile(string $url): ?string
            {
                return $this->patchPhp;
            }
        };
        $u->patchPhp = $patchPhp;
        $prop = new ReflectionProperty(\App\Support\Updater::class, 'rootPath');
        $prop->setValue($u, $tmpRoot);
        return $u;
    };
    @mkdir($tmpRoot . '/storage/tmp', 0775, true);
    $r = $patchUpdater("<?php return ['sql' => ['THIS IS NOT SQL AT ALL', 'ALTER TABLE pk_strict_t ADD COLUMN post_patch_ok INT NULL']];")
        ->applyPostInstallPatch('9.9.9');
    $check(($r['success'] ?? null) === false, 'a failing patch statement makes the result a failure (the update shows a warning)');
    $check(is_string($r['error'] ?? null) && stripos((string) $r['error'], 'syntax') !== false, 'the result carries the SQL error (' . var_export($r['error'] ?? null, true) . ')');
    $check(!$hasColumn('post_patch_ok'), 'the statements after it do not run (the patch stops at its first real error)');
    $r = $patchUpdater("<?php return ['sql' => ['ALTER TABLE pk_strict_t ADD COLUMN a INT NULL']];")->applyPostInstallPatch('9.9.9');
    $check(($r['success'] ?? null) === true && ($r['error'] ?? null) === null, 'a patch with only an ignorable error (1060) is still a success');
    $r = $patchUpdater("<?php return ['sql' => ['ALTER TABLE pk_strict_t ADD COLUMN a INT NULL', 'ALTER TABLE pk_strict_t ADD COLUMN post_patch_after_ignorable INT NULL']];")
        ->applyPostInstallPatch('9.9.9');
    $check(($r['success'] ?? null) === true && $hasColumn('post_patch_after_ignorable'), 'after an ignorable error the following statements still run');

    // A patch written as one transaction: the statement that fails must not
    // leave the ones before it committed by the COMMIT that follows it.
    $db->query('INSERT INTO pk_strict_t (id, a) VALUES (9001, 0)');
    $r = $patchUpdater("<?php return ['sql' => ['START TRANSACTION', 'UPDATE pk_strict_t SET a = 5 WHERE id = 9001', 'UPDATE pk_strict_t SET no_such_column = 1 WHERE id = 9001', 'COMMIT']];")
        ->applyPostInstallPatch('9.9.9');
    $check(($r['success'] ?? null) === false && stripos((string) ($r['error'] ?? ''), 'no_such_column') !== false, 'the failing statement is reported as a warning (' . var_export($r['error'] ?? null, true) . ')');
    $check(!\App\Support\DbAtomic::inTransaction($db), 'no transaction is left open on the connection');
    $value = $db->query('SELECT a FROM pk_strict_t WHERE id = 9001')->fetch_assoc()['a'] ?? null;
    $check((int) $value === 0, 'the UPDATE before the failing statement is not persisted (a = ' . var_export($value, true) . ')');
    $db->query('ROLLBACK');

    $exit = $failed === 0 ? 0 : 1;
} catch (\Throwable $e) {
    echo "FAIL uncaught " . get_class($e) . ": " . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n";
    $exit = 1;
} finally {
    // The sandbox connection may still hold a metadata lock (a failed migration
    // leaves its transaction to the Updater's rollback): close it before DROP.
    if (isset($db) && $db instanceof mysqli) {
        try {
            $db->close();
        } catch (\Throwable) {
        }
    }
    $admin->query("DROP DATABASE IF EXISTS `{$sandbox}`");
    $rm = static function (string $dir) use (&$rm): void {
        foreach (scandir($dir) ?: [] as $f) {
            if ($f === '.' || $f === '..') {
                continue;
            }
            $p = $dir . '/' . $f;
            is_dir($p) ? $rm($p) : unlink($p);
        }
        rmdir($dir);
    };
    if (is_dir($tmpRoot)) {
        $rm($tmpRoot);
    }
}

echo "\n$passed passed, $failed failed\n";
exit($exit);
