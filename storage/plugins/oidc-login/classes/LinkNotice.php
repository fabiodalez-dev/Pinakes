<?php
declare(strict_types=1);

namespace App\Plugins\OidcLogin;

use App\Support\AfterResponse;
use App\Support\EmailService;
use App\Support\I18n;
use App\Support\NotificationService;
use App\Support\RouteTranslator;
use App\Support\SecureLogger;
use App\Support\TrustedLink;

/**
 * Tells the holder of an account that an external identity opens it now.
 *
 * Whoever learns a password could link an identity of their own, and a new
 * password does not undo that: the holder has to know it is there.
 */
final class LinkNotice
{
    /**
     * Sent after the answer has gone out, once: a mail that fails is logged and
     * changes nothing. The profile and the password reset page show the link
     * whatever became of the mail.
     */
    public static function defer(\mysqli $db, string $email): void
    {
        AfterResponse::defer(static function () use ($db, $email): void {
            try {
                $locale = (new NotificationService($db))->resolveRecipientLocale($email);
                $previous = I18n::getLocale();
                I18n::setLocale($locale);
                try {
                    [$subject, $html] = self::compose();
                } finally {
                    I18n::setLocale($previous);
                }
                if (!(new EmailService($db))->sendEmail($email, $subject, $html, '', $locale)) {
                    throw new \RuntimeException('the mail server refused it');
                }
            } catch (\Throwable $e) {
                SecureLogger::error('[OidcLogin] notice of a new link failed: ' . $e->getMessage());
            }
        });
    }

    /**
     * Subject and HTML body, in the current locale.
     *
     * @return array{0: string, 1: string}
     */
    public static function compose(): array
    {
        $e = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
        $subject = __('Accesso esterno collegato al tuo account');
        $html = '<h2>' . $e($subject) . '</h2>'
            . '<p>' . $e(__("Da ora si può entrare nel tuo account anche con l'identità del servizio di accesso esterno appena collegata.")) . '</p>'
            . '<p>' . $e(__('Se non sei stato tu, cambia la password e scollega il servizio esterno dal tuo profilo: cambiare solo la password non basta.')) . '</p>';
        $profileUrl = TrustedLink::build(RouteTranslator::route('profile'));
        if ($profileUrl !== null) {
            $html .= '<p style="margin: 20px 0;"><a href="' . $e($profileUrl) . '" style="background-color: #111827; color: white; padding: 12px 24px; text-decoration: none; border-radius: 8px;">'
                . $e(__('Il mio profilo')) . '</a></p>';
        }
        return [$subject, $html];
    }
}
