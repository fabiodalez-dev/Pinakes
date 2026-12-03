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
 * Runs the REAL scripts as subprocesses while this test holds the lock. They
 * are pointed at an EMPTY sandbox database (DB_NAME in their environment wins
 * over .env), so even a script that ignores the lock cannot touch real data.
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

$env = Dotenv\Dotenv::parse((string) file_get_contents($ROOT . '/.env'));
$socket = (string) ($env['DB_SOCKET'] ?? '');
$connect = static function (?string $database) use ($env, $socket): mysqli {
    $db = new mysqli($env['DB_HOST'] ?? 'localhost', $env['DB_USER'] ?? '', $env['DB_PASS'] ?? '', $database,
        (int) ($env['DB_PORT'] ?? 3306), $socket !== '' ? $socket : null);
    $db->set_charset('utf8mb4');
    return $db;
};

$sandbox = (string) (getenv('E2E_DB_NAME') ?: ($env['DB_NAME'] ?? 'pinakes_test')) . '_d5cron';
$admin = $connect(null);
$admin->query("DROP DATABASE IF EXISTS `{$sandbox}`");
$admin->query("CREATE DATABASE `{$sandbox}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$holder = $connect($sandbox);
// The cron scripts create storage/cache for their lock files: on a clean
// checkout that directory is removed again at the end, if nothing else is in it.
$cacheDir = $ROOT . '/storage/cache';
$cacheDirExisted = is_dir($cacheDir);

/** @return array{code: int, out: string} */
$runCron = static function (string $script) use ($ROOT, $sandbox): array {
    $cmd = 'DB_NAME=' . escapeshellarg($sandbox) . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($ROOT . '/cron/' . $script) . ' 2>&1';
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
    $realName = $holder->real_escape_string('pinakes_maintenance_' . (string) ($env['DB_NAME'] ?? ''));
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
    $run = $runCron('full-maintenance.php');
    $check(str_contains($run['out'], 'Database connected successfully'), 'setup: the script reached the maintenance call');
    $check(!str_contains($run['out'], 'Undefined array key') && !str_contains($run['out'], 'PHP Warning') && !str_contains($run['out'], 'Warning: '), 'no PHP warning in the output');
    $check(!str_contains($run['out'], 'Maintenance completed:') && !str_contains($run['out'], 'Total database actions'), 'it does not report a completed run with zero counters');
    $check(stripos($run['out'], 'skipped') !== false, 'it says the run was skipped');
    $check($run['code'] === 0, 'exit code 0: a skipped run is not a failure (got ' . $run['code'] . ')');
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
