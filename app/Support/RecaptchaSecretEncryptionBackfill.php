<?php
declare(strict_types=1);

namespace App\Support;

use mysqli;

/**
 * 0.9.7: encrypt the reCAPTCHA secret an existing installation holds in clear
 * text.
 *
 * Since 0.9.7 Settings › Contacts stores `contacts.recaptcha_secret_key` as
 * ENC:v2: (SettingsEncryption, bound to its category/key like the SMTP
 * password) and ConfigStore decrypts it for every form that verifies. Clear
 * text saved by an earlier release keeps working — decrypt() returns it as it
 * is — but it would stay in clear text until an administrator happened to
 * save that page again. This encrypts it on upgrade.
 *
 * PHP, not a migration SQL file: the value has to be encrypted with the
 * application's key, which SQL does not have.
 *
 * Idempotent and conservative:
 *  - a value that is already ciphertext (any ENC: form) is never touched, so a
 *    second run cannot wrap it twice;
 *  - an empty value or a missing row is left alone (no secret: no reCAPTCHA);
 *  - without an encryption key nothing is written and false is returned: the
 *    clear text stays readable and the forms keep verifying, and the next
 *    maintenance pass or upgrade run tries again.
 * It never throws — a failure is logged and reported as false.
 */
final class RecaptchaSecretEncryptionBackfill
{
    private const CATEGORY = 'contacts';
    private const KEY = 'recaptcha_secret_key';

    public static function run(mysqli $db): bool
    {
        try {
            $category = self::CATEGORY;
            $key = self::KEY;
            $stmt = $db->prepare('SELECT setting_value FROM system_settings WHERE category = ? AND setting_key = ? LIMIT 1');
            $stmt->bind_param('ss', $category, $key);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_row();
            $stmt->close();

            $current = $row === null ? '' : (string) ($row[0] ?? '');
            if (trim($current) === '' || str_starts_with($current, SettingsEncryption::PREFIX)) {
                return true; // nothing stored, or already encrypted
            }

            // Throws when no encryption key is configured: caught below, the
            // clear text is left exactly as it is.
            $encrypted = SettingsEncryption::encrypt($current, $category, $key);

            // Guarded on the value read above: a save made by an administrator
            // between the read and this write is not overwritten.
            $stmt = $db->prepare('UPDATE system_settings SET setting_value = ? WHERE category = ? AND setting_key = ? AND setting_value = ?');
            $stmt->bind_param('ssss', $encrypted, $category, $key, $current);
            $stmt->execute();
            $stmt->close();

            // The cross-request settings cache holds the stored value.
            ConfigStore::clearCache();

            return true;
        } catch (\Throwable $e) {
            SecureLogger::error('[RecaptchaSecretEncryptionBackfill] the reCAPTCHA secret was not encrypted', ['error' => $e->getMessage()]);

            return false;
        }
    }
}
