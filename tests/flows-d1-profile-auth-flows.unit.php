<?php
declare(strict_types=1);

/**
 * Flows review 0.9.7, domain 1 — the reader is told what happened.
 *
 * M2a. Saving the profile or changing the password left its confirmation in a
 *      session flash that only the ADMIN layout prints: a reader saw nothing
 *      (and an operator could meet the stale message pages later).
 * M2b. Two different new passwords came back as ?error=invalid, a key the
 *      profile page does not know ("Si è verificato un errore").
 * M2c. Choosing a language in the profile did not update the pinakes_locale
 *      cookie the login page reads once the session is gone.
 * M3a. An expired verification link said "register again", but registering an
 *      address that has an account only mails a notice with no link: an
 *      unverified reader could never get a new one.
 * M3b. Following the verification link of an account the administrator had
 *      already activated still said "waiting for approval".
 * M3c. An expired account was told it was "waiting for approval" at login.
 * M3d. After a password reset the login page showed no confirmation; the
 *      forgot/reset pages received error keys they have no text for.
 * M3f. The register page announced a 128-character password limit (it is 72)
 *      and the success page always promised an administrator's approval.
 * M8.  (guard only) The per-address limit of "forgot password": the reported
 *      "one counter per spelling" could not be reproduced, see the section.
 *
 * Real controllers and views against a disposable database holding copies of
 * the tables involved; outgoing mail goes to a closed local port.
 *
 * Run: php tests/flows-d1-profile-auth-flows.unit.php
 */

require __DIR__ . '/helpers/flows-d1-bootstrap.php';

use App\Controllers\AuthController;
use App\Controllers\PasswordController;
use App\Controllers\ProfileController;
use App\Controllers\RegistrationController;
use App\Support\ConfigStore;
use App\Support\I18n;
use App\Support\RateLimiter;
use App\Support\RegistrationAttemptNotice;
use App\Support\RouteTranslator;
use Slim\Psr7\Response as SlimResponse;

$errorLog = tempnam(sys_get_temp_dir(), 'flowsd1');
ini_set('error_log', (string) $errorLog);
putenv('PINAKES_E2E_BYPASS_RATE_LIMIT');
unset($_ENV['PINAKES_E2E_BYPASS_RATE_LIMIT']);
I18n::setLocale('it_IT');

$sandbox = flowsSandbox('auth', [
    'utenti', 'user_sessions', 'languages', 'system_settings', 'email_templates',
    'email_delivery_outbox', 'registrazione_campi', 'utenti_campi_valori',
]);
$db = $sandbox['db'];

$signIn = static function (array $user = []): void {
    foreach (array_keys($_SESSION) as $key) {
        unset($_SESSION[$key]);
    }
    if ($user !== []) {
        $_SESSION['user'] = $user;
    }
};
/** Render a page through its controller with the given query string. */
$page = static function (callable $render, array $query): string {
    $saved = $_GET;
    $_GET = $query;
    try {
        /** @var \Psr\Http\Message\ResponseInterface $response */
        $response = $render(flowsRequest('GET', '/', [], [], $query));
        return (string) $response->getBody();
    } finally {
        $_GET = $saved;
    }
};
$loginPage = static fn (array $query): string => $page(static fn ($r) => (new AuthController())->loginForm($r, new SlimResponse()), $query);
$forgotPage = static fn (array $query): string => $page(static fn ($r) => (new PasswordController())->forgotForm($r, new SlimResponse()), $query);
/** The text of the first alert of a page, '' when it shows none. */
$alert = static function (string $html, string $kind): string {
    if (preg_match('~<div class="auth-alert auth-alert--' . $kind . '"[^>]*>(.*?)</div>\s*</div>\s*</div>~s', $html, $m) !== 1) {
        return '';
    }
    return trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($m[1]), ENT_QUOTES, 'UTF-8')));
};
$genericLogin = 'Si è verificato un errore durante l\'accesso. Riprova';
$genericAuth = 'Si è verificato un errore. Riprova';

try {
    // ─────────────────────────────────────────────────────────────────────
    flowsSection('M2. Profile: confirmation, error key, language cookie');
    // ─────────────────────────────────────────────────────────────────────
    $oldPassword = 'Passw0rd-old';
    $reader = flowsUser($db, 'm2', 'standard', ['password' => password_hash($oldPassword, PASSWORD_BCRYPT, ['cost' => 4])]);
    $readerSession = ['id' => $reader, 'tipo_utente' => 'standard', 'stato' => 'attivo'];
    $profileForm = ['nome' => 'Nuovo', 'cognome' => 'Nome', 'telefono' => '0123456789', 'indirizzo' => 'Via Flows 2'];

    $signIn($readerSession);
    $r = (new ProfileController())->update(flowsRequest('POST', '/profilo/aggiorna', $profileForm), new SlimResponse(), $db);
    flowsCheck((flowsUserRow($db, $reader)['nome'] ?? '') === 'Nuovo', 'M2a.1 the profile is saved');
    flowsCheck(str_contains($r->getHeaderLine('Location'), 'success='), 'M2a.2 the redirect tells the page to confirm it (?success=)', $r->getHeaderLine('Location'));
    flowsCheck(!isset($_SESSION['success_message']), 'M2a.3 no flash is left behind for a layout the reader never sees');

    $signIn($readerSession);
    $r = (new ProfileController())->changePassword(flowsRequest('POST', '/profilo/password', [
        'current_password' => $oldPassword, 'password' => 'Passw0rd-new', 'password_confirm' => 'Passw0rd-new',
    ]), new SlimResponse(), $db);
    flowsCheck(password_verify('Passw0rd-new', (string) (flowsUserRow($db, $reader)['password'] ?? '')), 'M2a.4 the password is changed');
    flowsCheck(str_contains($r->getHeaderLine('Location'), 'success=password') && !isset($_SESSION['success_message']),
        'M2a.5 … and the page is told to confirm it (?success=password)', $r->getHeaderLine('Location'));

    $signIn($readerSession);
    $r = (new ProfileController())->changePassword(flowsRequest('POST', '/profilo/password', [
        'current_password' => 'Passw0rd-new', 'password' => 'Passw0rd-aaa', 'password_confirm' => 'Passw0rd-bbb',
    ]), new SlimResponse(), $db);
    flowsCheck(str_contains($r->getHeaderLine('Location'), 'error=password_mismatch'),
        'M2b.1 two different new passwords: the key the page has a text for (password_mismatch)', $r->getHeaderLine('Location'));

    $signIn($readerSession);
    $r = (new ProfileController())->update(flowsRequest('POST', '/profilo/aggiorna', $profileForm + ['locale' => 'en_US']), new SlimResponse(), $db);
    $cookies = implode("\n", $r->getHeader('Set-Cookie'));
    flowsCheck((flowsUserRow($db, $reader)['locale'] ?? '') === 'en_US', 'M2c.1 the language chosen in the profile is saved');
    flowsCheck(str_contains($cookies, 'pinakes_locale=en_US'), 'M2c.2 … and the pinakes_locale cookie follows it', $cookies);
    I18n::setLocale('it_IT');
    $signIn($readerSession);
    $r = (new ProfileController())->update(flowsRequest('POST', '/profilo/aggiorna', $profileForm), new SlimResponse(), $db);
    flowsCheck(!str_contains(implode("\n", $r->getHeader('Set-Cookie')), 'pinakes_locale'), 'M2c.3 a save that does not carry the language leaves the cookie alone');
    I18n::setLocale('it_IT');

    // ─────────────────────────────────────────────────────────────────────
    flowsSection('M3a. An unverified account that registers again gets a new link');
    // ─────────────────────────────────────────────────────────────────────
    $signIn();
    $stale = gmdate('Y-m-d H:i:s', time() - 3600);
    $unverified = flowsUser($db, 'm3a', 'standard', [
        'stato' => 'sospeso', 'email_verificata' => '0', 'token_verifica_email' => 'old-token', 'data_token_verifica' => $stale,
    ]);
    $email = (string) (flowsUserRow($db, $unverified)['email'] ?? '');
    RateLimiter::reset(RegistrationAttemptNotice::rateLimitKey($email));
    RegistrationAttemptNotice::send($db, $email);
    $row = flowsUserRow($db, $unverified) ?? [];
    $newToken = (string) ($row['token_verifica_email'] ?? '');
    flowsCheck($newToken !== '' && $newToken !== 'old-token', 'M3a.1 a new verification token replaces the expired one');
    flowsCheck((string) ($row['data_token_verifica'] ?? '') > gmdate('Y-m-d H:i:s'), 'M3a.2 … valid from now', (string) ($row['data_token_verifica'] ?? ''));
    flowsCheck(substr_count((string) file_get_contents((string) $errorLog), 'Failed to send email to ' . \App\Support\EmailService::logTag($email)) === 1,
        'M3a.3 … and exactly one mail is attempted to the address on the account');
    $r = (new RegistrationController())->verifyEmail(flowsRequest('GET', '/verifica-email', [], [], ['token' => $newToken]), new SlimResponse(), $db);
    flowsCheck((int) (flowsUserRow($db, $unverified)['email_verificata'] ?? 0) === 1 && str_contains($r->getHeaderLine('Location'), 'verified=1'),
        'M3a.4 the new link verifies the address', $r->getHeaderLine('Location'));

    $verified = flowsUser($db, 'm3a-ok');
    $email = (string) (flowsUserRow($db, $verified)['email'] ?? '');
    RateLimiter::reset(RegistrationAttemptNotice::rateLimitKey($email));
    RegistrationAttemptNotice::send($db, $email);
    $row = flowsUserRow($db, $verified) ?? [];
    flowsCheck(flowsIsNull($row, 'token_verifica_email') && ($row['stato'] ?? '') === 'attivo', 'M3a.5 a verified account gets the notice only: no token is minted');

    $html = $loginPage(['error' => 'token_expired']);
    flowsCheck($alert($html, 'error') !== '' && !str_contains($alert($html, 'error'), 'Registrati nuovamente per ricevere un nuovo link'),
        'M3a.6 the expired-link message no longer just says "register again"', $alert($html, 'error'));

    // ─────────────────────────────────────────────────────────────────────
    flowsSection('M3b. Verifying an account the administrator already activated');
    // ─────────────────────────────────────────────────────────────────────
    $requireApproval = (bool) ConfigStore::get('registration.require_admin_approval', true);
    $future = gmdate('Y-m-d H:i:s', time() + 3600);
    $active = flowsUser($db, 'm3b', 'standard', [
        'stato' => 'attivo', 'email_verificata' => '0', 'token_verifica_email' => 'tok-active', 'data_token_verifica' => $future,
    ]);
    $r = (new RegistrationController())->verifyEmail(flowsRequest('GET', '/verifica-email', [], [], ['token' => 'tok-active']), new SlimResponse(), $db);
    flowsCheck(str_contains($r->getHeaderLine('Location'), 'activated=1'),
        'M3b.1 an account that is already active is told it can sign in' . ($requireApproval ? '' : ' (approval is off here: not a red case)'), $r->getHeaderLine('Location'));
    $pending = flowsUser($db, 'm3b-pending', 'standard', [
        'stato' => 'sospeso', 'email_verificata' => '0', 'token_verifica_email' => 'tok-pending', 'data_token_verifica' => $future,
    ]);
    $r = (new RegistrationController())->verifyEmail(flowsRequest('GET', '/verifica-email', [], [], ['token' => 'tok-pending']), new SlimResponse(), $db);
    $nowActive = (flowsUserRow($db, $pending)['stato'] ?? '') === 'attivo';
    flowsCheck(str_contains($r->getHeaderLine('Location'), 'activated=1') === $nowActive && $nowActive === !$requireApproval,
        'M3b.2 a pending one is told to wait exactly when it is still waiting', $r->getHeaderLine('Location'));

    // ─────────────────────────────────────────────────────────────────────
    flowsSection('M3c. Login refusals name the real state');
    // ─────────────────────────────────────────────────────────────────────
    $password = 'Passw0rd-m3c';
    $hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 4]);
    $login = static function (int $id) use ($db, $password, $signIn): string {
        $signIn();
        $email = (string) (flowsUserRow($db, $id)['email'] ?? '');
        $r = (new AuthController())->login(flowsRequest('POST', '/login', ['email' => $email, 'password' => $password]), new SlimResponse(), $db);
        return $r->getHeaderLine('Location');
    };
    $expired = flowsUser($db, 'm3c-exp', 'standard', ['stato' => 'scaduto', 'password' => $hash]);
    $location = $login($expired);
    flowsCheck(str_contains($location, 'error=account_expired') && empty($_SESSION['user']), 'M3c.1 an expired account is refused as expired', $location);
    $text = $alert($loginPage(['error' => 'account_expired']), 'error');
    flowsCheck($text !== '' && $text !== $genericLogin && !str_contains($text, 'in attesa di approvazione'),
        'M3c.2 … with a message that does not speak of approval', $text);
    $suspendedUser = flowsUser($db, 'm3c-sus', 'standard', ['stato' => 'sospeso', 'password' => $hash]);
    $location = $login($suspendedUser);
    flowsCheck(str_contains($location, 'error=account_suspended'), 'M3c.3 a suspended (or not yet approved) account keeps its own code', $location);
    $text = $alert($loginPage(['error' => 'account_suspended']), 'error');
    flowsCheck(str_contains($text, 'attesa di approvazione') && str_contains($text, 'sospes'),
        'M3c.4 … and its message covers both cases the state stands for', $text);

    // ─────────────────────────────────────────────────────────────────────
    flowsSection('M3d. Password recovery: confirmations and error keys');
    // ─────────────────────────────────────────────────────────────────────
    $signIn();
    flowsCheck($alert($loginPage(['reset' => '1']), 'success') !== '', 'M3d.1 after a reset the login page confirms the new password');
    flowsCheck($alert($loginPage([]), 'success') === '', 'M3d.2 … and shows no confirmation otherwise');

    $r = (new PasswordController())->forgot(flowsRequest('POST', '/password-dimenticata', ['email' => 'not-an-address']), new SlimResponse(), $db);
    parse_str((string) parse_url($r->getHeaderLine('Location'), PHP_URL_QUERY), $q);
    $text = $alert($forgotPage(['error' => (string) ($q['error'] ?? '')]), 'error');
    flowsCheck($text !== '' && $text !== $genericAuth, 'M3d.3 an invalid address on "forgot password" gets its own message', ($q['error'] ?? '') . ' → ' . $text);

    $r = (new PasswordController())->resetForm(flowsRequest('GET', '/reset-password', [], [], ['token' => 'no-such-token']), new SlimResponse(), $db);
    parse_str((string) parse_url($r->getHeaderLine('Location'), PHP_URL_QUERY), $q);
    $text = $alert($forgotPage(['error' => (string) ($q['error'] ?? '')]), 'error');
    flowsCheck($text !== '' && $text !== $genericAuth, 'M3d.4 an expired reset link lands on a page that says so', ($q['error'] ?? '') . ' → ' . $text);
    $r = (new PasswordController())->resetForm(flowsRequest('GET', '/reset-password'), new SlimResponse(), $db);
    parse_str((string) parse_url($r->getHeaderLine('Location'), PHP_URL_QUERY), $q);
    $text = $alert($forgotPage(['error' => (string) ($q['error'] ?? '')]), 'error');
    flowsCheck($text !== '' && $text !== $genericAuth, 'M3d.5 … and so does a reset link with no token', ($q['error'] ?? '') . ' → ' . $text);

    $resetUser = flowsUser($db, 'm3d');
    $plainToken = bin2hex(random_bytes(32));
    $tokenHash = hash('sha256', $plainToken);
    $db->query("UPDATE utenti SET token_reset_password = '{$tokenHash}', data_token_reset = '{$future}' WHERE id = {$resetUser}");
    $r = (new PasswordController())->reset(flowsRequest('POST', '/reset-password', [
        'token' => $plainToken, 'password' => 'Passw0rd-aaa', 'password_confirm' => 'Passw0rd-bbb',
    ]), new SlimResponse(), $db);
    flowsCheck(str_contains($r->getHeaderLine('Location'), 'error=password_mismatch') && str_contains($r->getHeaderLine('Location'), 'token='),
        'M3d.6 two different passwords on the reset form: password_mismatch, token kept', $r->getHeaderLine('Location'));
    $text = $alert($loginPage(['error' => 'rate_limit']), 'error');
    flowsCheck($text !== '' && $text !== $genericLogin, 'M3d.7 the login page has a text for the rate-limit redirect', $text);

    // ─────────────────────────────────────────────────────────────────────
    flowsSection('M3f. Register pages say what the server does');
    // ─────────────────────────────────────────────────────────────────────
    $html = $page(static fn ($r) => (new RegistrationController())->form($r, new SlimResponse(), $db), ['error' => 'password_too_long']);
    $text = $alert($html, 'error');
    flowsCheck(str_contains($text, '72') && !str_contains($text, '128'), 'M3f.1 the password-too-long message names the real limit (72)', $text);

    $successPage = static function (bool $approval): string {
        $requireApproval = $approval;
        ob_start();
        require dirname(__DIR__) . '/app/Views/auth/register_success.php';
        return (string) ob_get_clean();
    };
    $promise = 'un amministratore approverà';
    flowsCheck(str_contains($successPage(true), $promise), 'M3f.2 with approval required the success page announces it');
    flowsCheck(!str_contains($successPage(false), $promise), 'M3f.3 with approval off it does not promise an approval nobody will give');
    $html = $page(static fn ($r) => (new RegistrationController())->success($r, new SlimResponse()), []);
    flowsCheck(str_contains($html, $promise) === $requireApproval, 'M3f.4 the controller hands the page the current setting');

    // ─────────────────────────────────────────────────────────────────────
    flowsSection('M8. "Forgot password": spellings of one address share the counter');
    // ─────────────────────────────────────────────────────────────────────
    // Not a bug that could be reproduced: the form refuses any address that
    // is not plain ASCII (FILTER_VALIDATE_EMAIL) before the limiter is
    // reached, and for what is left strtolower() already gives one key per
    // account. Kept as a guard of that behaviour; nothing was changed.
    $plain = 'flows-m8-' . bin2hex(random_bytes(3)) . '@example.invalid';
    $key = 'forgot_password:' . strtolower($plain);
    RateLimiter::reset($key);
    $forgot = static function (string $address) use ($db): string {
        $r = (new PasswordController())->forgot(flowsRequest('POST', '/password-dimenticata', ['email' => $address]), new SlimResponse(), $db);
        return $r->getHeaderLine('Location');
    };
    $last = '';
    for ($i = 0; $i < 12 && !str_contains($last, 'rate_limit'); $i++) {
        $last = $forgot($plain);
    }
    flowsCheck(str_contains($last, 'error=rate_limit'), 'M8.1 one spelling reaches the limit', $last);
    flowsCheck(str_contains($forgot(' ' . strtoupper($plain) . ' '), 'error=rate_limit'), 'M8.2 upper case and surrounding spaces share its counter');
    flowsCheck(str_contains($forgot(str_replace('flows', 'flöws', $plain)), 'error=invalid_email'), 'M8.3 an accented variant never reaches the limiter: it is refused as an address');
    $location = $forgot('other-' . $plain);
    flowsCheck(str_contains($location, 'sent=1'), 'M8.4 another address is not affected', $location);
    RateLimiter::reset($key);
    RateLimiter::reset('forgot_password:' . strtolower('other-' . $plain));
} catch (Throwable $e) {
    flowsCheck(false, 'uncaught ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    $sandbox['drop']();
    @unlink((string) $errorLog);
}

flowsFinish();
