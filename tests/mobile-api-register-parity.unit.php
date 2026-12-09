<?php
declare(strict_types=1);

/**
 * POST /api/v1/auth/register gives an app signup what the web form gives a
 * web signup, and tells an anonymous caller nothing about who is a member.
 *
 *   Card expiry (parity with RegistrationController)
 *   A. automatic_card_expiry on, default patron type of 365 days: the card
 *      expires after 365 days, the value the web expression yields.
 *   B. Feature off: the historical 5 years.
 *   C. Feature on, default type without a card duration: 5 years.
 *
 *   Consent audit trail (GDPR Art. 7, as the web logConsent())
 *   D. One consent_log row per app signup, with version, IP and user agent.
 *      Mail is failing in the sandbox (dead SMTP port): the row is still
 *      written, so a mail outage cannot skip it.
 *   E. No User-Agent: the row has user_agent NULL.
 *   F. consent_log missing (old install): the signup still answers 201.
 *   G. A rejected request writes no row.
 *
 *   No member enumeration
 *   H. A new address, the same address again and a pre-existing member all get
 *      the byte-identical 201 envelope; no 409, no user_id, no "already".
 *   I. Nothing is created or changed for the existing member.
 *   J. The fresh signup is real: suspended, unverified, with a token.
 *   K. A concurrent signup with the same email (duplicate key on INSERT)
 *      gets the same 201 and leaves a single row; a duplicate key on another
 *      column stays a generic 500, never an email-specific answer.
 *   L. Validation answers do not depend on the address being known.
 *   M. With the notice budget for an address exhausted, the answer is still
 *      the same 201 and no further notice is attempted.
 *   N. The OpenAPI document no longer lists a 409 for /auth/register.
 *   O. Where the SAPI can end the response early (AfterResponse finisher
 *      seam), the mails of a new signup and the holder notice run after it.
 *   P. Values the columns cannot store (telefono > 20 characters, counted
 *      as characters, not bytes): the same 422 invalid_field for a member and a new address, no
 *      account, no notice.
 *   Q. A known address reaches the INSERT like a new one and writes nothing.
 *   R. On the real engine, independent of the PHP checks: a column narrower
 *      than the value gives the identical 500 for a member and a new address.
 *   S. mod_php (AfterResponse apache2handler seam): both 201 answers carry
 *      Content-Length of the body and Connection: close, identical headers;
 *      the mail work runs on flush().
 *
 * DB: a disposable sandbox rebuilt from schema.sql (tests/helpers/
 *     hardening-sandbox-db.php; E2E_DB_* or .env), dropped at the end.
 * Run: php tests/mobile-api-register-parity.unit.php
 */

use App\Plugins\MobileApi\Controllers\AuthController;
use App\Support\ConfigStore;
use App\Support\Features;
use App\Support\PatronTypeAssignment;
use App\Support\RateLimiter;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\Response;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
require_once $root . '/tests/helpers/hardening-sandbox-db.php';

spl_autoload_register(static function (string $class) use ($root): void {
    $prefix = 'App\\Plugins\\MobileApi\\';
    if (str_starts_with($class, $prefix)) {
        $file = $root . '/storage/plugins/mobile-api/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    }
});

/**
 * Runs $action once, just before the first statement matching $pattern is
 * prepared on this connection.
 */
final class RegisterInterferingDb extends mysqli
{
    private ?string $pattern = null;
    /** @var (callable(): void)|null */
    private $action = null;

    public function before(string $pattern, callable $action): void
    {
        $this->pattern = $pattern;
        $this->action = $action;
    }

    public function prepare(string $query): mysqli_stmt|false
    {
        if ($this->pattern !== null && $this->action !== null && preg_match($this->pattern, $query) === 1) {
            $action = $this->action;
            $this->pattern = null;
            $this->action = null;
            $action();
        }
        return parent::prepare($query);
    }
}

$passed = 0;
$failed = 0;
$check = static function (bool $ok, string $label) use (&$passed, &$failed): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $label . PHP_EOL;
    $ok ? $passed++ : $failed++;
};

echo "N. OpenAPI contract\n";
$openApi = (string) file_get_contents($root . '/storage/plugins/mobile-api/src/Controllers/OpenApiController.php');
$registerBlock = '';
if (preg_match("~'/auth/register' => \[(.*?)'/auth/registration-fields'~s", $openApi, $m) === 1) {
    $registerBlock = $m[1];
}
$check($registerBlock !== '' && !str_contains($registerBlock, "'409'"), '/auth/register documents no 409');

$sandbox = hardeningSandboxDb('mregparity');
if ($sandbox === null) {
    if (getenv('CI_STRICT_TESTS') === '1') {
        fwrite(STDERR, "FAIL: no database configured (CI_STRICT_TESTS=1 forbids skipping)\n");
        exit(1);
    }
    echo "SKIP: no database configured\n";
    exit($failed === 0 ? 0 : 1);
}

// The controller's connection: a second handle on the same sandbox that can
// run an action just before a given statement is prepared.
$s = hardeningDbSettings();
$db = $s['socket'] !== '' && file_exists($s['socket'])
    ? new RegisterInterferingDb('localhost', $s['user'], $s['pass'], $sandbox['name'], 0, $s['socket'])
    : new RegisterInterferingDb($s['host'] !== '' ? $s['host'] : '127.0.0.1', $s['user'], $s['pass'], $sandbox['name'], $s['port']);
$db->set_charset('utf8mb4');
$other = $sandbox['db'];

// Mail and error output go to a scratch log: the sandbox SMTP points at a
// closed port, so every send fails fast and EmailService logs the recipient.
$errorLog = tempnam(sys_get_temp_dir(), 'mregparity');
ini_set('error_log', (string) $errorLog);

register_shutdown_function(static function () use ($sandbox, $db, $errorLog): void {
    Features::resetOverrides();
    \App\Support\AfterResponse::useFinisherForTests(null);
    \App\Support\AfterResponse::useSapiForTests(null);
    try {
        $db->close();
    } catch (\Throwable) {
    }
    ($sandbox['drop'])();
    @unlink((string) $errorLog);
});

$other->query("INSERT INTO system_settings (category, setting_key, setting_value) VALUES
    ('mobile_api', 'enabled', '1'),
    ('email', 'type', 'smtp'), ('email', 'smtp_host', '127.0.0.1'), ('email', 'smtp_port', '1'),
    ('email', 'smtp_security', ''), ('email', 'from_email', 'library@example.test')");

$run = 'mrp' . bin2hex(random_bytes(3));
$password = 'Parity-Test-9';

/**
 * @param array<string, mixed> $overrides
 * @param array<string, string> $server
 * @return array{status: int, body: array<string, mixed>, raw: string, headers: array<string, array<int, string>>}
 */
$register = static function (string $email, array $overrides = [], array $server = ['REMOTE_ADDR' => '203.0.113.7', 'HTTP_USER_AGENT' => 'PinakesApp/1.10 (test)']) use ($db, $password): array {
    $body = array_merge([
        'nome' => 'Parity',
        'cognome' => 'Reader',
        'email' => $email,
        'telefono' => '0123456',
        'indirizzo' => 'Via Test 1',
        'password' => $password,
        'password_confirm' => $password,
        'privacy_acceptance' => true,
    ], $overrides);
    $request = (new ServerRequestFactory())->createServerRequest('POST', 'https://library.example/api/v1/auth/register', $server)
        ->withHeader('Content-Type', 'application/json')
        ->withBody((new StreamFactory())->createStream((string) json_encode($body)));
    $response = ConfigStore::usingConnection($db, static fn () => (new AuthController($db))->register($request, new Response()));
    $response->getBody()->rewind();
    $raw = (string) $response->getBody();
    return ['status' => $response->getStatusCode(), 'body' => (array) json_decode($raw, true), 'raw' => $raw, 'headers' => $response->getHeaders()];
};
$scalar = static function (string $sql) use ($other): mixed {
    $row = $other->query($sql)->fetch_row();
    return $row === null ? null : $row[0];
};
$rowOf = static function (string $email) use ($other): ?array {
    $stmt = $other->prepare('SELECT * FROM utenti WHERE email = ?');
    $stmt->bind_param('s', $email);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row;
};
$consentRows = static function (int $userId) use ($other): array {
    return $other->query("SELECT consent_type, consent_given, consent_version, ip_address, user_agent FROM consent_log WHERE utente_id = {$userId}")->fetch_all(MYSQLI_ASSOC);
};
$fiveYears = gmdate('Y-m-d', (int) strtotime('+5 years'));

echo "A-C. Card expiry follows the default patron type\n";
$other->query("INSERT INTO tipologie_lettore (codice, nome, predefinita, ordinamento, attiva, durata_tessera_giorni) VALUES ('std', 'Standard', 1, 0, 1, 365)");
$defaultType = (int) $other->insert_id;
Features::override('circulation_rules', true);
Features::override('automatic_card_expiry', true);
$webExpiry = PatronTypeAssignment::automaticCardExpiry($db, null) ?? gmdate('Y-m-d', strtotime('+5 years'));
$a = $register("{$run}-a@example.test");
$aRow = $rowOf("{$run}-a@example.test");
$check($a['status'] === 201, 'A. signup answers 201');
$check($aRow !== null && $aRow['data_scadenza_tessera'] === PatronTypeAssignment::todayPlus(365), 'A. the card expires after the default type\'s 365 days (' . var_export($aRow['data_scadenza_tessera'] ?? null, true) . ')');
$check($aRow !== null && $aRow['data_scadenza_tessera'] !== $fiveYears, 'A. and not after 5 years');
$check($aRow !== null && $aRow['data_scadenza_tessera'] === $webExpiry, 'A. same value as the web registration expression');

Features::override('automatic_card_expiry', false);
$register("{$run}-b@example.test");
$check(($rowOf("{$run}-b@example.test")['data_scadenza_tessera'] ?? null) === $fiveYears, 'B. feature off: 5 years');

Features::override('automatic_card_expiry', true);
$other->query("UPDATE tipologie_lettore SET durata_tessera_giorni = NULL WHERE id = {$defaultType}");
$register("{$run}-c@example.test");
$check(($rowOf("{$run}-c@example.test")['data_scadenza_tessera'] ?? null) === $fiveYears, 'C. default type without a card duration: 5 years');
Features::resetOverrides();

echo "D-G. Consent audit trail\n";
$aId = (int) ($aRow['id'] ?? 0);
$aConsent = $consentRows($aId);
$check(count($aConsent) === 1, 'D. exactly one consent_log row for the new account (mail failing in the sandbox)');
$check(($aConsent[0] ?? []) === [
    'consent_type' => 'privacy_policy',
    'consent_given' => '1',
    'consent_version' => (string) ($aRow['privacy_policy_version'] ?? ''),
    'ip_address' => '203.0.113.7',
    'user_agent' => 'PinakesApp/1.10 (test)',
], 'D. privacy_policy, given, same version as the account, IP and user agent of the request');

$register("{$run}-e@example.test", [], ['REMOTE_ADDR' => '203.0.113.8']);
$eConsent = $consentRows((int) ($rowOf("{$run}-e@example.test")['id'] ?? 0));
$check(count($eConsent) === 1 && $eConsent[0]['user_agent'] === null && $eConsent[0]['ip_address'] === '203.0.113.8', 'E. no User-Agent: the row has user_agent NULL');

$other->query('RENAME TABLE consent_log TO consent_log_off');
$f = $register("{$run}-f@example.test");
$other->query('RENAME TABLE consent_log_off TO consent_log');
$check($f['status'] === 201 && $rowOf("{$run}-f@example.test") !== null, 'F. consent_log missing: still 201 and the account exists');

$countConsent = static fn (): int => (int) $scalar('SELECT COUNT(*) FROM consent_log');
$before = $countConsent();
$g = $register("{$run}-g@example.test", ['privacy_acceptance' => false]);
$check($g['status'] === 422 && $countConsent() === $before && $rowOf("{$run}-g@example.test") === null, 'G. privacy refused: 422, no account, no consent row');

echo "H-J. The same answer for known and unknown addresses\n";
$memberEmail = "{$run}-member@example.test";
$memberId = hardeningSeedUser($db, $memberEmail, 'Member-Pass-1');
$other->query("INSERT INTO registrazione_campi (etichetta, tipo, obbligatorio, attivo, ordine) VALUES ('Parity field', 'text', 0, 1, 0)");
$fieldId = (int) $other->insert_id;
$memberBefore = $rowOf($memberEmail);
$consentBefore = $countConsent();
$valuesBefore = (int) $scalar("SELECT COUNT(*) FROM utenti_campi_valori WHERE utente_id = {$memberId}");

$fresh = $register("{$run}-new1@example.test", ['custom_fields' => [(string) $fieldId => 'x']]);
$again = $register("{$run}-new1@example.test", ['custom_fields' => [(string) $fieldId => 'x']]);
$known = $register($memberEmail, ['custom_fields' => [(string) $fieldId => 'x']]);
$check($fresh['status'] === 201 && $again['status'] === 201 && $known['status'] === 201, 'H. all three answer 201');
$check($fresh['raw'] === $again['raw'] && $fresh['raw'] === $known['raw'], 'H. the three envelopes are byte-identical');
$leaks = false;
foreach ([$fresh, $again, $known] as $r) {
    $leaks = $leaks || str_contains($r['raw'], 'email_exists') || stripos($r['raw'], 'already') !== false
        || str_contains($r['raw'], 'Esiste già') || str_contains($r['raw'], 'user_id') || $r['body']['error'] !== null;
}
$check(!$leaks, 'H. no email_exists, no "already", no user_id, error null');

$memberAfter = $rowOf($memberEmail);
$check((int) $scalar("SELECT COUNT(*) FROM utenti WHERE email = '{$memberEmail}'") === 1, 'I. still a single row for the member');
$check($memberAfter === $memberBefore, 'I. the member row is byte-identical (password, stato, card, token, privacy)');
$check((int) $scalar("SELECT COUNT(*) FROM utenti_campi_valori WHERE utente_id = {$memberId}") === $valuesBefore, 'I. no custom field value added to the member');
$check($countConsent() === $consentBefore + 1, 'I. only the fresh signup wrote a consent row');
$check((int) $scalar("SELECT COUNT(*) FROM utenti WHERE email = '{$run}-new1@example.test'") === 1, 'I. the repeated signup did not create a second account');
$noticeLogged = static fn (string $email): int => substr_count((string) file_get_contents((string) $errorLog), 'Failed to send email to ' . \App\Support\EmailService::logTag($email));
$check($noticeLogged($memberEmail) === 1, 'I. one notice was attempted to the existing member');

$new1 = $rowOf("{$run}-new1@example.test");
$check($new1 !== null && $new1['stato'] === 'sospeso' && (int) $new1['email_verificata'] === 0 && (string) $new1['token_verifica_email'] !== '', 'J. the fresh account is suspended, unverified, with a verification token');

echo "K. Duplicate key on INSERT\n";
$raceEmail = "{$run}-race@example.test";
$db->before('/INSERT INTO utenti/', static function () use ($other, $raceEmail): void {
    hardeningSeedUser($other, $raceEmail, 'Race-Pass-1');
});
$race = $register($raceEmail);
$check($race['status'] === 201 && $race['raw'] === $fresh['raw'], 'K. a concurrent signup with the same email gets the same 201 envelope');
$check((int) $scalar("SELECT COUNT(*) FROM utenti WHERE email = '{$raceEmail}'") === 1, 'K. a single row for that email');

// A duplicate key that is not the email (in production: a card-code
// collision): a trigger raises the same errno 1062 for this one name.
$other->query("CREATE TRIGGER tmp_parity_clash BEFORE INSERT ON utenti FOR EACH ROW
    BEGIN
        IF NEW.nome = 'ParityClash' THEN
            SIGNAL SQLSTATE '23000' SET MESSAGE_TEXT = 'Duplicate entry for key codice_tessera', MYSQL_ERRNO = 1062;
        END IF;
    END");
$clash = $register("{$run}-other@example.test", ['nome' => 'ParityClash']);
$other->query('DROP TRIGGER tmp_parity_clash');
$check($clash['status'] === 500 && ($clash['body']['error']['code'] ?? null) === 'internal_error', 'K. a duplicate on another column is a generic 500 (got ' . $clash['status'] . ')');
$check($rowOf("{$run}-other@example.test") === null, 'K. and no account was created');

echo "L. Validation does not depend on the address\n";
$weakKnown = $register($memberEmail, ['password' => 'weakpassword', 'password_confirm' => 'weakpassword']);
$weakFresh = $register("{$run}-weak@example.test", ['password' => 'weakpassword', 'password_confirm' => 'weakpassword']);
$check($weakKnown['status'] === 422 && ($weakKnown['body']['error']['code'] ?? null) === 'weak_password' && $weakKnown['raw'] === $weakFresh['raw'], 'L. weak password: the same 422 weak_password for a member and a new address');

echo "M. Notice budget\n";
$budgetEmail = "{$run}-budget@example.test";
hardeningSeedUser($db, $budgetEmail, 'Budget-Pass-1');
for ($i = 0; $i < 5; $i++) {
    RateLimiter::isLimited('register_notice:' . strtolower($budgetEmail), 3, 86400);
}
$budget = $register($budgetEmail);
$check($budget['status'] === 201 && $budget['raw'] === $fresh['raw'], 'M. budget exhausted: still the same 201 envelope');
$check($noticeLogged($budgetEmail) === 0, 'M. and no notice is attempted');
$check(\App\Support\RegistrationAttemptNotice::rateLimitKey($budgetEmail) === 'register_notice:' . strtolower($budgetEmail),
    'M. the app spends the budget of the shared RegistrationAttemptNotice key (one budget with the web form)');

echo "O. Mail work runs after the answer where the SAPI can end it early\n";
$finishes = 0;
\App\Support\AfterResponse::useFinisherForTests(static function () use (&$finishes): void {
    $finishes++;
});
$lateEmail = "{$run}-late@example.test";
$lateMember = "{$run}-latemember@example.test";
hardeningSeedUser($db, $lateMember, 'Late-Pass-1');
$lateNew = $register($lateEmail);
$lateKnown = $register($lateMember);
$check($lateNew['raw'] === $fresh['raw'] && $lateKnown['raw'] === $fresh['raw'], 'O. both answered with the same 201 envelope');
$check(\App\Support\AfterResponse::pending() === 2 && $rowOf($lateEmail) !== null, 'O. the new account is written, the mails and the notice are queued');
$check($noticeLogged($lateEmail) === 0 && $noticeLogged($lateMember) === 0 && $finishes === 0, 'O. no mail attempted before the response ends');
\App\Support\AfterResponse::flush();
// No trusted host is configured here, so the registrant's verification
// mail is suppressed by design; the holder notice is the one to see.
$check($finishes === 1 && \App\Support\AfterResponse::pending() === 0 && $noticeLogged($lateMember) === 1, 'O. after the response: the queue ran and the holder notice was attempted');
\App\Support\AfterResponse::useFinisherForTests(null);

echo "P. Values the columns cannot store: one answer for both\n";
$pMember = "{$run}-pmember@example.test";
hardeningSeedUser($db, $pMember, 'Pm-Pass-1');
$pMemberBefore = $rowOf($pMember);
$pUsers = (int) $scalar('SELECT COUNT(*) FROM utenti');
$i = 0;
foreach (['telefono of 21 characters' => ['telefono' => str_repeat('1', 21)], 'telefono of 21 multibyte characters' => ['telefono' => str_repeat('é', 21)]] as $label => $override) {
    $i++;
    $pNewEmail = "{$run}-pnew{$i}@example.test";
    $pKnown = $register($pMember, $override);
    $pNew = $register($pNewEmail, $override);
    $check($pKnown['status'] === 422 && ($pKnown['body']['error']['code'] ?? null) === 'invalid_field' && $pKnown['raw'] === $pNew['raw'],
        "P. {$label}: the same 422 invalid_field for a member and a new address");
    $check($rowOf($pNewEmail) === null, "P. {$label}: no account for the new address");
}
$check((int) $scalar('SELECT COUNT(*) FROM utenti') === $pUsers && $rowOf($pMember) === $pMemberBefore, 'P. no account created, the member row is byte-identical');
$check($noticeLogged($pMember) === 0, 'P. no notice to the member');
$pOk = $register("{$run}-pok@example.test", ['telefono' => str_repeat('é', 20)]);
$check($pOk['status'] === 201 && ($rowOf("{$run}-pok@example.test")['telefono'] ?? null) === str_repeat('é', 20), 'P. positive control: a 20-character multibyte phone registers');
// Section R narrows the column: this row's 20-character phone would not fit.
$other->query("UPDATE utenti SET telefono = NULL WHERE email = '{$run}-pok@example.test'");

echo "Q. A known address reaches the INSERT and writes nothing\n";
$qMember = "{$run}-qmember@example.test";
$qMemberId = hardeningSeedUser($db, $qMember, 'Qm-Pass-1');
$qBefore = $rowOf($qMember);
$qConsent = $countConsent();
$qInserts = 0;
$db->before('/INSERT INTO utenti \(/', static function () use (&$qInserts): void {
    $qInserts++;
});
$q = $register($qMember, ['custom_fields' => [(string) $fieldId => 'x']]);
$check($qInserts === 1, 'Q. the INSERT was attempted for the known address');
$check($q['status'] === 201 && $q['raw'] === $fresh['raw'], 'Q. the same 201 envelope as a new signup');
$check($rowOf($qMember) === $qBefore && $countConsent() === $qConsent
    && (int) $scalar("SELECT COUNT(*) FROM utenti_campi_valori WHERE utente_id = {$qMemberId}") === 0,
    'Q. member row byte-identical, no consent row, no custom field value');
$check($noticeLogged($qMember) === 1, 'Q. one notice to the member');

echo "R. A column error on the real engine: one answer for both\n";
$rMember = "{$run}-rmember@example.test";
hardeningSeedUser($db, $rMember, 'Rm-Pass-1');
$rNewEmail = "{$run}-rnew@example.test";
$rMode = (string) $db->query('SELECT @@SESSION.sql_mode')->fetch_row()[0];
$rUsers = (int) $scalar('SELECT COUNT(*) FROM utenti');
try {
    $db->query("SET SESSION sql_mode = 'STRICT_TRANS_TABLES'");
    $other->query('ALTER TABLE utenti MODIFY telefono VARCHAR(10) COLLATE utf8mb4_unicode_ci DEFAULT NULL');
    $rKnown = $register($rMember, ['telefono' => str_repeat('2', 15)]);
    $rNew = $register($rNewEmail, ['telefono' => str_repeat('2', 15)]);
} finally {
    $other->query('ALTER TABLE utenti MODIFY telefono VARCHAR(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL');
    $db->query("SET SESSION sql_mode = '" . $db->real_escape_string($rMode) . "'");
}
$check($rKnown['status'] === 500 && ($rKnown['body']['error']['code'] ?? null) === 'internal_error' && $rKnown['raw'] === $rNew['raw'],
    'R. a phone longer than the column: the same 500 for a member and a new address (got ' . $rKnown['status'] . ' / ' . $rNew['status'] . ')');
$check($rowOf($rNewEmail) === null && (int) $scalar('SELECT COUNT(*) FROM utenti') === $rUsers && $noticeLogged($rMember) === 0, 'R. no account, no notice');

echo "S. mod_php: the answer announces its end, the mail work runs after it\n";
\App\Support\AfterResponse::useSapiForTests('apache2handler');
$sNewEmail = "{$run}-snew@example.test";
$sMember = "{$run}-smember@example.test";
hardeningSeedUser($db, $sMember, 'Sm-Pass-1');
$sNew = $register($sNewEmail);
$sKnown = $register($sMember);
$check($sNew['status'] === 201 && $sNew['raw'] === $fresh['raw'] && $sKnown['raw'] === $fresh['raw'], 'S. both answered with the same 201 envelope');
$check(($sNew['headers']['Content-Length'] ?? null) === [(string) strlen($sNew['raw'])] && ($sNew['headers']['Connection'] ?? null) === ['close'],
    'S. Content-Length is the body size, Connection: close');
$check($sNew['headers'] === $sKnown['headers'], 'S. identical header sets for a new and a known address');
$check(\App\Support\AfterResponse::pending() === 2 && $noticeLogged($sMember) === 0, 'S. the mails and the notice are queued, nothing sent yet');
\App\Support\AfterResponse::flush();
$check(\App\Support\AfterResponse::pending() === 0 && $noticeLogged($sMember) === 1, 'S. after flush(): the holder notice was attempted');
\App\Support\AfterResponse::useSapiForTests(null);
ignore_user_abort(false);
$check(!isset($fresh['headers']['Content-Length']) && !isset($fresh['headers']['Connection']), 'S. under the plain CLI finalize() added nothing');

echo PHP_EOL . ($failed === 0 ? "ALL {$passed} PASS" : "{$failed} FAIL, {$passed} PASS") . PHP_EOL;
exit($failed === 0 ? 0 : 1);
