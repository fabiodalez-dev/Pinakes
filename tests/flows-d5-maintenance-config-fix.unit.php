<?php
declare(strict_types=1);

/**
 * Flows review D5-A5 — "apply config fix" must only ever write a plain http(s)
 * URL into .env, exactly as given.
 *
 * MaintenanceController::applyConfigFix() accepted anything FILTER_VALIDATE_URL
 * lets through (javascript://, ftp://, quotes, #, $) and passed it as the
 * REPLACEMENT of a preg_replace(): "$0"/"\1" in the value were expanded as
 * backreferences, so the line written to .env was not the value submitted (and
 * could repeat the old line). A failure answered with the raw exception text.
 *
 * Runs the REAL controller method against a copy of a .env (envFilePath() is
 * the seam), with PSR-7 requests built by Slim.
 *
 *   A. A normal URL replaces the existing line / is appended when missing,
 *      and every other line is untouched.
 *   B. Values that are not a plain http(s) URL are refused and the file is
 *      not modified.
 *   C. An unwritable .env answers with a generic message, not the PHP error.
 *
 * No database needed. Run: php tests/flows-d5-maintenance-config-fix.unit.php
 */

use App\Controllers\MaintenanceController;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\Response;

$ROOT = dirname(__DIR__);
require $ROOT . '/vendor/autoload.php';

$failed = 0;
$passed = 0;
$check = static function (bool $cond, string $label) use (&$failed, &$passed): void {
    if ($cond) { $passed++; echo "  OK   $label\n"; }
    else       { $failed++; echo "  FAIL $label\n"; }
};

$tmpRoot = sys_get_temp_dir() . '/pk_d5cfg_' . bin2hex(random_bytes(5));
mkdir($tmpRoot, 0700, true);
$envFile = $tmpRoot . '/.env';

// The checkout's own .env must never be written by this test. Should the
// controller stop going through envFilePath() (or the seam break), the real
// file would be the one rewritten: keep its bytes, put them back on every
// exit path (fatal errors included), and fail the run if they changed.
$realEnvFile = $ROOT . '/.env';
$realEnvBefore = is_file($realEnvFile) ? file_get_contents($realEnvFile) : null;
$restoreRealEnv = static function () use ($realEnvFile, $realEnvBefore): bool {
    clearstatcache(true, $realEnvFile);
    $now = is_file($realEnvFile) ? file_get_contents($realEnvFile) : null;
    if ($now === $realEnvBefore) {
        return false;
    }
    if ($realEnvBefore === null) {
        @unlink($realEnvFile);
    } else {
        file_put_contents($realEnvFile, $realEnvBefore, LOCK_EX);
    }
    fwrite(STDERR, "flows-d5-maintenance-config-fix: the project .env had been modified and was restored\n");
    return true;
};
register_shutdown_function($restoreRealEnv);

$controller = new class ($envFile) extends MaintenanceController {
    public function __construct(private string $testEnvFile)
    {
    }

    protected function envFilePath(): string
    {
        return $this->testEnvFile;
    }
};

/** @return array{status: int, json: array<string, mixed>} */
$apply = static function (mixed $fixValue, string $issueType = 'invalid_canonical_url') use ($controller): array {
    $request = (new ServerRequestFactory())->createServerRequest('POST', 'http://localhost/admin/maintenance/apply-config-fix')
        ->withBody((new StreamFactory())->createStream((string) json_encode(['issue_type' => $issueType, 'fix_value' => $fixValue])));
    $response = $controller->applyConfigFix($request, new Response());
    $json = json_decode((string) $response->getBody(), true);
    return ['status' => $response->getStatusCode(), 'json' => is_array($json) ? $json : []];
};

$original = "# comment\nDB_NAME=library\nAPP_CANONICAL_URL=http://old.example.org\nFORCE_HTTPS=false\n";

// ---------------------------------------------------------------------------
echo "A. A plain URL is written as given\n";
// ---------------------------------------------------------------------------
file_put_contents($envFile, $original);
$r = $apply('https://library.example.org');
$check($r['status'] === 200 && ($r['json']['success'] ?? null) === true, 'https://library.example.org is accepted');
$check(
    file_get_contents($envFile) === "# comment\nDB_NAME=library\nAPP_CANONICAL_URL=https://library.example.org\nFORCE_HTTPS=false\n",
    'the line is replaced and the rest of the file is byte-identical'
);

file_put_contents($envFile, $original);
$r = $apply('http://localhost:8081/biblioteca');
$check(($r['json']['success'] ?? null) === true
    && str_contains((string) file_get_contents($envFile), "\nAPP_CANONICAL_URL=http://localhost:8081/biblioteca\n"), 'a port and a base path are kept');

file_put_contents($envFile, "DB_NAME=library\n");
$r = $apply('https://library.example.org', 'missing_canonical_url');
$check(($r['json']['success'] ?? null) === true
    && file_get_contents($envFile) === "DB_NAME=library\nAPP_CANONICAL_URL=https://library.example.org\n", 'a missing line is appended');

// ---------------------------------------------------------------------------
echo "B. Anything else is refused and .env stays as it was\n";
// ---------------------------------------------------------------------------
$refused = [
    'backreference $0'      => 'http://a.example/$0x',
    'backreference \\1'     => 'http://a.example/\\1',
    'javascript scheme'     => 'javascript://a.example/%0aalert(1)',
    'ftp scheme'            => 'ftp://a.example',
    'double quote'          => 'http://a.example/"q',
    'fragment'              => 'http://a.example/#c',
    'query string'          => 'http://a.example/?x=1',
    'userinfo'              => 'http://user:pw@a.example/',
    'not a string'          => ['http://a.example'],
];
foreach ($refused as $label => $value) {
    file_put_contents($envFile, $original);
    $r = $apply($value);
    $check($r['status'] === 400 && ($r['json']['success'] ?? null) === false, "{$label}: refused with 400");
    $check(file_get_contents($envFile) === $original, "{$label}: .env is not modified");
}

// ---------------------------------------------------------------------------
echo "C. A failure does not leak the PHP error\n";
// ---------------------------------------------------------------------------
unlink($envFile);
$r = $apply('https://library.example.org');
$message = (string) ($r['json']['message'] ?? '');
$check(($r['json']['success'] ?? null) === false, 'a missing .env is reported as a failure');
$check(!str_contains($message, $tmpRoot) && !str_contains($message, '.env non trovato') && !str_contains($message, 'Stack'), 'the answer carries no path or exception text (got: ' . $message . ')');

@unlink($envFile);
@rmdir($tmpRoot);

$check(!$restoreRealEnv(), "the project's own .env was never touched (only the copy behind envFilePath())");

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
