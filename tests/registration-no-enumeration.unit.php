<?php
declare(strict_types=1);

/**
 * The public web registration form (RegistrationController::register) tells
 * an anonymous visitor nothing about who is a member, neither in the answer
 * nor in its timing.
 *
 *   A. A new address registers: 302 to the success page, one suspended,
 *      unverified account with a token, one consent row, one mail attempt.
 *   B. An address that already has an account gets the identical status,
 *      Location and headers; nothing is created or changed; its holder gets
 *      exactly one notice (RegistrationAttemptNotice).
 *   C. The same new address twice: the second answer is identical, one row.
 *   D. A new address with a codice fiscale another member already has keeps
 *      the generic ?error=already_registered, creates nothing and mails
 *      nobody (neither the address nor the CF holder).
 *   E. A concurrent signup with the same email (duplicate key on the INSERT)
 *      is answered like a success, one row, one notice.
 *   F. The notice is limited to 3 per address per day (shared key), and
 *      none is sent once the budget is spent; the answer never changes.
 *   G. Validation answers do not depend on the address being known.
 *   H. With a finishing SAPI (AfterResponse finisher seam) both paths answer
 *      before any mail is attempted; the account and consent rows of the new
 *      signup are already written; the mails go out on flush().
 *   I. Source pins: hash before any query, no early answer for a known
 *      address, deferred side effects, the shared notice used by the web
 *      form and the app API.
 *   J. A taken tax code: the same generic answer for a known and a new address.
 *   K. The notice goes to the stored spelling of the address.
 *   L. Values the columns cannot store (telefono > 20 characters, cod_fiscale
 *      > 16, an impossible or malformed birth date): the same ?error=invalid_field
 *      for a known and a new address, no account, no notice.
 *   M. A known address reaches the INSERT like a new one (the duplicate on
 *      the email is what tells them apart), and still writes nothing.
 *   N. On the real engine, independent of the PHP checks: a column narrower
 *      than the value gives the identical ?error=db for a known and a new
 *      address (the column error comes before the duplicate key).
 *   P. mod_php (AfterResponse apache2handler seam): both answers carry the
 *      same Content-Length: 0 and Connection: close, the mail work is queued
 *      and runs on flush().
 *
 * Mail: the sandbox SMTP points at a closed port, so every send fails fast and
 * EmailService logs "Failed to send email to <tag>" (EmailService::logTag()) to error_log, which
 * this test redirects to a scratch file and counts.
 *
 * DB: a disposable sandbox rebuilt from schema.sql (tests/helpers/
 *     hardening-sandbox-db.php; E2E_DB_* or .env), dropped at the end.
 * Run: php tests/registration-no-enumeration.unit.php
 */

use App\Controllers\RegistrationController;
use App\Support\AfterResponse;
use App\Support\ConfigStore;
use App\Support\RateLimiter;
use App\Support\RegistrationAttemptNotice;
use App\Support\RouteTranslator;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
require_once $root . '/tests/helpers/hardening-sandbox-db.php';

/**
 * Runs $action once, just before the first statement matching $pattern is
 * prepared on this connection.
 */
final class WebRegisterInterferingDb extends mysqli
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

echo "I. Source pins\n";
$web = (string) file_get_contents($root . '/app/Controllers/RegistrationController.php');
$registerSrc = substr($web, (int) strpos($web, 'public function register('));
$registerBody = substr($registerSrc, 0, (int) strpos($registerSrc, 'private function answerExistingAccount('));
$hashAt = strpos($registerBody, 'password_hash(');
$taxAt = strpos($registerBody, 'SELECT 1 FROM utenti WHERE cod_fiscale');
$insertAt = strpos($registerBody, 'INSERT INTO utenti (');
$check($hashAt !== false && $taxAt !== false && $insertAt !== false && $hashAt < $taxAt && $taxAt < $insertAt, 'I. web: the password is hashed before any query, the tax code check precedes the INSERT');
$answerAt = strpos($registerBody, '$this->answerExistingAccount(');
$check(!str_contains($registerBody, 'SELECT id FROM utenti WHERE email') && !str_contains($registerBody, '$emailTaken')
    && $answerAt !== false && $answerAt > $insertAt, 'I. web: no email lookup and no existing-account answer before the INSERT');
$check(!str_contains($registerSrc, "'?error=already_registered')->withStatus(302);\n        }\n\n        \$codice_tessera"), 'I. web: no early already_registered answer for a known email');
$check(str_contains($web, 'AfterResponse::defer') && str_contains($web, 'RegistrationAttemptNotice::send'), 'I. web: side effects deferred, shared notice used');
$deferAt = strpos($registerSrc, 'AfterResponse::defer(');
$pendingAt = strpos($registerSrc, 'sendUserRegistrationPending(');
$check($deferAt !== false && $pendingAt !== false && $deferAt < $pendingAt, 'I. web: the registration mails are inside a deferred closure');
$app = (string) file_get_contents($root . '/storage/plugins/mobile-api/src/Controllers/AuthController.php');
$check(!str_contains($app, 'function existingAccountNotice') && !str_contains($app, 'function notifyExistingAccountOfRegistrationAttempt')
    && str_contains($app, 'RegistrationAttemptNotice::send') && str_contains($app, 'AfterResponse::defer'),
    'I. app API: no private copy of the notice, uses the shared one and defers');

$sandbox = hardeningSandboxDb('wregenum');
if ($sandbox === null) {
    if (getenv('CI_STRICT_TESTS') === '1') {
        fwrite(STDERR, "FAIL: no database configured (CI_STRICT_TESTS=1 forbids skipping)\n");
        exit(1);
    }
    echo "SKIP: no database configured\n";
    exit($failed === 0 ? 0 : 1);
}

$s = hardeningDbSettings();
$db = $s['socket'] !== '' && file_exists($s['socket'])
    ? new WebRegisterInterferingDb('localhost', $s['user'], $s['pass'], $sandbox['name'], 0, $s['socket'])
    : new WebRegisterInterferingDb($s['host'] !== '' ? $s['host'] : '127.0.0.1', $s['user'], $s['pass'], $sandbox['name'], $s['port']);
$db->set_charset('utf8mb4');
$other = $sandbox['db'];

$errorLog = tempnam(sys_get_temp_dir(), 'wregenum');
ini_set('error_log', (string) $errorLog);

// A trusted host, so the registrant's verification mail is actually sent
// (without one it is suppressed, see security-audit-registration-verify-link).
$savedCanonical = getenv('APP_CANONICAL_URL');
putenv('APP_CANONICAL_URL=https://library.example');
$_ENV['APP_CANONICAL_URL'] = 'https://library.example';

register_shutdown_function(static function () use ($sandbox, $db, $errorLog, $savedCanonical): void {
    AfterResponse::useFinisherForTests(null);
    AfterResponse::useSapiForTests(null);
    if ($savedCanonical === false) {
        putenv('APP_CANONICAL_URL');
        unset($_ENV['APP_CANONICAL_URL']);
    } else {
        putenv('APP_CANONICAL_URL=' . $savedCanonical);
    }
    try {
        $db->close();
    } catch (\Throwable) {
    }
    ($sandbox['drop'])();
    @unlink((string) $errorLog);
});

$other->query("INSERT INTO system_settings (category, setting_key, setting_value) VALUES
    ('email', 'type', 'smtp'), ('email', 'smtp_host', '127.0.0.1'), ('email', 'smtp_port', '1'),
    ('email', 'smtp_security', ''), ('email', 'from_email', 'library@example.test')");

$run = 'wre' . bin2hex(random_bytes(3));
$password = 'Enum-Test-9x';

/**
 * @param array<string, mixed> $overrides
 * @return array{status: int, location: string, headers: array<string, array<int, string>>}
 */
$register = static function (string $email, array $overrides = []) use ($db, $password): array {
    $form = array_merge([
        'nome' => 'Enum',
        'cognome' => 'Reader',
        'email' => $email,
        'telefono' => '0123456',
        'indirizzo' => 'Via Test 1',
        'password' => $password,
        'password_confirm' => $password,
        'privacy_acceptance' => '1',
    ], $overrides);
    $request = (new ServerRequestFactory())
        ->createServerRequest('POST', 'https://library.example/registrati', ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_USER_AGENT' => 'EnumTest/1.0'])
        ->withParsedBody($form);
    $response = ConfigStore::usingConnection($db, static fn () => (new RegistrationController())->register($request, new Response(), $db));
    return [
        'status' => $response->getStatusCode(),
        'location' => $response->getHeaderLine('Location'),
        'headers' => $response->getHeaders(),
    ];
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
$countRows = static fn (string $email): int => (int) $scalar("SELECT COUNT(*) FROM utenti WHERE email = '" . $other->real_escape_string($email) . "'");
$countConsent = static fn (): int => (int) $scalar('SELECT COUNT(*) FROM consent_log');
$sends = static fn (string $email): int => substr_count((string) file_get_contents((string) $errorLog), 'Failed to send email to ' . \App\Support\EmailService::logTag($email));
$success = RouteTranslator::route('register_success');

echo "A. A new address registers\n";
$newEmail = "{$run}-new@example.test";
RateLimiter::reset(RegistrationAttemptNotice::rateLimitKey($newEmail));
$consent0 = $countConsent();
$a = $register($newEmail);
$aRow = $rowOf($newEmail);
$check($a['status'] === 302 && $a['location'] === $success, 'A. 302 to the success page (' . $a['location'] . ')');
$check($aRow !== null && $aRow['stato'] === 'sospeso' && (int) $aRow['email_verificata'] === 0 && (string) $aRow['token_verifica_email'] !== '', 'A. one suspended, unverified account with a token');
$check($countConsent() === $consent0 + 1, 'A. one consent row');
$check($sends($newEmail) === 1, 'A. one mail attempted to the registrant (got ' . $sends($newEmail) . ')');

echo "B. An address that already has an account\n";
$memberEmail = "{$run}-member@example.test";
$memberId = hardeningSeedUser($db, $memberEmail, 'Member-Pass-1');
RateLimiter::reset(RegistrationAttemptNotice::rateLimitKey($memberEmail));
$other->query("INSERT INTO registrazione_campi (etichetta, tipo, obbligatorio, attivo, ordine) VALUES ('Enum field', 'text', 0, 1, 0)");
$fieldId = (int) $other->insert_id;
$memberBefore = $rowOf($memberEmail);
$consent1 = $countConsent();
$users1 = (int) $scalar('SELECT COUNT(*) FROM utenti');
$b = $register($memberEmail, ['custom_field' => [(string) $fieldId => 'x']]);
$check($b['status'] === $a['status'] && $b['location'] === $a['location'], 'B. the same status and Location as a new signup');
$check(array_keys($b['headers']) === array_keys($a['headers']) && $b['headers'] === $a['headers'], 'B. the same set of headers, byte-identical');
$check(stripos($b['location'], 'already') === false && stripos($b['location'], 'error') === false, 'B. no "already" or error in the Location');
$check($rowOf($memberEmail) === $memberBefore, 'B. the member row is byte-identical');
$check($countRows($memberEmail) === 1 && (int) $scalar('SELECT COUNT(*) FROM utenti') === $users1, 'B. no account created');
$check($countConsent() === $consent1, 'B. no consent row');
$check((int) $scalar("SELECT COUNT(*) FROM utenti_campi_valori WHERE utente_id = {$memberId}") === 0, 'B. no custom field value for the member');
$check($sends($memberEmail) === 1, 'B. exactly one notice attempted to the holder (got ' . $sends($memberEmail) . ')');

echo "C. The same new address twice\n";
$c = $register($newEmail);
$check($c === $a, 'C. the second answer is identical to the first');
$check($countRows($newEmail) === 1, 'C. still one row');

echo "D. Duplicate codice fiscale with a new address\n";
$cfHolder = "{$run}-cf@example.test";
hardeningSeedUser($db, $cfHolder, 'Cf-Pass-1', 'standard', ['cod_fiscale' => 'RSSMRA80A01H501U']);
$cfNew = "{$run}-cfnew@example.test";
$d = $register($cfNew, ['cod_fiscale' => 'rssmra80a01h501u']);
$check($d['status'] === 302 && str_ends_with($d['location'], '?error=already_registered'), 'D. the generic ?error=already_registered (' . $d['location'] . ')');
$check($rowOf($cfNew) === null, 'D. no account for that address');
$check($sends($cfNew) === 0 && $sends($cfHolder) === 0, 'D. nothing mailed to the address or to the CF holder');

echo "E. Concurrent signup with the same email\n";
$raceEmail = "{$run}-race@example.test";
RateLimiter::reset(RegistrationAttemptNotice::rateLimitKey($raceEmail));
$db->before('/INSERT INTO utenti/', static function () use ($other, $raceEmail): void {
    hardeningSeedUser($other, $raceEmail, 'Race-Pass-1');
});
$e = $register($raceEmail);
$check($e['status'] === $a['status'] && $e['location'] === $a['location'], 'E. answered like a success');
$check($countRows($raceEmail) === 1, 'E. a single row');
$check($sends($raceEmail) === 1, 'E. one notice attempted to the holder (got ' . $sends($raceEmail) . ')');

echo "F. Notice budget\n";
$budgetEmail = "{$run}-budget@example.test";
hardeningSeedUser($db, $budgetEmail, 'Budget-Pass-1');
RateLimiter::reset(RegistrationAttemptNotice::rateLimitKey($budgetEmail));
$same = true;
for ($i = 0; $i < 4; $i++) {
    $f = $register($budgetEmail);
    $same = $same && $f['status'] === $a['status'] && $f['location'] === $a['location'];
}
$check($same, 'F. four attempts, four identical answers');
$check($sends($budgetEmail) === RegistrationAttemptNotice::MAX_PER_WINDOW, 'F. exactly 3 notices (got ' . $sends($budgetEmail) . ')');
$spentEmail = "{$run}-spent@example.test";
hardeningSeedUser($db, $spentEmail, 'Spent-Pass-1');
RateLimiter::reset(RegistrationAttemptNotice::rateLimitKey($spentEmail));
for ($i = 0; $i < 3; $i++) {
    RateLimiter::isLimited(RegistrationAttemptNotice::rateLimitKey($spentEmail), 3, 86400);
}
$fs = $register(strtoupper(substr($spentEmail, 0, 1)) . substr($spentEmail, 1));
$check($fs['location'] === $a['location'], 'F. budget spent (spent by another channel, key is case-insensitive): same answer');
$check($sends($spentEmail) === 0 && stripos((string) file_get_contents((string) $errorLog), 'Failed to send email to ' . \App\Support\EmailService::logTag($spentEmail)) === false, 'F. and no notice attempted');

echo "G. Validation does not depend on the address\n";
$weakKnown = $register($memberEmail, ['password' => 'weakpassword', 'password_confirm' => 'weakpassword']);
$weakNew = $register("{$run}-weak@example.test", ['password' => 'weakpassword', 'password_confirm' => 'weakpassword']);
$check($weakKnown === $weakNew && str_ends_with($weakKnown['location'], '?error=password_needs_upper_lower_number'), 'G. weak password: the same answer');
$noPrivacyKnown = $register($memberEmail, ['privacy_acceptance' => '']);
$noPrivacyNew = $register("{$run}-np@example.test", ['privacy_acceptance' => '']);
$check($noPrivacyKnown === $noPrivacyNew && str_ends_with($noPrivacyKnown['location'], '?error=privacy_required'), 'G. privacy missing: the same answer');
$check($rowOf("{$run}-weak@example.test") === null && $rowOf("{$run}-np@example.test") === null, 'G. no account from a rejected request');

echo "H. With a finishing SAPI the mails go out after the answer\n";
$finished = 0;
AfterResponse::useFinisherForTests(static function () use (&$finished): void {
    $finished++;
});
$lateNew = "{$run}-late@example.test";
$lateMember = "{$run}-latemember@example.test";
hardeningSeedUser($db, $lateMember, 'Late-Pass-1');
RateLimiter::reset(RegistrationAttemptNotice::rateLimitKey($lateMember));
$consentH = $countConsent();
$hNew = $register($lateNew);
$check($hNew['location'] === $success && AfterResponse::pending() === 1, 'H. new address: answered, its mails queued');
$hRow = $rowOf($lateNew);
$check($hRow !== null && $countConsent() === $consentH + 1, 'H. the account and consent rows are already written');
$hKnown = $register($lateMember);
$check($hKnown['location'] === $success && AfterResponse::pending() === 2, 'H. known address: answered the same, its notice queued');
$check($sends($lateNew) === 0 && $sends($lateMember) === 0 && $finished === 0, 'H. no mail attempted before the response ends');
AfterResponse::flush();
$check($finished === 1 && AfterResponse::pending() === 0, 'H. flush(): the response ended once, the queue ran');
$check($sends($lateNew) === 1 && $sends($lateMember) === 1, 'H. after the response: one mail to the registrant, one notice to the holder');
AfterResponse::useFinisherForTests(null);

echo "J. A known address does not skip the tax code check\n";
$jMember = "{$run}-jmember@example.test";
hardeningSeedUser($db, $jMember, 'Jm-Pass-1');
RateLimiter::reset(RegistrationAttemptNotice::rateLimitKey($jMember));
$jKnown = $register($jMember, ['cod_fiscale' => 'rssmra80a01h501u']);
$jNew = $register("{$run}-jnew@example.test", ['cod_fiscale' => 'rssmra80a01h501u']);
$check($jKnown === $jNew && str_ends_with($jKnown['location'], '?error=already_registered'), 'J. taken tax code: the same answer for a known and a new address (' . $jKnown['location'] . ')');
$check($sends($jMember) === 0, 'J. and no notice to the holder of the known address');

echo "K. The notice goes to the stored address, not to what was typed\n";
$kMember = "{$run}-kmember@example.test";
hardeningSeedUser($db, $kMember, 'Km-Pass-1');
RateLimiter::reset(RegistrationAttemptNotice::rateLimitKey($kMember));
$kTyped = strtoupper($kMember);
$k = $register($kTyped);
$check($k['location'] === $success, 'K. a differently-cased known address gets the success answer');
$check($sends($kMember) === 1 && $sends($kTyped) === 0, 'K. one notice to the stored address, none to the typed string (stored ' . $sends($kMember) . ', typed ' . $sends($kTyped) . ')');
$check(RegistrationAttemptNotice::registeredAddress($db, $kTyped) === $kMember, 'K. registeredAddress() returns the stored spelling');

echo "L. Values the columns cannot store: one answer for both\n";
$lMember = "{$run}-lmember@example.test";
hardeningSeedUser($db, $lMember, 'Lm-Pass-1');
RateLimiter::reset(RegistrationAttemptNotice::rateLimitKey($lMember));
$lMemberBefore = $rowOf($lMember);
$lUsers = (int) $scalar('SELECT COUNT(*) FROM utenti');
$lCases = [
    'telefono of 21 characters' => ['telefono' => str_repeat('1', 21)],
    'cod_fiscale of 17 characters' => ['cod_fiscale' => 'RSSMRA80A01H501UX'],
    'birth date 2024-02-31' => ['data_nascita' => '2024-02-31'],
    'birth date "garbage"' => ['data_nascita' => 'garbage'],
    'nome not valid UTF-8' => ['nome' => "Enum\xC3\x28"],
];
$i = 0;
foreach ($lCases as $label => $override) {
    $i++;
    $lNewEmail = "{$run}-lnew{$i}@example.test";
    $lKnown = $register($lMember, $override);
    $lNew = $register($lNewEmail, $override);
    $check($lKnown === $lNew && $lKnown['status'] === 302 && str_ends_with($lKnown['location'], '?error=invalid_field'),
        "L. {$label}: the same ?error=invalid_field for a known and a new address (" . $lKnown['location'] . ')');
    $check($rowOf($lNewEmail) === null, "L. {$label}: no account for the new address");
}
$check((int) $scalar('SELECT COUNT(*) FROM utenti') === $lUsers, 'L. no account created at all');
$check($sends($lMember) === 0, 'L. no notice to the holder of the known address');
$check($rowOf($lMember) === $lMemberBefore, 'L. the member row is byte-identical');
$lOkEmail = "{$run}-lok@example.test";
$lOk = $register($lOkEmail, ['telefono' => str_repeat('é', 20), 'cod_fiscale' => 'BNCLRA85M41F205X', 'data_nascita' => '2000-02-29']);
$lOkRow = $rowOf($lOkEmail);
$check($lOk['location'] === $success && $lOkRow !== null && $lOkRow['telefono'] === str_repeat('é', 20) && $lOkRow['data_nascita'] === '2000-02-29',
    'L. positive control: a 20-character multibyte phone, a 16-character tax code and 29 February 2000 register');
// Section N narrows the column: this row's 20-character phone would not fit.
$other->query("UPDATE utenti SET telefono = NULL WHERE email = '" . $other->real_escape_string($lOkEmail) . "'");

echo "M. A known address reaches the INSERT and writes nothing\n";
$mMember = "{$run}-mmember@example.test";
$mMemberId = hardeningSeedUser($db, $mMember, 'Mm-Pass-1');
RateLimiter::reset(RegistrationAttemptNotice::rateLimitKey($mMember));
$mBefore = $rowOf($mMember);
$mConsent = $countConsent();
$mUsers = (int) $scalar('SELECT COUNT(*) FROM utenti');
$mInserts = 0;
$db->before('/INSERT INTO utenti \(/', static function () use (&$mInserts): void {
    $mInserts++;
});
$m = $register($mMember, ['custom_field' => [(string) $fieldId => 'x']]);
$check($mInserts === 1, 'M. the INSERT was attempted for the known address');
$check($m === $a, 'M. the answer is identical to a new signup');
$check($sends($mMember) === 1, 'M. one notice to the holder (got ' . $sends($mMember) . ')');
$check($rowOf($mMember) === $mBefore && (int) $scalar('SELECT COUNT(*) FROM utenti') === $mUsers, 'M. the member row is byte-identical, no account created');
$check($countConsent() === $mConsent && (int) $scalar("SELECT COUNT(*) FROM utenti_campi_valori WHERE utente_id = {$mMemberId}") === 0,
    'M. no consent row and no custom field value');

echo "N. A column error on the real engine: one answer for both\n";
$nMember = "{$run}-nmember@example.test";
hardeningSeedUser($db, $nMember, 'Nm-Pass-1');
RateLimiter::reset(RegistrationAttemptNotice::rateLimitKey($nMember));
$nNewEmail = "{$run}-nnew@example.test";
$nMode = (string) $db->query('SELECT @@SESSION.sql_mode')->fetch_row()[0];
$nUsers = (int) $scalar('SELECT COUNT(*) FROM utenti');
try {
    $db->query("SET SESSION sql_mode = 'STRICT_TRANS_TABLES'");
    $other->query('ALTER TABLE utenti MODIFY telefono VARCHAR(10) COLLATE utf8mb4_unicode_ci DEFAULT NULL');
    $nKnown = $register($nMember, ['telefono' => str_repeat('2', 15)]);
    $nNew = $register($nNewEmail, ['telefono' => str_repeat('2', 15)]);
} finally {
    $other->query('ALTER TABLE utenti MODIFY telefono VARCHAR(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL');
    $db->query("SET SESSION sql_mode = '" . $db->real_escape_string($nMode) . "'");
}
$check($nKnown === $nNew && str_ends_with($nKnown['location'], '?error=db'), 'N. a phone longer than the column: the same ?error=db for a known and a new address (' . $nKnown['location'] . ')');
$check($rowOf($nNewEmail) === null && (int) $scalar('SELECT COUNT(*) FROM utenti') === $nUsers, 'N. no account created');
$check($sends($nMember) === 0, 'N. no notice to the holder');

echo "P. mod_php: the answer announces its end, the mail work runs after it\n";
AfterResponse::useSapiForTests('apache2handler');
$pNew = "{$run}-pnew@example.test";
$pMember = "{$run}-pmember@example.test";
hardeningSeedUser($db, $pMember, 'Pm-Pass-1');
RateLimiter::reset(RegistrationAttemptNotice::rateLimitKey($pMember));
$pN = $register($pNew);
$pK = $register($pMember);
$check($pN['location'] === $success && $pN['status'] === 302 && ($pN['headers']['Content-Length'] ?? null) === ['0'] && ($pN['headers']['Connection'] ?? null) === ['close'],
    'P. new address: 302 to the success page with Content-Length: 0 and Connection: close');
$check($pK === $pN, 'P. known address: the identical status, Location and headers');
$check(AfterResponse::pending() === 2 && $rowOf($pNew) !== null, 'P. the new account is written, the mails and the notice are queued');
$check($sends($pNew) === 0 && $sends($pMember) === 0, 'P. no mail attempted before the response ends');
AfterResponse::flush();
$check(AfterResponse::pending() === 0 && $sends($pNew) === 1 && $sends($pMember) === 1, 'P. after flush(): one mail to the registrant, one notice to the holder');
AfterResponse::useSapiForTests(null);
ignore_user_abort(false);
$check(!isset($a['headers']['Content-Length']) && !isset($a['headers']['Connection']), 'P. under the plain CLI (section A) finalize() added nothing');

echo PHP_EOL . ($failed === 0 ? "ALL {$passed} PASS" : "{$failed} FAIL, {$passed} PASS") . PHP_EOL;
exit($failed === 0 ? 0 : 1);
