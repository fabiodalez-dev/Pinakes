<?php
declare(strict_types=1);

/**
 * The app's sign-in (POST /api/v1/auth/login) gets the web login's protection
 * against password guessing and records the access like the web does:
 *
 *   a. five failures of one account from one address, then that pair is
 *      refused (429), right password or not; another address still signs in;
 *   b. the counter is the web one: failures on the web form and in the app
 *      add up, so switching channel gives no fresh budget;
 *   c. the right password clears the pair, and the sign-in is recorded
 *      (data_ultimo_accesso), which the "pending registrations" box relies on;
 *   d. failures from five distinct addresses mail the holder once
 *      (LoginAlertNotice), without locking the account;
 *   e. an address with no account gets the same answers and no mail;
 *   f. under mod_php (apache2handler) the 401 that queues the holder's mail
 *      carries Content-Length + Connection: close, the mail goes in the flush.
 *
 * Disposable sandbox tables; outgoing mail goes to a closed local port (the
 * attempt is logged by EmailService and counted here).
 *
 * Run: php tests/mobile-api-login-account-limit.unit.php
 */

require __DIR__ . '/helpers/flows-d1-bootstrap.php';

use App\Controllers\AuthController as WebAuthController;
use App\Plugins\MobileApi\Controllers\AuthController as AppAuthController;
use App\Support\I18n;
use App\Support\RouteTranslator;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\Response as SlimResponse;

$root = dirname(__DIR__);
spl_autoload_register(static function (string $class) use ($root): void {
    $prefix = 'App\\Plugins\\MobileApi\\';
    if (str_starts_with($class, $prefix)) {
        $file = $root . '/storage/plugins/mobile-api/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    }
});

$errorLog = tempnam(sys_get_temp_dir(), 'mlogin');
ini_set('error_log', (string) $errorLog);
putenv('PINAKES_E2E_BYPASS_RATE_LIMIT');
unset($_ENV['PINAKES_E2E_BYPASS_RATE_LIMIT']);
I18n::setLocale('it_IT');

$sandbox = flowsSandbox('mlogin', [
    'utenti', 'user_sessions', 'languages', 'system_settings', 'email_templates', 'email_delivery_outbox',
    'mobile_app_tokens', 'ruoli',
]);
$db = $sandbox['db'];
$db->query("INSERT INTO system_settings (category, setting_key, setting_value) VALUES ('mobile_api', 'enabled', '1')");

$mailsTo = static fn (string $email): int => substr_count((string) file_get_contents((string) $errorLog), 'Failed to send email to ' . \App\Support\EmailService::logTag($email));
$password = 'Passw0rd-mlimit';
$hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 4]);
$run = bin2hex(random_bytes(3));
$ip = static fn (int $n): string => '203.0.' . (hexdec(substr($run, 0, 2)) % 250) . '.' . $n;

/** One app sign-in: [HTTP status, error code, 'ok' (200 + a token) or 'no_token', headers, body size]. */
$app = static function (string $email, string $pwd, string $remoteAddr) use ($db): array {
    $_SERVER['REMOTE_ADDR'] = $remoteAddr;
    $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/v1/auth/login', ['REMOTE_ADDR' => $remoteAddr])
        ->withHeader('Content-Type', 'application/json')
        ->withBody((new StreamFactory())->createStream((string) json_encode(['email' => $email, 'password' => $pwd, 'device_name' => 'test'])));
    $response = (new AppAuthController($db))->login($request, new SlimResponse());
    $body = json_decode((string) $response->getBody(), true);
    // 'ok' only for a real sign-in: HTTP 200 with a non-empty data.token. A
    // body that is empty, not JSON or without a token is not a success.
    $token = is_array($body) && is_array($body['data'] ?? null) ? ($body['data']['token'] ?? null) : null;
    if ($response->getStatusCode() === 200 && is_string($token) && $token !== '') {
        $code = 'ok';
    } elseif (is_array($body) && isset($body['error'])) {
        $code = is_array($body['error']) ? (string) ($body['error']['code'] ?? 'error') : (string) $body['error'];
    } else {
        $code = 'no_token';
    }
    return [$response->getStatusCode(), $code, $response->getHeaders(), $response->getBody()->getSize()];
};
/** One web sign-in; true when refused as wrong credentials. */
$web = static function (string $email, string $pwd, string $remoteAddr) use ($db): string {
    foreach (array_keys($_SESSION) as $key) {
        unset($_SESSION[$key]);
    }
    $_SERVER['REMOTE_ADDR'] = $remoteAddr;
    $request = (new ServerRequestFactory())->createServerRequest('POST', RouteTranslator::route('login'), ['REMOTE_ADDR' => $remoteAddr])
        ->withHeader('Accept', 'text/html')
        ->withParsedBody(['email' => $email, 'password' => $pwd]);
    return (new WebAuthController())->login($request, new SlimResponse(), $db)->getHeaderLine('Location');
};
$wrong = static fn (array $r): bool => $r[0] === 401 && $r[1] === 'invalid_credentials';
$limited = static fn (array $r): bool => $r[0] === 429 && $r[1] === 'rate_limited';

try {
    flowsSection('a. Five failures of one account + address pair');
    $victim = flowsUser($db, "ml{$run}a", 'standard', ['password' => $hash]);
    $email = (string) (flowsUserRow($db, $victim)['email'] ?? '');
    $allWrong = true;
    for ($i = 1; $i <= 5; $i++) {
        $allWrong = $wrong($app($email, 'wrong-' . $i, $ip(1))) && $allWrong;
    }
    flowsCheck($allWrong, 'a.1 the first five wrong passwords are answered "invalid credentials"');
    $r = $app($email, $password, $ip(1));
    flowsCheck($limited($r), 'a.2 the sixth attempt from that address is refused as rate-limited, right password or not', json_encode($r));
    $r = $app(strtoupper($email), $password, $ip(1));
    flowsCheck($limited($r), 'a.3 another spelling of the account shares the counter', json_encode($r));
    $r = $app($email, $password, $ip(2));
    flowsCheck($r[1] === 'ok', 'a.4 another address signs in with the right password', json_encode($r));

    flowsSection('b. One counter for the web form and the app');
    $shared = flowsUser($db, "ml{$run}b", 'standard', ['password' => $hash]);
    $emailB = (string) (flowsUserRow($db, $shared)['email'] ?? '');
    for ($i = 1; $i <= 3; $i++) {
        $web($emailB, 'wrong-' . $i, $ip(3));
    }
    for ($i = 1; $i <= 2; $i++) {
        $app($emailB, 'wrong-app-' . $i, $ip(3));
    }
    $r = $app($emailB, $password, $ip(3));
    flowsCheck($limited($r), 'b.1 three failures on the web and two in the app: the app refuses the sixth', json_encode($r));
    flowsCheck(str_contains($web($emailB, $password, $ip(3)), 'error=rate_limit'), 'b.2 … and so does the web form');

    flowsSection('c. A successful sign-in clears the pair and is recorded');
    $second = flowsUser($db, "ml{$run}c", 'standard', ['password' => $hash]);
    $emailC = (string) (flowsUserRow($db, $second)['email'] ?? '');
    flowsCheck(flowsIsNull(flowsUserRow($db, $second), 'data_ultimo_accesso'), 'c.0 a reader who never signed in has no last access');
    for ($i = 1; $i <= 4; $i++) {
        $app($emailC, 'wrong-' . $i, $ip(4));
    }
    $r = $app($emailC, $password, $ip(4));
    flowsCheck($r[1] === 'ok', 'c.1 four failures, then the right password: signed in', json_encode($r));
    flowsCheck(!flowsIsNull(flowsUserRow($db, $second), 'data_ultimo_accesso'), 'c.2 the app sign-in records the last access');
    $stillCounted = true;
    for ($i = 1; $i <= 4; $i++) {
        $stillCounted = $wrong($app($emailC, 'wrong-' . $i, $ip(4))) && $stillCounted;
    }
    $r = $app($emailC, $password, $ip(4));
    flowsCheck($stillCounted && $r[1] === 'ok', 'c.3 four more failures and the right password again: the counter had restarted', json_encode($r));

    flowsSection('d. Failures from five distinct addresses: one alarm, no lock');
    $watched = flowsUser($db, "ml{$run}d", 'standard', ['password' => $hash]);
    $emailD = (string) (flowsUserRow($db, $watched)['email'] ?? '');
    for ($i = 1; $i <= 4; $i++) {
        $app($emailD, 'wrong', $ip(10 + $i));
    }
    flowsCheck($mailsTo($emailD) === 0, 'd.1 four distinct addresses: no mail yet');
    $app($emailD, 'wrong', $ip(15));
    flowsCheck($mailsTo($emailD) === 1, 'd.2 the fifth distinct address: one mail to the holder', 'mails=' . $mailsTo($emailD));
    $r = $app($emailD, $password, $ip(30));
    flowsCheck($r[1] === 'ok', 'd.3 the account is not locked', json_encode($r));

    flowsSection('e. An address with no account: same answers, no mail');
    $ghost = "ghost-ml-{$run}@example.invalid";
    $same = true;
    for ($i = 1; $i <= 5; $i++) {
        $same = $wrong($app($ghost, 'wrong-' . $i, $ip(40))) && $same;
    }
    $r = $app($ghost, 'wrong', $ip(40));
    flowsCheck($same && $limited($r), 'e.1 five "invalid credentials", then the rate-limit refusal, as for a real account', json_encode($r));
    for ($i = 1; $i <= 6; $i++) {
        $app($ghost, 'wrong', $ip(50 + $i));
    }
    flowsCheck($mailsTo($ghost) === 0, 'e.2 six distinct addresses on it: no mail is attempted');

    flowsSection('f. Under mod_php the alarm does not hold the answer back');
    \App\Support\AfterResponse::useSapiForTests('apache2handler');
    try {
        $late = flowsUser($db, "ml{$run}f", 'standard', ['password' => $hash]);
        $emailF = (string) (flowsUserRow($db, $late)['email'] ?? '');
        for ($i = 1; $i <= 4; $i++) {
            $r = $app($emailF, 'wrong', $ip(70 + $i));
        }
        flowsCheck(($r[2]['Connection'] ?? null) === ['close'] && \App\Support\AfterResponse::pending() === 0, 'f.1 a failure that queues nothing carries the same delimiting headers (no hint that a notice was queued)', json_encode($r[2]));
        $r = $app($emailF, 'wrong', $ip(75));
        flowsCheck(\App\Support\AfterResponse::pending() === 1 && $mailsTo($emailF) === 0, 'f.2 the fifth distinct address queues the mail, not sent yet', 'pending=' . \App\Support\AfterResponse::pending());
        flowsCheck($wrong($r) && ($r[2]['Content-Length'] ?? null) === [(string) $r[3]] && ($r[2]['Connection'] ?? null) === ['close'],
            'f.3 the 401 carries its Content-Length and Connection: close', json_encode($r[2]));
        \App\Support\AfterResponse::flush();
        flowsCheck($mailsTo($emailF) === 1, 'f.4 the flush after the answer sends the mail', 'mails=' . $mailsTo($emailF));
    } finally {
        \App\Support\AfterResponse::useSapiForTests(null);
    }
} catch (\Throwable $e) {
    flowsCheck(false, 'uncaught ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    ($sandbox['drop'])();
    @unlink((string) $errorLog);
}

flowsFinish();
