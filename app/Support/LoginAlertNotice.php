<?php
declare(strict_types=1);

namespace App\Support;

/**
 * Tells an account holder that sign-in attempts on their account are failing
 * from several different addresses.
 *
 * The account is NOT locked: locking it would let anyone who knows an email
 * address keep its owner out. The per-address limit (AuthController) slows
 * each address down; this notice is what the owner gets when the guessing is
 * spread over many of them. AuthController decides when (once per window);
 * this class only writes and sends the mail, in the holder's language.
 */
final class LoginAlertNotice
{
    /** Never throws. @return bool whether EmailService reported the mail as sent */
    public static function send(\mysqli $db, string $email): bool
    {
        try {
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
            SecureLogger::error('[Auth] login alert mail failed (errno ' . (int) $e->getCode() . ')');
            return false;
        }
    }

    /**
     * Subject and HTML body, in the current locale.
     *
     * @return array{0: string, 1: string}
     */
    public static function compose(): array
    {
        $forgotUrl = TrustedLink::build(RouteTranslator::route('forgot_password'));

        $subject = __('Tentativi di accesso al tuo account');
        $html = '<h2>' . htmlspecialchars($subject, ENT_QUOTES, 'UTF-8') . '</h2>'
            . '<p>' . htmlspecialchars(__('Abbiamo rilevato diversi tentativi di accesso non riusciti al tuo account, provenienti da indirizzi diversi.'), ENT_QUOTES, 'UTF-8') . '</p>'
            . '<p>' . htmlspecialchars(__('Il tuo account non è stato bloccato: puoi continuare ad accedere normalmente.'), ENT_QUOTES, 'UTF-8') . '</p>'
            . '<p>' . htmlspecialchars(__('Se non sei stato tu, ti consigliamo di cambiare la password.'), ENT_QUOTES, 'UTF-8') . '</p>';
        if ($forgotUrl !== null) {
            $html .= '<p style="margin: 20px 0;"><a href="' . htmlspecialchars($forgotUrl, ENT_QUOTES, 'UTF-8') . '" style="background-color: #111827; color: white; padding: 12px 24px; text-decoration: none; border-radius: 8px;">'
                . htmlspecialchars(__('Reimposta password'), ENT_QUOTES, 'UTF-8') . '</a></p>';
        }
        $html .= '<p>' . htmlspecialchars(__('Se sei stato tu a sbagliare la password, puoi ignorare questa email.'), ENT_QUOTES, 'UTF-8') . '</p>';

        return [$subject, $html];
    }
}
