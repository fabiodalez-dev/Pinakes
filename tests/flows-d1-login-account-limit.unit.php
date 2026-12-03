<?php
declare(strict_types=1);

/**
 * Flows review 0.9.7, domain 1 — a per-account login limit that never locks
 * the account.
 *
 * The login form was limited per IP only (15 attempts in 5 minutes, whatever
 * the account): one address could spend all of them on a single account, and
 * a guess spread over many addresses met no limit and raised no alarm.
 *
 *   a. The 6th attempt of one account + address pair after 5 failures in the
 *      window is refused like any other rate limit, even with the right
 *      password.
 *   b. At that same moment another address signs in to the same account: no
 *      threshold ever locks the account itself.
 *   c. A successful sign-in clears the pair's counter.
 *   d. Failures from 5 distinct addresses on one existing account within the
 *      hour: ONE mail to the account holder and ONE line in the security log,
 *      however many more follow, and the account stays reachable.
 *   e. An address that has no account: the very same answers, and no mail.
 *   f. The client address is the one ClientIpResolver resolves: a forwarding
 *      header from an untrusted peer does not open a fresh counter, and an
 *      IPv6 client is counted on its /64.
 *   g. Under mod_php (apache2handler) the redirect that queues the holder's
 *      mail carries Content-Length + Connection: close, so the browser has
 *      its answer before the mail is sent; the mail goes out in the flush.
 *      Every refusal carries the same headers, queued work or not: headers
 *      that appeared only when a notice was queued would tell an existing
 *      account from an address that has none.
 *
 * Real AuthController against a disposable database holding copies of the
 * tables involved; outgoing mail goes to a closed local port.
 *
 * Run: php tests/flows-d1-login-account-limit.unit.php
 */

require __DIR__ . '/helpers/flows-d1-bootstrap.php';

use App\Controllers\AuthController;
use App\Support\I18n;
use App\Support\RouteTranslator;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as SlimResponse;

$errorLog = tempnam(sys_get_temp_dir(), 'flowsd1');
ini_set('error_log', (string) $errorLog);
putenv('PINAKES_E2E_BYPASS_RATE_LIMIT');
unset($_ENV['PINAKES_E2E_BYPASS_RATE_LIMIT']);
I18n::setLocale('it_IT');

$sandbox = flowsSandbox('loginlimit', ['utenti', 'user_sessions', 'languages', 'system_settings', 'email_templates', 'email_delivery_outbox']);
$db = $sandbox['db'];

$appLog = dirname(__DIR__) . '/storage/logs/app.log';
$appLogStart = is_file($appLog) ? (int) filesize($appLog) : 0;
/** Lines the application log gained during this run that contain all of $needles. */
$logLines = static function (string ...$needles) use ($appLog, $appLogStart): int {
    clearstatcache(true, $appLog);
    $added = is_file($appLog) ? (string) file_get_contents($appLog, false, null, $appLogStart) : '';
    $count = 0;
    foreach (explode("\n", $added) as $line) {
        foreach ($needles as $needle) {
            if (!str_contains($line, $needle)) {
                continue 2;
            }
        }
        $count++;
    }
    return $count;
};
$mailsTo = static fn (string $email): int => substr_count((string) file_get_contents((string) $errorLog), 'Failed to send email to ' . \App\Support\EmailService::logTag($email));

$loginRoute = RouteTranslator::route('login');
$password = 'Passw0rd-limit';
$hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 4]);
$run = bin2hex(random_bytes(3));
// TEST-NET-3 and the documentation IPv6 prefix, shifted per run so a previous
// run's counters (kept on disk for their window) are never met again.
$ip = static fn (int $n): string => '203.0.' . (hexdec(substr($run, 0, 2)) % 250) . '.' . $n;

/**
 * One login attempt.
 *
 * @param array<string, string> $headers
 * @return array{location: string, status: int, user: int}
 */
$attempt = static function (string $email, string $pwd, string $remoteAddr, array $headers = []) use ($db, $loginRoute): array {
    foreach (array_keys($_SESSION) as $key) {
        unset($_SESSION[$key]);
    }
    $_SERVER['REMOTE_ADDR'] = $remoteAddr;
    $request = (new ServerRequestFactory())->createServerRequest('POST', $loginRoute, ['REMOTE_ADDR' => $remoteAddr])
        ->withHeader('Accept', 'text/html,application/xhtml+xml')
        ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
        ->withParsedBody(['email' => $email, 'password' => $pwd]);
    foreach ($headers as $name => $value) {
        $request = $request->withHeader($name, $value);
    }
    $response = (new AuthController())->login($request, new SlimResponse(), $db);
    return [
        'location' => $response->getHeaderLine('Location'),
        'status' => $response->getStatusCode(),
        'user' => (int) ($_SESSION['user']['id'] ?? 0),
        'headers' => $response->getHeaders(),
    ];
};
$refusedAsWrong = static fn (array $r): bool => $r['user'] === 0 && str_contains($r['location'], 'error=invalid_credentials');
$refusedAsLimited = static fn (array $r): bool => $r['user'] === 0 && str_contains($r['location'], 'error=rate_limit')
    && str_starts_with($r['location'], $loginRoute);

try {
    // ─────────────────────────────────────────────────────────────────────
    flowsSection('a-b. Five failures of one account + address pair');
    // ─────────────────────────────────────────────────────────────────────
    $victim = flowsUser($db, "lim{$run}", 'standard', ['password' => $hash]);
    $email = (string) (flowsUserRow($db, $victim)['email'] ?? '');

    $allWrong = true;
    for ($i = 1; $i <= 5; $i++) {
        $allWrong = $refusedAsWrong($attempt($email, 'wrong-' . $i, $ip(1))) && $allWrong;
    }
    flowsCheck($allWrong, 'a.1 the first five wrong passwords are answered "invalid credentials"');
    $r = $attempt($email, $password, $ip(1));
    flowsCheck($refusedAsLimited($r), 'a.2 the sixth attempt from that address is refused as rate-limited, right password or not', json_encode($r));
    $r = $attempt(strtoupper($email) . ' ', $password, $ip(1));
    flowsCheck($refusedAsLimited($r), 'a.3 another spelling of the same account does not get a fresh counter', json_encode($r));
    $r = $attempt($email, $password, $ip(2));
    flowsCheck($r['user'] === $victim, 'b.1 at the same moment another address signs in with the right password', json_encode($r));
    $r = $attempt($email, $password, $ip(1));
    flowsCheck($refusedAsLimited($r), 'b.2 … which does not lift the limit of the first address');

    // ─────────────────────────────────────────────────────────────────────
    flowsSection('c. A successful sign-in clears the pair');
    // ─────────────────────────────────────────────────────────────────────
    $second = flowsUser($db, "lim{$run}c", 'standard', ['password' => $hash]);
    $email2 = (string) (flowsUserRow($db, $second)['email'] ?? '');
    for ($i = 1; $i <= 4; $i++) {
        $attempt($email2, 'wrong-' . $i, $ip(3));
    }
    $r = $attempt($email2, $password, $ip(3));
    flowsCheck($r['user'] === $second, 'c.1 four failures, then the right password: signed in', json_encode($r));
    $stillCounted = true;
    for ($i = 1; $i <= 4; $i++) {
        $stillCounted = $refusedAsWrong($attempt($email2, 'wrong-' . $i, $ip(3))) && $stillCounted;
    }
    $r = $attempt($email2, $password, $ip(3));
    flowsCheck($stillCounted && $r['user'] === $second, 'c.2 four more failures and the right password again: the counter had restarted', json_encode($r));

    // ─────────────────────────────────────────────────────────────────────
    flowsSection('d. Failures from five distinct addresses: one alarm, no lock');
    // ─────────────────────────────────────────────────────────────────────
    $watched = flowsUser($db, "lim{$run}d", 'standard', ['password' => $hash]);
    $email3 = (string) (flowsUserRow($db, $watched)['email'] ?? '');
    $marker = '"account_id":' . $watched;
    for ($i = 1; $i <= 4; $i++) {
        $attempt($email3, 'wrong', $ip(10 + $i));
    }
    $attempt($email3, 'wrong-again', $ip(11)); // the same address twice is still one address
    flowsCheck($mailsTo($email3) === 0 && $logLines($marker, 'login') === 0, 'd.1 four distinct addresses: no alarm yet');
    $attempt($email3, 'wrong', $ip(15));
    flowsCheck($mailsTo($email3) === 1, 'd.2 the fifth distinct address: one mail to the account holder', 'mails=' . $mailsTo($email3));
    flowsCheck($logLines($marker, 'login') === 1, 'd.3 … and one line in the security log', 'lines=' . $logLines($marker, 'login'));
    for ($i = 6; $i <= 9; $i++) {
        $attempt($email3, 'wrong', $ip(10 + $i));
    }
    flowsCheck($mailsTo($email3) === 1 && $logLines($marker, 'login') === 1, 'd.4 more addresses in the same window: still one mail and one line',
        'mails=' . $mailsTo($email3) . ' lines=' . $logLines($marker, 'login'));
    $r = $attempt($email3, $password, $ip(30));
    flowsCheck($r['user'] === $watched, 'd.5 the account itself is never locked: the holder signs in from a new address', json_encode($r));
    $r = $attempt($email3, $password, $ip(11));
    flowsCheck($r['user'] === $watched, 'd.6 … and from an address that failed fewer than five times', json_encode($r));

    // ─────────────────────────────────────────────────────────────────────
    flowsSection('e. An address with no account: same answers, no mail');
    // ─────────────────────────────────────────────────────────────────────
    $ghost = "ghost-{$run}@example.invalid";
    $same = true;
    for ($i = 1; $i <= 5; $i++) {
        $same = $refusedAsWrong($attempt($ghost, 'wrong-' . $i, $ip(40))) && $same;
    }
    $r = $attempt($ghost, 'wrong', $ip(40));
    flowsCheck($same && $refusedAsLimited($r), 'e.1 five "invalid credentials", then the rate-limit refusal, exactly as for a real account', json_encode($r));
    for ($i = 1; $i <= 6; $i++) {
        $attempt($ghost, 'wrong', $ip(50 + $i));
    }
    flowsCheck($mailsTo($ghost) === 0, 'e.2 six distinct addresses on it: no mail is attempted');

    // ─────────────────────────────────────────────────────────────────────
    flowsSection('f. The client address is the resolved one');
    // ─────────────────────────────────────────────────────────────────────
    $third = flowsUser($db, "lim{$run}f", 'standard', ['password' => $hash]);
    $email4 = (string) (flowsUserRow($db, $third)['email'] ?? '');
    for ($i = 1; $i <= 5; $i++) {
        $attempt($email4, 'wrong', $ip(60), ['X-Forwarded-For' => '198.51.100.' . $i]);
    }
    $r = $attempt($email4, $password, $ip(60), ['X-Forwarded-For' => '198.51.100.99']);
    flowsCheck($refusedAsLimited($r), 'f.1 a forwarding header sent by an untrusted peer does not open a fresh counter', json_encode($r));

    $fourth = flowsUser($db, "lim{$run}g", 'standard', ['password' => $hash]);
    $email5 = (string) (flowsUserRow($db, $fourth)['email'] ?? '');
    $v6 = static fn (int $host): string => '2001:db8:' . substr($run, 0, 4) . ':1::' . dechex($host);
    for ($i = 1; $i <= 5; $i++) {
        $attempt($email5, 'wrong', $v6($i));
    }
    $r = $attempt($email5, $password, $v6(999));
    flowsCheck($refusedAsLimited($r), 'f.2 IPv6 addresses of one /64 share the pair counter', json_encode($r));
    $r = $attempt($email5, $password, '2001:db8:' . substr($run, 0, 4) . ':2::1');
    flowsCheck($r['user'] === $fourth, 'f.3 another /64 is another address');

    // ─────────────────────────────────────────────────────────────────────
    flowsSection('g. Under mod_php the alarm does not hold the answer back');
    // ─────────────────────────────────────────────────────────────────────
    \App\Support\AfterResponse::useSapiForTests('apache2handler');
    try {
        $late = flowsUser($db, "lim{$run}h", 'standard', ['password' => $hash]);
        $email6 = (string) (flowsUserRow($db, $late)['email'] ?? '');
        for ($i = 1; $i <= 4; $i++) {
            $r = $attempt($email6, 'wrong', $ip(70 + $i));
        }
        flowsCheck(\App\Support\AfterResponse::pending() === 0 && ($r['headers']['Content-Length'] ?? null) === ['0'] && ($r['headers']['Connection'] ?? null) === ['close'],
            'g.1 a failure that queues nothing carries the same delimiting headers', json_encode($r['headers']));
        $r = $attempt($email6, 'wrong', $ip(75));
        $queuedHeaders = $r['headers'];
        flowsCheck(\App\Support\AfterResponse::pending() === 1 && $mailsTo($email6) === 0, 'g.2 the fifth distinct address queues the mail, not sent yet', 'pending=' . \App\Support\AfterResponse::pending() . ' mails=' . $mailsTo($email6));
        flowsCheck($refusedAsWrong($r) && ($r['headers']['Content-Length'] ?? null) === ['0'] && ($r['headers']['Connection'] ?? null) === ['close'],
            'g.3 the redirect carries Content-Length: 0 and Connection: close', json_encode($r['headers']));
        \App\Support\AfterResponse::flush();
        flowsCheck($mailsTo($email6) === 1, 'g.4 the flush after the answer sends the mail', 'mails=' . $mailsTo($email6));
        // The same sequence on an address that has no account: nothing is
        // ever queued, and the fifth refusal must look exactly the same.
        $ghost = "ghost{$run}g@example.invalid";
        for ($i = 1; $i <= 5; $i++) {
            $r = $attempt($ghost, 'wrong', $ip(80 + $i));
        }
        flowsCheck(\App\Support\AfterResponse::pending() === 0 && $r['headers'] == $queuedHeaders,
            'g.5 an address without an account gets the very same headers', json_encode($r['headers']) . ' vs ' . json_encode($queuedHeaders));
    } finally {
        \App\Support\AfterResponse::useSapiForTests(null);
    }
} catch (Throwable $e) {
    flowsCheck(false, 'uncaught ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    $sandbox['drop']();
    @unlink((string) $errorLog);
}

flowsFinish();
