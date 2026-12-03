<?php
declare(strict_types=1);

/**
 * A new registration attempt with the address of an existing, never verified
 * account mints a fresh verification link (RegistrationAttemptNotice::send()).
 * That must happen only for a registration that is really still in progress:
 *
 *   A. an account the administrator suspended (UsersController::update clears
 *      the pending verification token on any non-active state) must not get a
 *      new link — clicking it would flip the account back to "attivo";
 *   B. nor an account the administrator "deleted" (suspended for the history,
 *      token cleared, note "[ELIMINATO IL ...]");
 *   C. an account approved with "approve and send activation" (active,
 *      unverified, 7-day token) keeps its own link: an anonymous visitor
 *      cannot replace it with a 24-hour one;
 *   D. a real pending registration whose link expired still gets a new one
 *      (the M3a fix of flows-d1-profile-auth-flows stays green);
 *   E. when the mail with the new link does not go out (here every send
 *      fails: the sandbox SMTP is a closed port), a link the holder already
 *      had and that was still valid keeps working;
 *   F. when the mail goes out (a local fake SMTP server accepts it), the new
 *      link replaces the old one.
 *   G. the administrator suspends the account (clearing its token) after
 *      verifyEmail() has read the token and before it writes: the link must
 *      not activate the account — the write is bound to the token it read.
 *
 * In every case the visitor sees nothing different: send() is deferred after
 * the response and the registration answer is the same
 * (registration-no-enumeration.unit.php).
 *
 * Run: php tests/registration-notice-suspended-account.unit.php
 */

require __DIR__ . '/helpers/flows-d1-bootstrap.php';

use App\Controllers\RegistrationController;
use App\Support\I18n;
use App\Support\RateLimiter;
use App\Support\RegistrationAttemptNotice;
use Slim\Psr7\Response as SlimResponse;

$errorLog = tempnam(sys_get_temp_dir(), 'regnotice');
ini_set('error_log', (string) $errorLog);
putenv('PINAKES_E2E_BYPASS_RATE_LIMIT');
unset($_ENV['PINAKES_E2E_BYPASS_RATE_LIMIT']);
I18n::setLocale('it_IT');

$sandbox = flowsSandbox('regnotice', [
    'utenti', 'user_sessions', 'languages', 'system_settings', 'email_templates',
    'email_delivery_outbox', 'registrazione_campi', 'utenti_campi_valori',
]);
$db = $sandbox['db'];
// The scenario of the finding: no admin approval, so a verified link activates.
$db->query("INSERT INTO system_settings (category, setting_key, setting_value) VALUES ('registration', 'require_admin_approval', '0')");

$attempt = static function (int $userId) use ($db): array {
    $email = (string) (flowsUserRow($db, $userId)['email'] ?? '');
    RateLimiter::reset(RegistrationAttemptNotice::rateLimitKey($email));
    RegistrationAttemptNotice::send($db, $email);
    return flowsUserRow($db, $userId) ?? [];
};

try {
    flowsSection('A. Suspended by the administrator, never verified');
    $suspended = flowsUser($db, 'a1-susp', 'standard', [
        'stato' => 'sospeso', 'email_verificata' => '0', 'data_ultimo_accesso' => gmdate('Y-m-d H:i:s', time() - 86400 * 30),
    ]);
    $row = $attempt($suspended);
    flowsCheck(flowsIsNull($row, 'token_verifica_email'), 'A.1 no verification token is minted for a suspended account', (string) ($row['token_verifica_email'] ?? ''));
    $link = (string) ($row['token_verifica_email'] ?? 'no-link-was-sent');
    $r = \App\Support\ConfigStore::usingConnection($db, static fn () => (new RegistrationController())->verifyEmail(
        flowsRequest('GET', '/verifica-email', [], [], ['token' => $link]), new SlimResponse(), $db));
    flowsCheck((flowsUserRow($db, $suspended)['stato'] ?? '') === 'sospeso', 'A.2 the account stays suspended after the holder follows the mail', $r->getHeaderLine('Location'));

    flowsSection('B. "Deleted" by the administrator (suspended for the history)');
    $deleted = flowsUser($db, 'a1-del', 'standard', [
        'stato' => 'sospeso', 'email_verificata' => '0', 'note_utente' => "\n[ELIMINATO IL 2026-11-01 10:00:00]",
    ]);
    $row = $attempt($deleted);
    flowsCheck(flowsIsNull($row, 'token_verifica_email'), 'B.1 no verification token is minted for a deleted account', (string) ($row['token_verifica_email'] ?? ''));
    // Follow whatever link the attempt produced, as the holder would: with
    // approval off, a valid link would flip the account back to active.
    $link = (string) ($row['token_verifica_email'] ?? 'no-link-was-sent');
    $r = \App\Support\ConfigStore::usingConnection($db, static fn () => (new RegistrationController())->verifyEmail(
        flowsRequest('GET', '/verifica-email', [], [], ['token' => $link]), new SlimResponse(), $db));
    flowsCheck((flowsUserRow($db, $deleted)['stato'] ?? '') === 'sospeso', 'B.2 the account stays suspended after the holder follows the mail', $r->getHeaderLine('Location'));

    flowsSection('C. Approved with an activation link, not yet verified');
    $week = gmdate('Y-m-d H:i:s', time() + 7 * 86400);
    $approved = flowsUser($db, 'a1-appr', 'standard', [
        'stato' => 'attivo', 'email_verificata' => '0', 'token_verifica_email' => 'tok-approved', 'data_token_verifica' => $week,
    ]);
    $row = $attempt($approved);
    flowsCheck(($row['token_verifica_email'] ?? '') === 'tok-approved' && ($row['data_token_verifica'] ?? '') === $week,
        'C.1 the activation link sent by the administrator is left alone', (string) ($row['token_verifica_email'] ?? ''));

    flowsSection('D. A pending registration whose link expired');
    $pending = flowsUser($db, 'a1-pend', 'standard', [
        'stato' => 'sospeso', 'email_verificata' => '0', 'token_verifica_email' => 'old-token', 'data_token_verifica' => gmdate('Y-m-d H:i:s', time() - 3600),
    ]);
    $row = $attempt($pending);
    $token = (string) ($row['token_verifica_email'] ?? '');
    flowsCheck($token !== '' && $token !== 'old-token' && (string) ($row['data_token_verifica'] ?? '') > gmdate('Y-m-d H:i:s'),
        'D.1 still gets a new, valid link');

    flowsSection('E. The mail with the new link fails: the holder keeps a still-valid link');
    $validUntil = gmdate('Y-m-d H:i:s', time() + 6 * 3600);
    $holder = flowsUser($db, 'a1-keep', 'standard', [
        'stato' => 'sospeso', 'email_verificata' => '0', 'token_verifica_email' => 'tok-still-valid', 'data_token_verifica' => $validUntil,
    ]);
    $row = $attempt($holder);
    flowsCheck(($row['token_verifica_email'] ?? '') === 'tok-still-valid' && ($row['data_token_verifica'] ?? '') === $validUntil,
        'E.1 the link already mailed is left in place', (string) ($row['token_verifica_email'] ?? ''));
    $r = (new RegistrationController())->verifyEmail(flowsRequest('GET', '/verifica-email', [], [], ['token' => 'tok-still-valid']), new SlimResponse(), $db);
    flowsCheck((int) (flowsUserRow($db, $holder)['email_verificata'] ?? 0) === 1, 'E.2 … and still verifies the address', $r->getHeaderLine('Location'));

    flowsSection('F. The mail goes out: the new link replaces the old one');
    // A minimal SMTP server on a free local port, in its own process.
    $smtp = <<<'PHP'
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($server === false) { echo "error {$errstr}\n"; exit(1); }
        echo 'port ' . parse_url('tcp://' . stream_socket_get_name($server, false), PHP_URL_PORT) . "\n";
        while ($client = @stream_socket_accept($server, 60)) {
            fwrite($client, "220 fake ESMTP\r\n");
            $data = false;
            while (($line = fgets($client)) !== false) {
                if ($data) {
                    if (rtrim($line, "\r\n") === '.') { $data = false; fwrite($client, "250 queued\r\n"); echo "message\n"; }
                    continue;
                }
                $verb = strtoupper(substr(trim($line), 0, 4));
                if ($verb === 'EHLO' || $verb === 'HELO') { fwrite($client, "250 fake\r\n"); }
                elseif ($verb === 'DATA') { $data = true; fwrite($client, "354 go\r\n"); }
                elseif ($verb === 'QUIT') { fwrite($client, "221 bye\r\n"); break; }
                else { fwrite($client, "250 ok\r\n"); }
            }
            fclose($client);
        }
        PHP;
    $pipes = [];
    $server = proc_open([PHP_BINARY, '-r', $smtp], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $port = is_resource($server) ? (int) substr(trim((string) fgets($pipes[1])), 5) : 0;
    flowsCheck($port > 0, 'F.0 the local SMTP server listens', (string) $port);
    $db->query("UPDATE system_settings SET setting_value = '{$port}' WHERE category = 'email' AND setting_key = 'smtp_port'");
    try {
        $fresh = flowsUser($db, 'a1-fresh', 'standard', [
            'stato' => 'sospeso', 'email_verificata' => '0', 'token_verifica_email' => 'tok-replaced', 'data_token_verifica' => $validUntil,
        ]);
        $email = (string) (flowsUserRow($db, $fresh)['email'] ?? '');
        RateLimiter::reset(RegistrationAttemptNotice::rateLimitKey($email));
        $sent = RegistrationAttemptNotice::send($db, $email);
        $row = flowsUserRow($db, $fresh) ?? [];
        $token = (string) ($row['token_verifica_email'] ?? '');
        flowsCheck($sent, 'F.1 the mail is sent');
        flowsCheck($token !== '' && $token !== 'tok-replaced', 'F.2 a new link replaces the old one', $token);
        $r = (new RegistrationController())->verifyEmail(flowsRequest('GET', '/verifica-email', [], [], ['token' => $token]), new SlimResponse(), $db);
        flowsCheck((int) (flowsUserRow($db, $fresh)['email_verificata'] ?? 0) === 1, 'F.3 the new link verifies the address', $r->getHeaderLine('Location'));
    } finally {
        $db->query("UPDATE system_settings SET setting_value = '1' WHERE category = 'email' AND setting_key = 'smtp_port'");
        if (is_resource($server)) {
            proc_terminate($server);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($server);
        }
    }

    flowsSection('G. Suspended between the token read and the activation');
    $raced = flowsUser($db, 'g1-race', 'standard', ['stato' => 'sospeso', 'email_verificata' => '0']);
    $raceToken = 'tok-race-' . bin2hex(random_bytes(4));
    $db->query("UPDATE utenti SET token_verifica_email = '{$raceToken}', data_token_verifica = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 DAY) WHERE id = {$raced}");
    $s = hardeningDbSettings();
    $useSocket = $s['socket'] !== '' && file_exists($s['socket']);
    $racing = new class (
        $useSocket ? 'localhost' : ($s['host'] !== '' ? $s['host'] : '127.0.0.1'),
        $s['user'],
        $s['pass'],
        $sandbox['name'],
        $useSocket ? 0 : $s['port'],
        $useSocket ? $s['socket'] : null
    ) extends mysqli {
        public ?Closure $beforeActivation = null;
        public function prepare(string $query): mysqli_stmt|false
        {
            if ($this->beforeActivation !== null && preg_match('/^\s*UPDATE\s+utenti\s+SET\s+(stato|email_verificata)\b/i', $query) === 1) {
                $hook = $this->beforeActivation;
                $this->beforeActivation = null;
                $hook();
            }
            return parent::prepare($query);
        }
    };
    $racing->set_charset('utf8mb4');
    // What the administrator's suspension does to a pending registration:
    // the account stays 'sospeso' and its verification token is cleared.
    $racing->beforeActivation = static function () use ($db, $raced): void {
        $db->query("UPDATE utenti SET token_verifica_email = NULL, data_token_verifica = NULL WHERE id = {$raced}");
    };
    $r = \App\Support\ConfigStore::usingConnection($racing, static fn () => (new RegistrationController())->verifyEmail(
        flowsRequest('GET', '/verifica-email', [], [], ['token' => $raceToken]), new SlimResponse(), $racing));
    $row = flowsUserRow($db, $raced) ?? [];
    flowsCheck(($row['stato'] ?? '') === 'sospeso', 'G.1 the account stays suspended', (string) ($row['stato'] ?? '') . ' ' . $r->getHeaderLine('Location'));
    flowsCheck((int) ($row['email_verificata'] ?? 0) === 0, 'G.2 and unverified');
    flowsCheck(!str_contains($r->getHeaderLine('Location'), 'verified=1'), 'G.3 the holder is not told the address was verified', $r->getHeaderLine('Location'));
    $racing->close();
} finally {
    ($sandbox['drop'])();
    @unlink((string) $errorLog);
}

flowsFinish();
