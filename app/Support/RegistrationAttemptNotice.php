<?php
declare(strict_types=1);

namespace App\Support;

/**
 * Someone asked to register an address that already has an account.
 *
 * Registration answers such a request exactly like a new signup ("check your
 * email"), so an anonymous visitor cannot tell members from non-members. The
 * account holder gets this notice instead: someone tried to register with
 * your address; sign in or reset your password; ignore it if it was not you.
 * No reset token is minted: an anonymous caller must not be able to trigger
 * resets. The one exception is an account whose address was never verified:
 * its holder cannot sign in, and "register again" is what the expired-link
 * message used to suggest, so that account gets a fresh verification link
 * instead of the notice (same budget, same deferred send, same answer).
 *
 * Shared by the web form (RegistrationController) and the app API
 * (mobile-api AuthController), so the text and the limit are the same: at
 * most MAX_PER_WINDOW notices per address per WINDOW_SECONDS, counted
 * together for the two channels. Once the budget is spent the answer does not
 * change, the holder just gets no further notice that day.
 */
final class RegistrationAttemptNotice
{
    public const MAX_PER_WINDOW = 3;
    public const WINDOW_SECONDS = 86400;

    public static function rateLimitKey(string $email): string
    {
        return 'register_notice:' . strtolower(trim($email));
    }

    /**
     * Whether an account already uses $email. Reads the database, so a second
     * call can answer differently. Throws when the lookup fails.
     *
     * @phpstan-impure
     */
    public static function emailRegistered(\mysqli $db, string $email): bool
    {
        return self::registeredAddress($db, $email) !== null;
    }

    /**
     * The address as stored on the account that $email matches, or null.
     * The column collation is case- and accent-insensitive, so the submitted
     * string can differ from the stored one: the notice and its rate limit
     * always use the stored address, never what the visitor typed, so a
     * look-alike mailbox cannot receive the holder's notice.
     *
     * @phpstan-impure
     */
    public static function registeredAddress(\mysqli $db, string $email): ?string
    {
        $stmt = $db->prepare('SELECT email FROM utenti WHERE email = ? LIMIT 1');
        if ($stmt === false) {
            throw new \RuntimeException('Unable to prepare the email lookup');
        }
        try {
            $stmt->bind_param('s', $email);
            $stmt->execute();
            $res = $stmt->get_result();
            $row = $res instanceof \mysqli_result ? $res->fetch_row() : null;
            return is_array($row) && is_string($row[0]) && $row[0] !== '' ? $row[0] : null;
        } finally {
            $stmt->close();
        }
    }

    /**
     * Mail the notice to the holder of $email, in the holder's language, unless
     * the per-address budget is spent. Never throws.
     *
     * This class itself never logs the address: its own failure log carries
     * only the tag and the errno. A send that fails inside EmailService is
     * logged there like any other outgoing mail of the application ("Failed to
     * send email to <address>", server error log) and send() then returns
     * false. The budget is spent either way.
     *
     * @return bool true when a send was attempted and EmailService reported success
     */
    public static function send(\mysqli $db, string $email, string $logTag = 'Registration'): bool
    {
        try {
            $stored = self::registeredAddress($db, $email);
            if ($stored === null) {
                return false;
            }
            $email = $stored;
            if (RateLimiter::isLimited(self::rateLimitKey($email), self::MAX_PER_WINDOW, self::WINDOW_SECONDS)) {
                return false;
            }

            $unverifiedId = self::unverifiedAccountId($db, $email);
            if ($unverifiedId !== null) {
                return self::resendVerification($db, $unverifiedId);
            }

            // Written in the holder's language, not the caller's.
            $locale   = (new NotificationService($db))->resolveRecipientLocale($email);
            $previous = I18n::getLocale();
            I18n::setLocale($locale);
            try {
                [$subject, $html] = self::compose();
            } finally {
                I18n::setLocale($previous);
            }

            return (new EmailService($db))->sendEmail($email, $subject, $html, '', $locale);
        } catch (\Throwable $e) {
            SecureLogger::error('[' . $logTag . '] registration notice to an existing account failed (errno ' . (int) $e->getCode() . ')');
            return false;
        }
    }

    /** Lifetime of a verification link, as at registration (RegistrationController). */
    private const VERIFY_TOKEN_SECONDS = 86400;

    /**
     * The id of the account on $email when it is a registration still in
     * progress (never verified, awaiting verification), else null.
     *
     * Only a suspended account that still holds a verification token
     * qualifies: an expired link keeps the column set, while the
     * administrator's suspension (UsersController::update) and "deletion"
     * (UsersController::delete) clear it on purpose so no link can
     * reactivate the account. Minting one here would undo that. An active,
     * unverified account was approved with its own activation link, which an
     * anonymous visitor must not be able to replace. Those holders get the
     * ordinary notice instead; the visitor's answer is the same either way.
     */
    private static function unverifiedAccountId(\mysqli $db, string $email): ?int
    {
        $stmt = $db->prepare("SELECT id FROM utenti WHERE email = ? AND email_verificata = 0 AND stato = 'sospeso' AND token_verifica_email IS NOT NULL LIMIT 1");
        $stmt->bind_param('s', $email);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_row();
        $stmt->close();
        return is_array($row) ? (int) $row[0] : null;
    }

    /**
     * Replace the verification token of an unverified account and mail the
     * holder the registration email again, which carries the new link (the
     * same email, in the holder's language, a new signup receives). The
     * account's state is not touched: verifying still leads to approval where
     * the library requires it.
     *
     * The mail reads the token from the row, so it is written first. When the
     * mail does not go out (no trusted host for the link, a transport error)
     * and the link the holder already has was still valid, that link is put
     * back: otherwise it would stop working with no new one to replace it. An
     * expired link is not restored: it opened nothing anyway.
     */
    private static function resendVerification(\mysqli $db, int $userId): bool
    {
        $read = $db->prepare('SELECT token_verifica_email, data_token_verifica FROM utenti WHERE id = ?');
        $read->bind_param('i', $userId);
        $read->execute();
        $previous = $read->get_result()->fetch_assoc();
        $read->close();
        $previousToken = is_array($previous) && is_string($previous['token_verifica_email'] ?? null) ? $previous['token_verifica_email'] : null;
        $previousExpiry = is_array($previous) && is_string($previous['data_token_verifica'] ?? null) ? $previous['data_token_verifica'] : null;

        $token = bin2hex(random_bytes(24));
        // Stored in UTC and compared with NOW() under time_zone '+00:00', as
        // RegistrationController::verifyEmail() does.
        $expires = gmdate('Y-m-d H:i:s', time() + self::VERIFY_TOKEN_SECONDS);
        $stmt = $db->prepare('UPDATE utenti SET token_verifica_email = ?, data_token_verifica = ? WHERE id = ? AND email_verificata = 0 AND stato = \'sospeso\' AND token_verifica_email IS NOT NULL');
        $stmt->bind_param('ssi', $token, $expires, $userId);
        $stmt->execute();
        $changed = $stmt->affected_rows === 1;
        $stmt->close();
        if (!$changed) {
            return false;
        }

        $sent = false;
        try {
            $sent = (new NotificationService($db))->sendUserRegistrationPending($userId);
            return $sent;
        } finally {
            if (!$sent && $previousToken !== null && $previousExpiry !== null && $previousExpiry > gmdate('Y-m-d H:i:s')) {
                // Only while the row still holds the token written above: a
                // verification or a newer attempt since then is left alone.
                $restore = $db->prepare('UPDATE utenti SET token_verifica_email = ?, data_token_verifica = ? WHERE id = ? AND token_verifica_email = ?');
                $restore->bind_param('ssis', $previousToken, $previousExpiry, $userId, $token);
                $restore->execute();
                $restore->close();
            }
        }
    }

    /**
     * Subject and HTML body of the notice, in the current locale.
     *
     * @return array{0: string, 1: string}
     */
    public static function compose(): array
    {
        $loginUrl  = TrustedLink::build(RouteTranslator::route('login'));
        $forgotUrl = TrustedLink::build(RouteTranslator::route('forgot_password'));

        $subject = __('Tentativo di registrazione con il tuo indirizzo email');
        $html = '<h2>' . htmlspecialchars($subject, ENT_QUOTES, 'UTF-8') . '</h2>'
            . '<p>' . htmlspecialchars(__('Qualcuno ha provato a registrarsi con questo indirizzo email, ma esiste già un account associato.'), ENT_QUOTES, 'UTF-8') . '</p>'
            . '<p>' . htmlspecialchars(__('Se sei stato tu, accedi con le tue credenziali oppure reimposta la password.'), ENT_QUOTES, 'UTF-8') . '</p>';
        $links = [];
        if ($loginUrl !== null) {
            $links[] = '<a href="' . htmlspecialchars($loginUrl, ENT_QUOTES, 'UTF-8') . '" style="background-color: #111827; color: white; padding: 12px 24px; text-decoration: none; border-radius: 8px;">' . htmlspecialchars(__('Accedi'), ENT_QUOTES, 'UTF-8') . '</a>';
        }
        if ($forgotUrl !== null) {
            $links[] = '<a href="' . htmlspecialchars($forgotUrl, ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars(__('Reimposta password'), ENT_QUOTES, 'UTF-8') . '</a>';
        }
        if ($links !== []) {
            $html .= '<p style="margin: 20px 0;">' . implode(' &nbsp; ', $links) . '</p>';
        }
        $html .= '<p>' . htmlspecialchars(__('Se non sei stato tu, puoi ignorare questa email.'), ENT_QUOTES, 'UTF-8') . '</p>';

        return [$subject, $html];
    }
}
