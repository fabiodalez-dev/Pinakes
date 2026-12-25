<?php
declare(strict_types=1);

namespace App\Controllers;

use mysqli;
use App\Support\Csrf;
use App\Support\Mailer;
use App\Support\EmailService;
use App\Support\RouteTranslator;
use App\Support\RateLimiter;
use App\Support\SecureLogger;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class PasswordController
{
    public function forgotForm(Request $request, Response $response): Response
    {
        $csrf_token = Csrf::ensureToken();
        ob_start();
        require __DIR__ . '/../Views/auth/forgot-password.php';
        $html = ob_get_clean();
        $response->getBody()->write($html);
        return $response;
    }

    public function forgot(Request $request, Response $response, mysqli $db): Response
    {
        $data = (array) ($request->getParsedBody() ?? []);
        // CSRF validated by CsrfMiddleware
        $email = trim((string) ($data['email'] ?? ''));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $response->withHeader('Location', RouteTranslator::route('forgot_password') . '?error=invalid_email')->withStatus(302);
        }

        // Ensure MySQL and PHP use the same timezone (UTC)
        $db->query("SET SESSION time_zone = '+00:00'");

        // Rate limiting: prevent brute force attacks on password reset
        $rateLimitKey = 'forgot_password:' . strtolower($email);
        if (RateLimiter::isLimited($rateLimitKey)) {
            return $response->withHeader('Location', RouteTranslator::route('forgot_password') . '?error=rate_limit')->withStatus(302);
        }

        $stmt = $db->prepare("SELECT id, email, nome, cognome, email_verificata FROM utenti WHERE LOWER(email) = LOWER(?) LIMIT 1");
        $stmt->bind_param('s', $email);
        $stmt->execute();
        $res = $stmt->get_result();
        if ($row = $res->fetch_assoc()) {
            // Create secure token: 32 random bytes = 64 char hex string
            $resetToken = bin2hex(random_bytes(32));
            $tokenHash = hash('sha256', $resetToken);
            $expiresAt = gmdate('Y-m-d H:i:s', time() + 2 * 60 * 60); // 2 hours in UTC (was 24 for better UX)
            $stmt->close();

            $stmt = $db->prepare("UPDATE utenti SET token_reset_password = ?, data_token_reset = ? WHERE id = ?");
            $stmt->bind_param('ssi', $tokenHash, $expiresAt, $row['id']);
            $stmt->execute();
            $stmt->close();

            // Build the reset link ONLY from an operator-configured canonical /
            // trusted host, NEVER from the request Host header (which an attacker
            // controls on a catch-all vhost → reset-link poisoning, CWE-20).
            $resetPath = RouteTranslator::route('reset_password') . '?token=' . urlencode($resetToken);
            // This rule now lives in one place. It used to live only here, which
            // is exactly why the two other paths that mail the same kind of
            // link — the Mobile API's recovery and the invitation emails —
            // never received it.
            $resetUrl = \App\Support\TrustedLink::build($resetPath);

            if ($resetUrl === null) {
                // Fail closed: no trustworthy host is configured, so refuse to
                // emit a link derived from the raw Host header. Suppress this
                // email but still fall through to the generic 'sent' response
                // below so account existence is not disclosed (anti-enumeration).
                SecureLogger::error('Password reset email suppressed: neither APP_CANONICAL_URL nor APP_TRUSTED_HOSTS is configured; refusing to build the reset link from the request Host header', [
                    'user_id' => $row['id'],
                ]);
            } else {
                // Mail the address STORED on the account, never the one typed
                // in the form: LOWER(email) = LOWER(?) under a unicode_ci
                // collation also matches look-alike spellings, and the reset
                // link must only ever reach the account's own mailbox.
                $recipient = (string) ($row['email'] ?? '');
                $name = trim((string) ($row['nome'] ?? '') . ' ' . (string) ($row['cognome'] ?? ''));
                $subject = __('Recupera la tua password');
                $html = '<h2>' . __('Recupera la tua password') . '</h2>' .
                    '<p>' . __('Ciao') . ' ' . htmlspecialchars($name !== '' ? $name : $recipient, ENT_QUOTES, 'UTF-8') . ',</p>' .
                    '<p>' . __('Abbiamo ricevuto una richiesta di reset della password per il tuo account.') . '</p>' .
                    '<p>' . __('Clicca sul pulsante qui sotto per resettare la tua password:') . '</p>' .
                    '<p style="margin: 20px 0;"><a href="' . htmlspecialchars($resetUrl, ENT_QUOTES, 'UTF-8') . '" style="background-color: #111827; color: white; padding: 12px 24px; text-decoration: none; border-radius: 8px;">' . __('Resetta Password') . '</a></p>' .
                    '<p>' . __('Oppure copia e incolla questo link nel tuo browser:') . '</p>' .
                    '<p><code style="background-color: #f3f4f6; padding: 10px; display: block; word-break: break-all;">' . htmlspecialchars($resetUrl, ENT_QUOTES, 'UTF-8') . '</code></p>' .
                    '<p><strong>' . __('Nota:') . '</strong> ' . __('Questo link scadrà tra 2 ore.') . '</p>' .
                    '<p>' . __('Se non hai richiesto il reset della password, puoi ignorare questa email. Il tuo account rimane sicuro.') . '</p>';

                // Use EmailService if available, fall back to Mailer
                try {
                    $emailService = new EmailService($db);
                    $emailService->sendEmail($recipient, $subject, $html, $name);
                } catch (\Throwable $e) {
                    // Use SecureLogger (not error_log): the PHPMailer exception
                    // message can embed the recipient address, and SecureLogger
                    // applies the centralised redaction/retention.
                    \App\Support\SecureLogger::error('EmailService failed, falling back to Mailer', ['error' => $e->getMessage()]);
                    Mailer::send($recipient, $subject, $html);
                }
            }
        } else {
            $stmt->close();
        }
        return $response->withHeader('Location', RouteTranslator::route('forgot_password') . '?sent=1')->withStatus(302);
    }

    public function resetForm(Request $request, Response $response, mysqli $db): Response
    {
        $params = $request->getQueryParams();
        $token = (string) ($params['token'] ?? '');

        if (empty($token)) {
            return $response->withHeader('Location', RouteTranslator::route('forgot_password') . '?error=invalid_token')->withStatus(302);
        }

        // Ensure MySQL and PHP use the same timezone (UTC)
        $db->query("SET SESSION time_zone = '+00:00'");

        // Verify token exists and is not expired
        $tokenHash = hash('sha256', $token);
        $stmt = $db->prepare("SELECT id FROM utenti WHERE token_reset_password = ? AND data_token_reset IS NOT NULL AND data_token_reset > NOW() LIMIT 1");
        $stmt->bind_param('s', $tokenHash);
        $stmt->execute();
        $result = $stmt->get_result();
        $user = $result->fetch_assoc();
        $stmt->close();

        if (!$user) {
            return $response->withHeader('Location', RouteTranslator::route('forgot_password') . '?error=token_expired')->withStatus(302);
        }

        $csrf_token = Csrf::ensureToken();
        $resetUserId = (int) $user['id'];
        $askedToClose = self::names($params, 'close_access');
        ob_start();
        require __DIR__ . '/../Views/auth/reset-password.php';
        $html = ob_get_clean();
        $response->getBody()->write($html);
        return $response;
    }

    /**
     * The plugins named in a field of the reset form.
     *
     * @param array<array-key, mixed> $data
     * @return list<string>
     */
    private static function names(array $data, string $field): array
    {
        return array_values(array_unique(array_filter((array) ($data[$field] ?? []), 'is_string')));
    }

    public function reset(Request $request, Response $response, mysqli $db): Response
    {
        $data = (array) ($request->getParsedBody() ?? []);
        // CSRF validated by CsrfMiddleware
        $token = (string) ($data['token'] ?? '');
        // Sanitize token to prevent HTTP response splitting
        $token = str_replace(["\r", "\n"], '', $token);
        $pwd1 = (string) ($data['password'] ?? '');
        $pwd2 = (string) ($data['password_confirm'] ?? '');
        // Back to the form with the token and the ways in that were ticked: a
        // password that is refused must not untick them unnoticed.
        $asked = self::names($data, 'close_access');
        $again = static fn (string $error): Response => $response
            ->withHeader('Location', RouteTranslator::route('reset_password') . '?' . http_build_query(['token' => $token, 'error' => $error, 'close_access' => $asked]))
            ->withStatus(302);
        if ($token === '' || $pwd1 === '' || $pwd1 !== $pwd2) {
            // A key the reset page has a text for (two different passwords, or
            // one left empty); 'invalid' fell through to the generic message.
            $key = ($pwd1 !== '' && $pwd2 !== '' && $pwd1 !== $pwd2) ? 'password_mismatch' : 'missing_fields';
            return $again($key);
        }

        // Validate password complexity before checking token
        if (strlen($pwd1) < 8) {
            return $again('password_too_short');
        }

        if (strlen($pwd1) > 72) {
            return $again('password_too_long');
        }

        if (!preg_match('/[A-Z]/', $pwd1) || !preg_match('/[a-z]/', $pwd1) || !preg_match('/[0-9]/', $pwd1)) {
            return $again('password_needs_upper_lower_number');
        }

        // Ensure MySQL and PHP use the same timezone (UTC)
        $db->query("SET SESSION time_zone = '+00:00'");

        // Hash the token to look up in database (secure comparison)
        $tokenHash = hash('sha256', $token);

        // Check token: must exist, not be null, and not be expired
        $stmt = $db->prepare("SELECT id, data_token_reset FROM utenti WHERE token_reset_password = ? AND data_token_reset IS NOT NULL AND data_token_reset > NOW() LIMIT 1");
        $stmt->bind_param('s', $tokenHash);
        $stmt->execute();
        $res = $stmt->get_result();
        if ($row = $res->fetch_assoc()) {
            $uid = (int) $row['id'];
            $stmt->close();

            $hash = password_hash($pwd1, PASSWORD_DEFAULT);

            // The write and the revocations are one act, not two. In autocommit
            // the UPDATE would land on its own and a revocation that failed
            // afterwards would leave the account with a new password and the
            // old access still open — while this page said the recovery had
            // worked. Rolling back instead leaves the reset token unused, so
            // the link in the mailbox still works and the person can retry.
            //
            // Recovering an account has to end the access the old password was
            // protecting. A remember-me cookie and a Mobile API token both
            // outlive the session that made them, so without this someone who
            // held one kept their way in across the very act performed to take
            // the account back. Nothing is kept: whoever is at this page holds
            // a link sent to the address, not necessarily the owner's browser.
            try {
                \App\Support\CredentialRevoker::atomically($db, static function () use ($db, $hash, $uid, $data, $asked): void {
                    // A plugin turned on while this request was under way has
                    // not been loaded: it could not say that the account has
                    // another way in, and has already looked for the accounts
                    // recovered while it was off. The next attempt asks it.
                    if (!\App\Support\PluginManager::holdsAllFor($db, 'password.reset')) {
                        throw new \RuntimeException('a plugin with a say in this was turned on in the meantime');
                    }
                    $stmt = $db->prepare("UPDATE utenti SET password = ?, token_reset_password = NULL, data_token_reset = NULL WHERE id = ?");
                    if ($stmt === false) {
                        throw new \RuntimeException($db->error);
                    }
                    $stmt->bind_param('si', $hash, $uid);
                    $stmt->execute();
                    $stmt->close();

                    \App\Support\CredentialRevoker::revokeAll($db, $uid, false);
                    // Ways in that a plugin added and this form asked to close.
                    // Each plugin names those it has closed: one that failed, or
                    // was turned off while the page was open, names nothing, and
                    // the reset is undone instead of saying "done".
                    // One that the form did not offer to close answers false.
                    $closed = \App\Support\Hooks::apply('password.reset', [], [$uid, $asked, self::names($data, 'close_access_offered')]);
                    if (!is_array($closed) || array_diff($asked, $closed) !== []) {
                        throw new \RuntimeException('a way in that the form asked to close is still open');
                    }
                });
            } catch (\Throwable $e) {
                \App\Support\SecureLogger::error(
                    '[PasswordController] Reset rolled back: the password was not changed because the old access could not be revoked',
                    ['user_id' => $uid, 'error' => $e->getMessage()]
                );

                // Carry the token, like every other error on this page: the
                // rollback kept it valid on purpose, and a form without it is
                // a form nobody can submit.
                return $again('server');
            }

            return $response->withHeader('Location', RouteTranslator::route('login') . '?reset=1')->withStatus(302);
        }
        $stmt->close();
        return $response->withHeader('Location', RouteTranslator::route('reset_password') . '?error=invalid_token')->withStatus(302);
    }

}
