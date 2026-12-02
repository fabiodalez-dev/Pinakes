<?php
declare(strict_types=1);

/**
 * Flows review D5-M1a — every installer POST (steps 0-6) carries and requires
 * a session-bound CSRF token.
 *
 * Only the ?force login form had a token. The wizard's own forms (language,
 * fix permissions, database, administrator account, settings, email) and the
 * "test connection" AJAX call were accepted without one; the session cookie's
 * SameSite=Strict was the only thing between a third-party page and, for
 * example, the creation of the administrator account.
 *
 *   A. The REAL installer/index.php, one request per subprocess (as
 *      tests/security-audit-installer-step-walk.unit.php does), with stub
 *      steps that say when they received a POST: for each step 0-6 a POST
 *      with the session's token is handled, a POST with no token, a wrong
 *      token or another session's token is not, and the page says why.
 *      The "test connection" AJAX call answers 403 JSON without a token.
 *   B. The REAL step files 0, 1, 2, 4, 5, 6: every POST form they render
 *      carries the session's token.
 *   C. installer.js sends the token with the AJAX call (a source check: there
 *      is no browser here; the E2E install specs exercise it for real).
 *   D. ?reset still works as before (GET), and the wizard is usable after it.
 *
 * No database needed. Run: php tests/flows-d5-installer-csrf.unit.php
 */

// ---------------------------------------------------------------------------
// Subprocess mode: one installer request.
// ---------------------------------------------------------------------------
if (($argv[1] ?? '') === '--request') {
    [, , $site, $method, $query, $sid, $postJson] = $argv;
    parse_str($query, $_GET);
    $_POST = (array) json_decode($postJson, true);
    $_SERVER['REQUEST_METHOD'] = $method;
    $_SERVER['SCRIPT_NAME'] = '/installer/index.php';
    $_SERVER['REMOTE_ADDR'] = '198.51.100.20';
    ini_set('session.use_strict_mode', '0');
    ini_set('session.cache_limiter', '');
    session_id($sid);
    register_shutdown_function(static function (): void {
        echo '[HTTP ' . (http_response_code() ?: 200) . '][SID ' . session_id() . ']';
    });
    require $site . '/installer/index.php';
    exit(0);
}

$ROOT = dirname(__DIR__);
$failed = 0;
$passed = 0;
$check = static function (bool $cond, string $label) use (&$failed, &$passed): void {
    if ($cond) { $passed++; echo "  OK   $label\n"; }
    else       { $failed++; echo "  FAIL $label\n"; }
};

$tmpRoot = sys_get_temp_dir() . '/pk_d5csrf_' . bin2hex(random_bytes(5));
mkdir($tmpRoot, 0700, true);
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

// A stub step: real header/footer (where the CSRF error is shown), says when a
// POST reached it, completes itself so the walk can go on, prints the field.
$stub = static fn (int $n): string => '<?php renderHeader(' . $n . ", 'S');"
    . " if (\$_SERVER['REQUEST_METHOD'] === 'POST') { echo isset(\$_POST['action']) ? '[AJAX {$n} PROCESSED]' : '[POST {$n} PROCESSED]'; }"
    . " completeStep({$n}); echo '[STEP {$n}]';"
    . " echo method_exists('Installer', 'csrfField') ? Installer::csrfField() : ''; renderFooter();";

$site = $tmpRoot . '/site';
mkdir($site . '/installer/classes', 0700, true);
mkdir($site . '/installer/steps', 0700, true);
mkdir($site . '/storage', 0700, true);
copy($ROOT . '/installer/index.php', $site . '/installer/index.php');
copy($ROOT . '/installer/classes/Installer.php', $site . '/installer/classes/Installer.php');
copy($ROOT . '/installer/classes/Validator.php', $site . '/installer/classes/Validator.php');
file_put_contents($site . '/version.json', '{"version":"0.0.0-test"}');
for ($n = 0; $n <= 7; $n++) {
    file_put_contents($site . "/installer/steps/step{$n}.php", $stub($n));
}

$sid = static fn (): string => bin2hex(random_bytes(16));
/** @param array<string, string> $post */
$request = static function (string $method, string $query, string $sessionId, array $post = []) use ($site): string {
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --request ' . escapeshellarg($site)
        . ' ' . escapeshellarg($method) . ' ' . escapeshellarg($query) . ' ' . escapeshellarg($sessionId)
        . ' ' . escapeshellarg((string) json_encode($post)) . ' 2>&1';
    return (string) shell_exec($cmd);
};
$tokenIn = static function (string $html): ?string {
    return preg_match('/name="csrf_token" value="([0-9a-f]{32,})"/', $html, $m) === 1 ? $m[1] : null;
};
$csrfMessage = 'Token CSRF non valido. Riprova.';

// ---------------------------------------------------------------------------
echo "A. The router refuses a POST without the session's token, on every step\n";
// ---------------------------------------------------------------------------
$other = $sid();
$otherToken = $tokenIn($request('GET', 'step=0', $other));

for ($n = 0; $n <= 6; $n++) {
    $session = $sid();
    $page = '';
    for ($i = 0; $i <= $n; $i++) {
        $page = $request('GET', "step={$i}", $session);
    }
    $token = $tokenIn($page);
    $check(str_contains($page, "[STEP {$n}]") && $token !== null, "step {$n}: the page carries a token");

    $out = $request('POST', "step={$n}", $session, ['field' => 'x']);
    $check(!str_contains($out, "[POST {$n} PROCESSED]"), "step {$n}: a POST without token is not handled");
    $check(str_contains($out, $csrfMessage) && str_contains($out, "[STEP {$n}]"), "step {$n}: the step is shown again with the reason");

    $out = $request('POST', "step={$n}", $session, ['field' => 'x', 'csrf_token' => str_repeat('0', 64)]);
    $check(!str_contains($out, "[POST {$n} PROCESSED]"), "step {$n}: a POST with a wrong token is not handled");

    $out = $request('POST', "step={$n}", $session, ['field' => 'x', 'csrf_token' => (string) $otherToken]);
    $check(!str_contains($out, "[POST {$n} PROCESSED]"), "step {$n}: another session's token is not accepted");

    $out = $request('POST', "step={$n}", $session, ['field' => 'x', 'csrf_token' => (string) $tokenIn($request('GET', "step={$n}", $session))]);
    $check(str_contains($out, "[POST {$n} PROCESSED]") && !str_contains($out, $csrfMessage), "step {$n}: a POST with the session's token is handled");
}

$session = $sid();
$request('GET', 'step=0', $session);
$request('GET', 'step=1', $session);
$page = $request('GET', 'step=2', $session);
$out = $request('POST', 'step=2', $session, ['action' => 'test_connection', 'host' => 'localhost']);
$json = json_decode(substr($out, 0, (int) strpos($out, '[HTTP')), true);
$check(!str_contains($out, 'PROCESSED') && str_contains($out, '[HTTP 403]'), 'test connection without token: 403, not handled');
$check(is_array($json) && ($json['success'] ?? null) === false && ($json['error'] ?? '') === $csrfMessage, 'and the answer is the JSON the page expects');
$out = $request('POST', 'step=2', $session, ['action' => 'test_connection', 'host' => 'localhost', 'csrf_token' => (string) $tokenIn($page)]);
$check(str_contains($out, '[AJAX 2 PROCESSED]'), 'test connection with the token is handled');

// ---------------------------------------------------------------------------
echo "D. ?reset is unchanged\n";
// ---------------------------------------------------------------------------
$session = $sid();
$request('GET', 'step=0', $session);
$request('GET', 'step=1', $session);
$afterReset = $request('GET', 'reset=1', $session);
$newSession = preg_match('/\[SID ([A-Za-z0-9,-]+)\]/', $afterReset, $m) === 1 ? $m[1] : $session;
$check(str_contains($afterReset, '[STEP 0]'), 'GET ?reset still answers with step 0');
$check(!str_contains($request('GET', 'step=2', $newSession), '[STEP 2]') || $newSession !== $session, 'and the progress of the old session is gone');
$resetToken = $tokenIn($request('GET', 'step=0', $newSession));
$out = $request('POST', 'step=0', $newSession, ['csrf_token' => (string) $resetToken]);
$check(str_contains($out, '[POST 0 PROCESSED]'), 'after a reset the wizard accepts a POST with its new token');

// ---------------------------------------------------------------------------
echo "B. The real step files put the token in every POST form\n";
// ---------------------------------------------------------------------------
if (!function_exists('__')) {
    function __(string $key, mixed ...$args): string
    {
        return $args ? sprintf($key, ...$args) : $key;
    }
}
// Declared conditionally: the subprocess mode above loads the real index.php,
// which defines these itself.
if (!function_exists('completeStep')) {
    function completeStep($n): void
    {
    }
    function renderHeader($step, $title): void
    {
    }
    function renderFooter(): void
    {
    }
}
require_once $ROOT . '/installer/classes/Installer.php';
require_once $ROOT . '/installer/classes/Validator.php';

$realSite = $tmpRoot . '/real';
mkdir($realSite, 0700, true);
file_put_contents($realSite . '/.env', "APP_ENV=production\nAPP_CANONICAL_URL=http://library.example.org\n");
$_SESSION = [];
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['HTTP_HOST'] = 'library.example.org';
$_GET = [];
$_POST = [];
$expected = method_exists('Installer', 'csrfToken') ? Installer::csrfToken() : '(no token API)';

foreach ([0, 1, 2, 4, 5, 6] as $n) {
    $installer = new Installer($realSite);
    $validator = new Validator();
    $baseDir = $realSite;
    $installerBasePath = '';
    ob_start();
    try {
        (static function () use ($installer, $validator, $baseDir, $installerBasePath, $ROOT, $n): void {
            require $ROOT . "/installer/steps/step{$n}.php";
        })();
        $html = (string) ob_get_clean();
    } catch (\Throwable $e) {
        ob_end_clean();
        $html = '';
        echo "  (step {$n} threw: " . $e->getMessage() . ")\n";
    }
    $forms = preg_split('/(?=<form\b)/i', $html) ?: [];
    $postForms = array_values(array_filter($forms, static fn (string $f): bool => preg_match('/^<form\b[^>]*method="POST"/i', $f) === 1));
    $check($postForms !== [], "step {$n} renders a POST form");
    $withToken = array_filter($postForms, static function (string $f) use ($expected): bool {
        $end = stripos($f, '</form>');
        $body = $end === false ? $f : substr($f, 0, $end);
        return str_contains($body, 'name="csrf_token" value="' . $expected . '"');
    });
    $check($postForms !== [] && count($withToken) === count($postForms), "step {$n}: every POST form carries the session's token (" . count($withToken) . '/' . count($postForms) . ')');
}

// ---------------------------------------------------------------------------
echo "C. installer.js sends the token with the test-connection call\n";
// ---------------------------------------------------------------------------
// Two copies are served: public/installer/assets/ when the document root is
// public/ (the normal case), installer/assets/ when it is the project root.
// The token went into one of them only at first, and the wizard's "test the
// connection" answered 403 in every standard install.
foreach (['/public/installer/assets/installer.js', '/installer/assets/installer.js'] as $jsPath) {
    $js = (string) file_get_contents($ROOT . $jsPath);
    $check(preg_match("/formData\.append\('csrf_token'/", $js) === 1, "{$jsPath}: the AJAX payload includes csrf_token");
}
$check(
    file_get_contents($ROOT . '/public/installer/assets/installer.js') === file_get_contents($ROOT . '/installer/assets/installer.js'),
    'the two served copies of installer.js are the same file'
);

$rm($tmpRoot);

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
