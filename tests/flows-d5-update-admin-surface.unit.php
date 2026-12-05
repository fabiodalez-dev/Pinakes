<?php
declare(strict_types=1);

/**
 * Flows review D5-M2a, D5-M2c, D5-B5 — the update pages and their outcome.
 *
 * M2a. AdminAuthMiddleware admits staff. Every update ACTION re-checks for an
 *      administrator, but the updates page itself, "check for updates" and the
 *      update history did not: a staff account could open /admin/updates
 *      (requirements, paths, masked GitHub token, history with its error
 *      messages) although the menu entry is shown to administrators only.
 * M2c. Updater::performUpdateFromFile() records how the run ended (the file
 *      /admin/updates/status reads) in its finally block; performUpdate() did
 *      not, so after a one-request update the status endpoint kept answering
 *      with the outcome of an older run, and its attempt id was never filed.
 * B5.  app/Views/admin/settings.php, a view no controller includes any more,
 *      printed the stored SMTP password into an input's value attribute.
 *
 *   A. index(), checkUpdates(), getHistory() with a staff session: refused
 *      (the page redirects to the dashboard, the two APIs answer 403); an
 *      administrator still gets through to the Updater.
 *   B. The REAL Updater::performUpdate() on a temporary root, failing at the
 *      download (no network: the release lookup is stubbed to "not found"):
 *      the outcome file is written and the attempt is filed under its id.
 *   C. No view under app/Views prints the SMTP password (a source check: the
 *      file had no route, so there is no request that could show it).
 *
 * No database needed. Run: php tests/flows-d5-update-admin-surface.unit.php
 */

use App\Controllers\UpdateController;
use App\Support\Updater;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

$ROOT = dirname(__DIR__);
require $ROOT . '/vendor/autoload.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$failed = 0;
$passed = 0;
$check = static function (bool $cond, string $label) use (&$failed, &$passed): void {
    if ($cond) { $passed++; echo "  OK   $label\n"; }
    else       { $failed++; echo "  FAIL $label\n"; }
};

/** Marks that the controller went on to use the database, i.e. was not refused. */
final class D5UpdateSurfaceReached extends RuntimeException
{
}
/** A connection that is never opened: any use of it means the guard let the request through. */
final class D5UnreachableDb extends mysqli
{
    public function __construct()
    {
    }

    public function query(string $query, int $result_mode = MYSQLI_STORE_RESULT): mysqli_result|bool
    {
        throw new D5UpdateSurfaceReached('query');
    }

    public function prepare(string $query): mysqli_stmt|false
    {
        throw new D5UpdateSurfaceReached('prepare');
    }
}

// ---------------------------------------------------------------------------
echo "M2a. The update pages are for administrators\n";
// ---------------------------------------------------------------------------
$controller = new UpdateController();
$db = new D5UnreachableDb();
$get = static fn (string $path) => (new ServerRequestFactory())->createServerRequest('GET', 'http://localhost' . $path);
/** @return array{status: ?int, location: string, body: string, reached: bool} */
$call = static function (string $method, string $path) use ($controller, $db, $get): array {
    try {
        $response = $controller->$method($get($path), new Response(), $db);
        return ['status' => $response->getStatusCode(), 'location' => $response->getHeaderLine('Location'), 'body' => (string) $response->getBody(), 'reached' => false];
    } catch (\Throwable $e) {
        // Past the role check the controller builds an Updater on the
        // connection: with this stub that surfaces here (or as a 503).
        return ['status' => null, 'location' => '', 'body' => get_class($e) . ': ' . $e->getMessage(), 'reached' => true];
    }
};
$wentOn = static fn (array $r): bool => $r['reached'] || $r['status'] === 503 || $r['status'] === 200;

$_SESSION = ['user' => ['id' => 7, 'tipo_utente' => 'staff']];
$r = $call('index', '/admin/updates');
$check($r['status'] === 302 && str_ends_with($r['location'], '/admin/dashboard'), 'staff opening /admin/updates is sent to the dashboard (status ' . var_export($r['status'], true) . ')');
$check(!str_contains($r['body'], 'GitHub') && $r['body'] === '', 'and receives nothing of the page');
foreach (['checkUpdates' => '/admin/updates/check', 'getHistory' => '/admin/updates/history'] as $method => $path) {
    $r = $call($method, $path);
    $json = json_decode($r['body'], true);
    $check($r['status'] === 403, "staff calling {$path}: 403 (got " . var_export($r['status'], true) . ')');
    $check(is_array($json) && isset($json['error']) && !isset($json['history']) && !isset($json['available']), "staff calling {$path}: no data in the answer");
}

$_SESSION = [];
$r = $call('getHistory', '/admin/updates/history');
$check($r['status'] === 403, 'no session at all: 403');

$_SESSION = ['user' => ['id' => 1, 'tipo_utente' => 'admin']];
foreach (['index', 'checkUpdates', 'getHistory'] as $method) {
    $check($wentOn($call($method, '/admin/updates')), "an administrator is not refused by {$method}()");
}

// ---------------------------------------------------------------------------
echo "M2c. performUpdate() records how the run ended\n";
// ---------------------------------------------------------------------------
/** The release lookup answers "not found" without touching the network. */
final class D5OfflineUpdater extends Updater
{
    protected function getReleaseByVersion(string $version): ?array
    {
        return null;
    }
}
$tmpRoot = sys_get_temp_dir() . '/pk_d5upd_' . bin2hex(random_bytes(5));
foreach (['storage/tmp', 'storage/backups', 'storage/cache', 'storage/logs', 'app', 'public'] as $dir) {
    mkdir($tmpRoot . '/' . $dir, 0775, true);
}
file_put_contents($tmpRoot . '/version.json', '{"version":"1.0.0"}');

$ref = new ReflectionClass(Updater::class);
$updater = (new ReflectionClass(D5OfflineUpdater::class))->newInstanceWithoutConstructor();
$ref->getProperty('rootPath')->setValue($updater, $tmpRoot);
$ref->getProperty('backupPath')->setValue($updater, $tmpRoot . '/storage/backups');
$ref->getProperty('tempPath')->setValue($updater, $tmpRoot . '/storage/tmp/pinakes_update_test');
$ref->getProperty('estimateCache')->setValue($updater, 8192);
$ref->getProperty('db')->setValue($updater, $db);

$attempt = bin2hex(random_bytes(16));
$updater->setAttemptId($attempt);
$_SESSION = ['user' => ['id' => 1, 'tipo_utente' => 'admin']];
$result = $updater->performUpdate('9.9.9');
$check(($result['success'] ?? null) === false && (string) ($result['error'] ?? '') !== '', 'setup: the update fails before installing (' . substr((string) ($result['error'] ?? ''), 0, 60) . ')');

$outcomeFile = $tmpRoot . '/storage/cache/update-outcome.json';
$outcome = is_file($outcomeFile) ? json_decode((string) file_get_contents($outcomeFile), true) : null;
$check(is_array($outcome), 'the outcome file the status endpoint reads is written');
$check(is_array($outcome) && ($outcome['success'] ?? null) === false && ($outcome['error'] ?? '') === ($result['error'] ?? null), 'it says the run failed, with the same error the request returned');
$check(is_array($outcome) && ($outcome['attempt'] ?? '') === $attempt, 'it carries the attempt id of this run');
$status = $updater->attemptStatus($attempt);
$check(is_array($status) && is_array($status['outcome']) && $status['outcome']['success'] === false, 'attemptStatus() finds the outcome under that id');
$check(!is_file($tmpRoot . '/storage/.maintenance'), 'maintenance mode is lifted');

$rm = static function (string $dir) use (&$rm): void {
    foreach (scandir($dir) ?: [] as $f) {
        if ($f === '.' || $f === '..') {
            continue;
        }
        $p = $dir . '/' . $f;
        is_dir($p) && !is_link($p) ? $rm($p) : unlink($p);
    }
    rmdir($dir);
};
$rm($tmpRoot);

// ---------------------------------------------------------------------------
echo "B5. No view prints the stored SMTP password\n";
// ---------------------------------------------------------------------------
$offenders = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($ROOT . '/app/Views', FilesystemIterator::SKIP_DOTS));
foreach ($it as $file) {
    if ($file->getExtension() !== 'php') {
        continue;
    }
    $source = (string) file_get_contents($file->getPathname());
    // An echo of the configured password: value="<?= ...['smtp']['password'] ... or ...smtp_password...
    if (preg_match('/value="<\?(?:php\s+echo|=)[^>]*(?:\[\'smtp\'\]\[\'password\'\]|smtp_password)/i', $source) === 1) {
        $offenders[] = substr($file->getPathname(), strlen($ROOT) + 1);
    }
}
$check($offenders === [], 'no view echoes the SMTP password into a value attribute' . ($offenders === [] ? '' : ' — ' . implode(', ', $offenders)));

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
