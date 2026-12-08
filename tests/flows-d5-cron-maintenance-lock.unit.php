<?php
declare(strict_types=1);

/**
 * Flows review D5-M3a, D5-M3b — the two cron scripts and the maintenance lock.
 *
 * MaintenanceService::runAll() takes the MySQL lock pinakes_maintenance_<db>
 * for its whole run, so that two sweeps never select the same loans (double
 * e-mails). When the lock is busy it returns ['skipped' => true].
 *
 * M3a. cron/full-maintenance.php read the counters of that result without
 *      looking at "skipped": a run of "Undefined array key" warnings, then
 *      "Maintenance completed" with zeros, for a run that did nothing.
 * M3b. cron/automatic-notifications.php sends the same reminders through
 *      NotificationService directly, behind a lock file of its own: it never
 *      asked for the MySQL lock, so it could run in the middle of a sweep
 *      started from the admin, a login or the other cron.
 *
 * Review before 0.9.7-beta.4: the notifications cron holds that lock too, for as
 * long as its e-mails take, and does none of the maintenance work. Started in
 * the same minute it cancelled the maintenance run, and an administrator's login
 * spent the hourly cooldown on a run that did nothing. The maintenance cron now
 * waits for the lock, and a skipped run gives the cooldown back.
 *
 * Runs the REAL scripts as subprocesses while this test holds the lock. They
 * are pointed at an EMPTY sandbox database (DB_* in their environment win over
 * .env; the test refuses to start if config.local.php would redirect them), so
 * even a script that ignores the lock cannot touch real data.
 *
 * Needs MySQL (sandbox database <DB_NAME>_d5cron, dropped at the end).
 * Run: php tests/flows-d5-cron-maintenance-lock.unit.php
 */

$ROOT = dirname(__DIR__);
require $ROOT . '/vendor/autoload.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$failed = 0;
$passed = 0;
$check = static function (bool $cond, string $label) use (&$failed, &$passed): void {
    if ($cond) { $passed++; echo "  OK   $label\n"; }
    else       { $failed++; echo "  FAIL $label\n"; }
};

$dotenv = Dotenv\Dotenv::parse((string) file_get_contents($ROOT . '/.env'));
// E2E_DB_* first, then .env: the resolution the other suites use.
$env = [];
foreach (['HOST', 'USER', 'PASS', 'NAME', 'PORT', 'SOCKET'] as $part) {
    $override = getenv('E2E_DB_' . $part);
    $env['DB_' . $part] = $override !== false && $override !== '' ? $override : (string) ($dotenv['DB_' . $part] ?? '');
}
$socket = $env['DB_SOCKET'];
$connect = static function (?string $database) use ($env, $socket): mysqli {
    $db = new mysqli($env['DB_HOST'] !== '' ? $env['DB_HOST'] : 'localhost', $env['DB_USER'], $env['DB_PASS'], $database,
        (int) ($env['DB_PORT'] !== '' ? $env['DB_PORT'] : 3306), $socket !== '' ? $socket : null);
    $db->set_charset('utf8mb4');
    return $db;
};

$sandbox = ($env['DB_NAME'] !== '' ? $env['DB_NAME'] : 'pinakes_test') . '_d5cron';
// The sandbox is dropped and recreated, and the cron scripts run their sweep
// on it: never a database that is configured as the real one.
$realNames = array_map('strtolower', array_filter([$env['DB_NAME'], (string) ($dotenv['DB_NAME'] ?? ''), (string) (getenv('DB_NAME') ?: '')], static fn (string $n): bool => $n !== ''));
if (preg_match('/^[A-Za-z0-9_]{1,64}$/', $sandbox) !== 1 || in_array(strtolower($sandbox), $realNames, true)) {
    fwrite(STDERR, "refusing sandbox database name '{$sandbox}': invalid, or the configured database\n");
    exit(1);
}

// The subprocesses get every DB_* of the connection above in their
// environment (it wins over .env). config.local.php is applied after those
// by config/settings.php, so a local $db_config could still send the full
// sweep (loans, real e-mails) to another database: resolve the settings
// exactly as the cron scripts do and refuse to run unless they land on the
// sandbox, before anything is created or launched.
// Exported with putenv() (inherited by every child), not on the command line
// where the password would show in the process list.
foreach ($env as $key => $value) {
    putenv($key . '=' . ($key === 'DB_NAME' ? $sandbox : $value));
}
$probe = escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg(
    'require ' . var_export($ROOT . '/vendor/autoload.php', true) . ';'
    . 'Dotenv\Dotenv::createImmutable(' . var_export($ROOT, true) . ')->safeLoad();'
    . '$s = require ' . var_export($ROOT . '/config/settings.php', true) . ';'
    . 'echo json_encode($s["db"]);'
) . ' 2>&1';
$resolved = json_decode((string) shell_exec($probe), true);
if (!is_array($resolved) || ($resolved['database'] ?? null) !== $sandbox) {
    fwrite(STDERR, "refusing to run: the cron scripts would not connect to the sandbox '{$sandbox}' (config.local.php or the environment overrides DB_NAME: "
        . var_export(is_array($resolved) ? ($resolved['database'] ?? null) : $resolved, true) . ")\n");
    exit(1);
}

$admin = $connect(null);
$admin->query("DROP DATABASE IF EXISTS `{$sandbox}`");
$admin->query("CREATE DATABASE `{$sandbox}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$holder = $connect($sandbox);
// The cron scripts create storage/cache for their lock files: on a clean
// checkout that directory is removed again at the end, if nothing else is in it.
$cacheDir = $ROOT . '/storage/cache';
$cacheDirExisted = is_dir($cacheDir);

/** @return array{code: int, out: string} */
$runCron = static function (string $script, string $args = '') use ($ROOT): array {
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($ROOT . '/cron/' . $script) . ($args !== '' ? ' ' . $args : '') . ' 2>&1';
    $output = [];
    $code = 0;
    exec($cmd, $output, $code);
    return ['code' => $code, 'out' => implode("\n", $output)];
};
/** Print a script's output under the checks when one of them failed. */
$showOnFailure = static function (array $run, int $failedBefore) use (&$failed): void {
    if ($failed > $failedBefore) {
        echo "    --- script output ---\n    " . str_replace("\n", "\n    ", $run['out']) . "\n    ---\n";
    }
};

try {
    // Hold the lock the scripts must respect. The lock of the real database
    // is held too: belt and braces in case a script did not pick up DB_NAME.
    $got = (int) $holder->query("SELECT GET_LOCK(CONCAT('pinakes_maintenance_', DATABASE()), 0)")->fetch_row()[0];
    $realName = $holder->real_escape_string('pinakes_maintenance_' . (string) ($dotenv['DB_NAME'] ?? ''));
    $gotReal = (int) $holder->query("SELECT GET_LOCK('{$realName}', 0)")->fetch_row()[0];
    if ($got !== 1) {
        throw new RuntimeException('could not take the sandbox maintenance lock');
    }
    if ($gotReal !== 1) {
        echo "  (the real database's maintenance lock is busy: a sweep is running there; continuing on the sandbox only)\n";
    }

    // -----------------------------------------------------------------------
    echo "M3a. full-maintenance.php while a sweep holds the lock\n";
    // -----------------------------------------------------------------------
    $failedBefore = $failed;
    $run = $runCron('full-maintenance.php', '--lock-wait=0');
    $check(str_contains($run['out'], 'Database connected successfully'), 'setup: the script reached the maintenance call');
    $check(!str_contains($run['out'], 'Undefined array key') && !str_contains($run['out'], 'PHP Warning') && !str_contains($run['out'], 'Warning: '), 'no PHP warning in the output');
    $check(!str_contains($run['out'], 'Maintenance completed:') && !str_contains($run['out'], 'Total database actions'), 'it does not report a completed run with zero counters');
    $check(stripos($run['out'], 'skipped') !== false, 'it says the run was skipped');
    $check($run['code'] === 0, 'exit code 0: a skipped run is not a failure (got ' . $run['code'] . ')');
    $showOnFailure($run, $failedBefore);

    // Monitoring that runs the script with --json reads the result block: a
    // skipped run must still print it, saying it was skipped and why.
    $failedBefore = $failed;
    $run = $runCron('full-maintenance.php', '--json --lock-wait=0');
    $jsonPart = strstr($run['out'], '--- JSON OUTPUT ---');
    $decoded = $jsonPart === false ? null : json_decode(trim(substr($jsonPart, strlen('--- JSON OUTPUT ---'))), true);
    $check(is_array($decoded) && ($decoded['skipped'] ?? null) === true && ($decoded['reason'] ?? '') !== '', 'with --json a skipped run still prints the result, with skipped and reason');
    $check($run['code'] === 0 && !str_contains($run['out'], 'Warning'), 'exit code 0 and no warning with --json');
    $showOnFailure($run, $failedBefore);

    // -----------------------------------------------------------------------
    echo "M3b. automatic-notifications.php while a sweep holds the lock\n";
    // -----------------------------------------------------------------------
    $failedBefore = $failed;
    $run = $runCron('automatic-notifications.php');
    $check(str_contains($run['out'], 'Database connected successfully'), 'setup: the script reached the notification call');
    $check(!str_contains($run['out'], 'Notifications completed'), 'it does not send notifications during the sweep');
    $check(stripos($run['out'], 'skipped') !== false, 'it says the run was skipped');
    $check($run['code'] === 0, 'exit code 0 (got ' . $run['code'] . ')');
    $showOnFailure($run, $failedBefore);

    // -----------------------------------------------------------------------
    echo "M3b. With the lock free it runs, and holds the lock while it does\n";
    // -----------------------------------------------------------------------
    $holder->query("SELECT RELEASE_LOCK(CONCAT('pinakes_maintenance_', DATABASE()))");
    $failedBefore = $failed;
    $run = $runCron('automatic-notifications.php');
    $check(str_contains($run['out'], 'Notifications completed'), 'the notifications run (on the empty sandbox: nothing to send)');
    $check(stripos($run['out'], 'skipped') === false, 'and it is not reported as skipped');
    $free = (int) $holder->query("SELECT IS_FREE_LOCK(CONCAT('pinakes_maintenance_', DATABASE()))")->fetch_row()[0];
    $check($free === 1, 'the lock is free again once the script has ended');
    $showOnFailure($run, $failedBefore);

    // -----------------------------------------------------------------------
    echo "Full maintenance waits for a notifications run instead of skipping\n";
    // -----------------------------------------------------------------------
    // A child process holds the lock for 3 seconds, as the notifications cron does.
    $holdCode = 'mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);'
        . '$s=getenv("DB_SOCKET");$d=new mysqli(getenv("DB_HOST")?:"localhost",getenv("DB_USER"),getenv("DB_PASS"),getenv("DB_NAME"),(int)(getenv("DB_PORT")?:3306),$s?:null);'
        . 'echo $d->query("SELECT GET_LOCK(CONCAT(\'pinakes_maintenance_\', DATABASE()), 0)")->fetch_row()[0],"\n";flush();sleep(3);';
    $child = proc_open([PHP_BINARY, '-r', $holdCode], [1 => ['pipe', 'w']], $pipes);
    $check(trim((string) fgets($pipes[1])) === '1', 'setup: the notifications stand-in holds the lock');
    $failedBefore = $failed;
    $run = $runCron('full-maintenance.php', '--lock-wait=60');
    fclose($pipes[1]);
    proc_close($child);
    $check(stripos($run['out'], 'Maintenance skipped') === false && str_contains($run['out'], 'Maintenance completed:'), 'the run is delayed, not cancelled');
    $showOnFailure($run, $failedBefore);

    // -----------------------------------------------------------------------
    echo "A login that finds the lock busy does not spend the cooldown\n";
    // -----------------------------------------------------------------------
    $holder->query('CREATE TABLE system_settings (id INT AUTO_INCREMENT PRIMARY KEY, category VARCHAR(50) NOT NULL, setting_key VARCHAR(100) NOT NULL, setting_value TEXT, UNIQUE KEY u (category, setting_key))');
    $holder->query("SELECT GET_LOCK(CONCAT('pinakes_maintenance_', DATABASE()), 0)");
    $login = $connect($sandbox);
    $_SESSION = [];
    $result = (new \App\Support\MaintenanceService($login))->runIfNeeded(60);
    $check(($result['reason'] ?? null) === 'in_progress', 'the login finds the lock busy');
    $lastRun = (int) ($holder->query("SELECT setting_value FROM system_settings WHERE category='maintenance' AND setting_key='last_run'")->fetch_row()[0] ?? 0);
    $check(time() - $lastRun >= 3600 && !isset($_SESSION['maintenance_last_run']), 'the next login tries again instead of waiting an hour');
    $login->close();
} finally {
    $holder->close();
    $admin->query("DROP DATABASE IF EXISTS `{$sandbox}`");
    $admin->close();
    if (!$cacheDirExisted && is_dir($cacheDir)) {
        foreach (['full-maintenance.lock', 'notifications.lock'] as $lockFile) {
            @unlink($cacheDir . '/' . $lockFile);
        }
        @rmdir($cacheDir); // only succeeds when empty
    }
}

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
