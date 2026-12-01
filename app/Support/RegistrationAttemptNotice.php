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
 * No token is minted: an anonymous caller must not be able to trigger resets.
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
