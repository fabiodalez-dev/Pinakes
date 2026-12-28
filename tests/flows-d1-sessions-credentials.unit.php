<?php
declare(strict_types=1);

/**
 * Flows review 0.9.7, domain 1 — sessions, credentials and the last administrator.
 *
 * A4. A sign-in without "remember me" has no cookie: its user_sessions row is
 *     known only through the session bound to it. "Sign out everywhere else"
 *     compared the cookie alone, so it revoked the row of the very browser that
 *     asked (signed out on its next request), and signing out never revoked the
 *     row, which stayed listed as an active device.
 * A3. Suspending an account (the edit form, or a "delete" that keeps the record
 *     for its history) left its remember-me sessions, Mobile API tokens and a
 *     pending password-reset link in place: all of them came back to life the
 *     day the account was reactivated.
 * A5. An administrator could delete, suspend or demote the only active
 *     administrator (themselves included), locking everybody out of the
 *     installation.
 * B1. utenti.data_ultimo_accesso was shown in the reader record and exported,
 *     but nothing ever wrote it.
 *
 * Real controllers and services against a disposable database holding copies
 * of the tables involved (dropped at the end): the test must control every
 * administrator row, which the shared database does not allow.
 *
 * Run: php tests/flows-d1-sessions-credentials.unit.php
 */

require __DIR__ . '/helpers/flows-d1-bootstrap.php';

use App\Controllers\AuthController;
use App\Controllers\UsersController;
use App\Middleware\RememberMeMiddleware;
use App\Support\RememberMeService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Response as SlimResponse;

$sandbox = flowsSandbox('sess', ['utenti', 'user_sessions', 'feedback', 'prestiti', 'movimenti_lettore', 'languages', 'system_settings', 'plugins', 'plugin_hooks']);
$db = $sandbox['db'];

$asAdmin = static function (int $id): void {
    foreach (array_keys($_SESSION) as $key) {
        unset($_SESSION[$key]);
    }
    $_SESSION['user'] = ['id' => $id, 'tipo_utente' => 'admin', 'stato' => 'attivo', 'email' => 'flows-admin@example.invalid'];
};

/** Post the edit form of $id with the stored values, changed by $over. */
$update = static function (int $id, array $over) use ($db): ResponseInterface {
    $row = flowsUserRow($db, $id) ?? [];
    $body = array_merge([
        'nome' => (string) ($row['nome'] ?? ''),
        'cognome' => (string) ($row['cognome'] ?? ''),
        'email' => (string) ($row['email'] ?? ''),
        'telefono' => '0123456789',
        'indirizzo' => 'Via Flows 1',
        'tipo_utente' => (string) ($row['tipo_utente'] ?? 'standard'),
        'stato' => (string) ($row['stato'] ?? 'attivo'),
    ], $over);
    return (new UsersController())->update(flowsRequest('POST', "/admin/users/update/{$id}", $body), new SlimResponse(), $db, $id);
};
$delete = static function (int $id) use ($db): array {
    $response = (new UsersController())->delete(
        flowsRequest('POST', "/admin/users/delete/{$id}", [], ['Accept' => 'application/json']),
        new SlimResponse(),
        $db,
        $id
    );
    $decoded = json_decode((string) $response->getBody(), true);
    return ['status' => $response->getStatusCode(), 'body' => is_array($decoded) ? $decoded : []];
};
$setResetToken = static function (int $id) use ($db): void {
    $hash = hash('sha256', 'reset-' . $id);
    $expires = gmdate('Y-m-d H:i:s', time() + 3600);
    $stmt = $db->prepare('UPDATE utenti SET token_reset_password = ?, data_token_reset = ? WHERE id = ?');
    $stmt->bind_param('ssi', $hash, $expires, $id);
    $stmt->execute();
    $stmt->close();
};

try {
    // ─────────────────────────────────────────────────────────────────────
    flowsSection('A4. Sessions opened without "remember me"');
    // ─────────────────────────────────────────────────────────────────────
    $reader = flowsUser($db, 'a4');
    $service = new RememberMeService($db);

    $mine = flowsSessionRow($db, $reader);
    $other = flowsSessionRow($db, $reader);
    $_COOKIE = [];
    $_SESSION[RememberMeService::SESSION_ROW_KEY] = $mine;
    $_SESSION[RememberMeService::SESSION_PLAIN_KEY] = true;
    $service->revokeAllTokens($reader);
    flowsCheck(flowsSessionRevoked($db, $other) === true, 'A4.1 "sign out everywhere else" revokes the other device');
    flowsCheck(flowsSessionRevoked($db, $mine) === false, 'A4.2 … and keeps the browser that asked, though it has no cookie');
    flowsCheck($service->boundSessionIsRevoked() === false, 'A4.3 the next request of that browser is not signed out');

    $signingOut = flowsSessionRow($db, $reader);
    $_SESSION[RememberMeService::SESSION_ROW_KEY] = $signingOut;
    $service->revokeCurrentToken();
    flowsCheck(flowsSessionRevoked($db, $signingOut) === true, 'A4.4 signing out revokes the row of an ordinary session');
    $listed = array_column($service->getActiveSessions($reader), 'id');
    flowsCheck(!in_array($signingOut, $listed, true), 'A4.5 … so it is no longer listed among the active devices');

    // A remembered session is still recognised by its cookie.
    $token = bin2hex(random_bytes(64));
    $remembered = flowsSessionRow($db, $reader, $token);
    $third = flowsSessionRow($db, $reader);
    unset($_SESSION[RememberMeService::SESSION_ROW_KEY], $_SESSION[RememberMeService::SESSION_PLAIN_KEY]);
    $_COOKIE['remember_token'] = $token;
    $service->revokeAllTokens($reader);
    flowsCheck(flowsSessionRevoked($db, $remembered) === false && flowsSessionRevoked($db, $third) === true,
        'A4.6 a remembered session is still kept by its cookie while the others go');
    $_COOKIE = [];

    // ─────────────────────────────────────────────────────────────────────
    flowsSection('A3. Suspending an account ends its credentials');
    // ─────────────────────────────────────────────────────────────────────
    $admin = flowsUser($db, 'a3-admin', 'admin');
    $asAdmin($admin);

    $suspended = flowsUser($db, 'a3-edit');
    $device = flowsSessionRow($db, $suspended);
    $setResetToken($suspended);
    $update($suspended, ['stato' => 'sospeso']);
    $row = flowsUserRow($db, $suspended) ?? [];
    flowsCheck(($row['stato'] ?? '') === 'sospeso', 'A3.1 the edit form suspends the account');
    flowsCheck(flowsSessionRevoked($db, $device) === true, 'A3.2 its signed-in device is revoked');
    flowsCheck(flowsIsNull($row, 'token_reset_password') && flowsIsNull($row, 'data_token_reset'),
        'A3.3 its pending password-reset link is cancelled');

    $expired = flowsUser($db, 'a3-expired');
    $device = flowsSessionRow($db, $expired);
    $update($expired, ['stato' => 'scaduto']);
    flowsCheck(flowsSessionRevoked($db, $device) === true, 'A3.4 the same when the account is set to expired');

    $kept = flowsUser($db, 'a3-kept');
    $device = flowsSessionRow($db, $kept);
    $setResetToken($kept);
    $update($kept, ['nome' => 'Renamed']);
    $row = flowsUserRow($db, $kept) ?? [];
    flowsCheck(($row['nome'] ?? '') === 'Renamed' && flowsSessionRevoked($db, $device) === false && ($row['token_reset_password'] ?? null) !== null,
        'A3.5 an edit that leaves the account active revokes nothing');

    $withHistory = flowsUser($db, 'a3-history');
    $device = flowsSessionRow($db, $withHistory);
    $setResetToken($withHistory);
    $db->query("INSERT INTO feedback (utente_id, tipo, messaggio) VALUES ({$withHistory}, 'feedback', 'x')");
    $answer = $delete($withHistory);
    $row = flowsUserRow($db, $withHistory) ?? [];
    flowsCheck(($answer['body']['outcome'] ?? '') === 'suspended' && ($row['stato'] ?? '') === 'sospeso',
        'A3.6 deleting a reader with history suspends the account', json_encode($answer));
    flowsCheck(flowsSessionRevoked($db, $device) === true, 'A3.7 … and revokes its signed-in device');
    flowsCheck(flowsIsNull($row, 'token_reset_password'), 'A3.8 … and cancels its pending password-reset link');

    // ─────────────────────────────────────────────────────────────────────
    flowsSection('A5. The last active administrator cannot be removed');
    // ─────────────────────────────────────────────────────────────────────
    $db->query("UPDATE utenti SET stato = 'sospeso' WHERE tipo_utente = 'admin'");
    $only = flowsUser($db, 'a5-only', 'admin');
    $asAdmin($only);

    $answer = $delete($only);
    $row = flowsUserRow($db, $only);
    flowsCheck($row !== null && $row['stato'] === 'attivo' && ($answer['body']['success'] ?? null) !== true && $answer['status'] >= 400,
        'A5.1 an administrator cannot delete their own account', json_encode($answer));

    $update($only, ['stato' => 'sospeso']);
    flowsCheck((flowsUserRow($db, $only)['stato'] ?? '') === 'attivo', 'A5.2 the only active administrator cannot suspend themselves');
    $update($only, ['tipo_utente' => 'staff']);
    flowsCheck((flowsUserRow($db, $only)['tipo_utente'] ?? '') === 'admin', 'A5.3 … nor demote themselves to staff');
    $response = $update($only, ['tipo_utente' => 'staff']);
    flowsCheck(str_contains($response->getHeaderLine('Location'), 'error=last_admin') && is_string($_SESSION['error_message'] ?? null),
        'A5.4 the refusal comes back to the form with a message', $response->getHeaderLine('Location'));
    unset($_SESSION['error_message']);

    // A second active administrator makes all of it possible again.
    $second = flowsUser($db, 'a5-second', 'admin');
    $update($second, ['tipo_utente' => 'staff']);
    flowsCheck((flowsUserRow($db, $second)['tipo_utente'] ?? '') === 'staff', 'A5.5 with another administrator left, one can be demoted');
    $third = flowsUser($db, 'a5-third', 'admin');
    $answer = $delete($third);
    flowsCheck(flowsUserRow($db, $third) === null && ($answer['body']['outcome'] ?? '') === 'deleted',
        'A5.6 … and one can be deleted', json_encode($answer));

    // The session says "administrator" but the database no longer agrees
    // (suspended a moment ago): the target is then the last active one.
    $target = flowsUser($db, 'a5-target', 'admin');
    $db->query("UPDATE utenti SET stato = 'sospeso' WHERE id = {$only}");
    $answer = $delete($target);
    flowsCheck(flowsUserRow($db, $target) !== null && ($answer['body']['success'] ?? null) !== true,
        'A5.7 the last active administrator is not deleted by a session that is no longer one', json_encode($answer));
    $update($target, ['stato' => 'sospeso']);
    flowsCheck((flowsUserRow($db, $target)['stato'] ?? '') === 'attivo', 'A5.8 … nor suspended');

    // ─────────────────────────────────────────────────────────────────────
    flowsSection('A5 (review). "Active" is not enough: the administrator left must be able to sign in');
    // ─────────────────────────────────────────────────────────────────────
    // The login form also requires a verified address. An imported or legacy
    // administrator that is 'attivo' but never verified cannot sign in, so it
    // must not count as "another administrator".
    $db->query("UPDATE utenti SET stato = 'sospeso' WHERE tipo_utente = 'admin'");
    $verified = flowsUser($db, 'a5r-verified', 'admin');
    $unverified = flowsUser($db, 'a5r-unverified', 'admin', ['email_verificata' => '0']);
    $asAdmin($verified);
    $update($verified, ['stato' => 'sospeso']);
    flowsCheck((flowsUserRow($db, $verified)['stato'] ?? '') === 'attivo', 'A5.9 the only administrator who can sign in is not suspended, though an unverified one is active');
    $update($verified, ['tipo_utente' => 'staff']);
    flowsCheck((flowsUserRow($db, $verified)['tipo_utente'] ?? '') === 'admin', 'A5.10 … nor demoted');
    $asAdmin($unverified); // a session that claims to be the other administrator
    $answer = $delete($verified);
    flowsCheck(flowsUserRow($db, $verified) !== null && ($answer['body']['success'] ?? null) !== true, 'A5.11 … nor deleted', json_encode($answer));

    $verified2 = flowsUser($db, 'a5r-verified2', 'admin');
    $asAdmin($verified2);
    $update($verified, ['tipo_utente' => 'staff']);
    flowsCheck((flowsUserRow($db, $verified)['tipo_utente'] ?? '') === 'staff', 'A5.12 with a second administrator who can sign in, the first can be demoted');
    $verified3 = flowsUser($db, 'a5r-verified3', 'admin');
    $update($verified3, ['stato' => 'sospeso']);
    flowsCheck((flowsUserRow($db, $verified3)['stato'] ?? '') === 'sospeso', 'A5.13 … or suspended');
    $verified4 = flowsUser($db, 'a5r-verified4', 'admin');
    $answer = $delete($verified4);
    flowsCheck(flowsUserRow($db, $verified4) === null, 'A5.14 … or deleted', json_encode($answer));

    // The other side: an administrator who cannot sign in is not "the last
    // one" of anything, so removing it is never what the guard is for.
    $answer = $delete($unverified);
    flowsCheck(flowsUserRow($db, $unverified) === null, 'A5.15 an unverified administrator is deleted while one verified administrator remains', json_encode($answer));
    $unverified2 = flowsUser($db, 'a5r-unverified2', 'admin', ['email_verificata' => '0']);
    $db->query("UPDATE utenti SET stato = 'sospeso' WHERE id = {$verified2}");
    $answer = $delete($unverified2);
    flowsCheck(flowsUserRow($db, $unverified2) === null, 'A5.16 … and even when no administrator can sign in at that moment: it never could', json_encode($answer));
    $unverified3 = flowsUser($db, 'a5r-unverified3', 'admin', ['email_verificata' => '0']);
    $update($unverified3, ['tipo_utente' => 'staff']);
    flowsCheck((flowsUserRow($db, $unverified3)['tipo_utente'] ?? '') === 'staff', 'A5.17 … and it can be demoted just the same');

    // One definition: what the login form accepts, the PHP predicate and the
    // SQL condition the guard counts with must agree on every combination.
    $probePassword = 'Passw0rd-probe';
    $probeHash = password_hash($probePassword, PASSWORD_BCRYPT, ['cost' => 4]);
    $agree = true;
    $detail = '';
    foreach (['attivo', 'sospeso', 'scaduto'] as $state) {
        foreach (['1', '0'] as $isVerified) {
            $probe = flowsUser($db, "a5r-probe-{$state}-{$isVerified}", 'admin', ['stato' => $state, 'email_verificata' => $isVerified, 'password' => $probeHash]);
            $row = flowsUserRow($db, $probe) ?? [];
            foreach (array_keys($_SESSION) as $key) {
                unset($_SESSION[$key]);
            }
            $_SERVER['REMOTE_ADDR'] = '203.0.113.' . (10 + $probe % 200);
            (new AuthController())->login(flowsRequest('POST', '/login', ['email' => (string) $row['email'], 'password' => $probePassword]), new SlimResponse(), $db);
            $signedIn = (int) ($_SESSION['user']['id'] ?? 0) === $probe;
            $predicate = AuthController::canSignIn($row);
            $sql = (int) $db->query('SELECT COUNT(*) FROM utenti WHERE id = ' . $probe . ' AND ' . AuthController::CAN_SIGN_IN_SQL)->fetch_row()[0] === 1;
            if ($signedIn !== $predicate || $predicate !== $sql) {
                $agree = false;
                $detail .= " {$state}/{$isVerified}: login=" . var_export($signedIn, true) . ' php=' . var_export($predicate, true) . ' sql=' . var_export($sql, true);
            }
        }
    }
    flowsCheck($agree, 'A5.18 the login form, AuthController::canSignIn() and CAN_SIGN_IN_SQL agree on every state', trim($detail));

    // ─────────────────────────────────────────────────────────────────────
    flowsSection('B1. The last access date is recorded');
    // ─────────────────────────────────────────────────────────────────────
    foreach (array_keys($_SESSION) as $key) {
        unset($_SESSION[$key]);
    }
    $_COOKIE = [];
    $password = 'Passw0rd-login';
    $loginUser = flowsUser($db, 'b1-login', 'standard', ['password' => password_hash($password, PASSWORD_BCRYPT, ['cost' => 4])]);
    $email = (string) (flowsUserRow($db, $loginUser)['email'] ?? '');
    flowsCheck((flowsUserRow($db, $loginUser)['data_ultimo_accesso'] ?? null) === null, 'B1.0 a new account has no last access');
    $response = (new AuthController())->login(flowsRequest('POST', '/login', ['email' => $email, 'password' => $password]), new SlimResponse(), $db);
    flowsCheck((int) ($_SESSION['user']['id'] ?? 0) === $loginUser, 'B1.1 the sign-in succeeds', $response->getHeaderLine('Location'));
    flowsCheck((flowsUserRow($db, $loginUser)['data_ultimo_accesso'] ?? null) !== null, 'B1.2 signing in records the last access');

    foreach (array_keys($_SESSION) as $key) {
        unset($_SESSION[$key]);
    }
    $autoUser = flowsUser($db, 'b1-auto');
    $token = bin2hex(random_bytes(64));
    flowsSessionRow($db, $autoUser, $token);
    $_COOKIE['remember_token'] = $token;
    $handler = new class implements RequestHandlerInterface {
        public function handle(ServerRequestInterface $request): ResponseInterface
        {
            return new SlimResponse(204);
        }
    };
    (new RememberMeMiddleware($db))->process(flowsRequest('GET', '/'), $handler);
    flowsCheck((int) ($_SESSION['user']['id'] ?? 0) === $autoUser, 'B1.3 the remember-me cookie signs the reader in');
    flowsCheck((flowsUserRow($db, $autoUser)['data_ultimo_accesso'] ?? null) !== null, 'B1.4 … and records the last access');
    $_COOKIE = [];
} catch (Throwable $e) {
    flowsCheck(false, 'uncaught ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    $sandbox['drop']();
}

flowsFinish();
