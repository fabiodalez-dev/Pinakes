<?php
declare(strict_types=1);

/**
 * reCAPTCHA secret — encrypted at rest, readable by every form that verifies.
 *
 * The secret key was stored in system_settings in clear text and printed back
 * into the admin settings page. It is now stored like the SMTP password
 * (SettingsEncryption, ENC:v2: with the category/key bound as AAD), and the
 * admin field is write-only.
 *
 * The known way for this to go wrong is a reader that was not taught to
 * decrypt: it hands the ciphertext to Google, Google refuses it, and that one
 * form answers "verifica reCAPTCHA fallita" (422 on the donation form) for
 * every visitor. So every reader is driven here with the secret in BOTH
 * shapes an installation can hold — encrypted, and the clear text saved by an
 * earlier release — and what is asserted is the secret that reaches Google's
 * verifier (an injected transport, as tests/desiderata-recaptcha.unit.php does).
 *
 *   1. Saving from Settings › Contacts stores ENC:v2:…, not the secret.
 *   2. Contact form, encrypted secret: verified, accepted.
 *   3. Contact form, legacy clear-text secret: verified, accepted.
 *   4. Donation form (desiderata plugin), encrypted secret: verified, not 422.
 *   5. Donation form, legacy clear-text secret: verified, not 422.
 *   6. The settings page rendered for the admin holds neither the secret nor
 *      its ciphertext; for staff it stays masked and disabled.
 *   7. Saving with the field empty leaves the secret unchanged; removing it
 *      takes the explicit checkbox; a staff save cannot touch it.
 *   8. No encryption key: the save is refused and the stored value stays,
 *      exactly as the SMTP password save behaves.
 *   9. A ciphertext that cannot be decrypted fails closed: the form refuses,
 *      it does not skip the verification.
 *
 * Run: php tests/flows-d4-recaptcha-secret-encryption.unit.php
 */

require __DIR__ . '/helpers/flows-d4-harness.php';
require D4::$root . '/storage/plugins/desiderata/wrapper.php';

use App\Controllers\ContactController;
use App\Controllers\SettingsController;
use App\Support\ConfigStore;
use App\Support\SessionRoleRevalidator;
use App\Support\SettingsEncryption;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

/** Records what was sent to Google and answers with canned JSON. */
final class D4RecaptchaProbe implements \ReCaptcha\RequestMethod
{
    public int $calls = 0;
    /** @var array<string,mixed> */
    public array $last = [];

    public function __construct(private string $action)
    {
    }

    public function submit(\ReCaptcha\RequestParameters $params): string
    {
        $this->calls++;
        $this->last = $params->toArray();

        return (string) json_encode([
            'success' => true, 'score' => 0.9, 'action' => $this->action,
            'challenge_ts' => gmdate('Y-m-d\TH:i:s\Z'), 'hostname' => 'localhost',
        ]);
    }
}

/** Mail never leaves this process. */
final class D4RecaptchaMail extends \App\Support\EmailService
{
    public function sendEmail(string $to, string $subject, string $body, string $toName = '', ?string $locale = null, array $attachments = []): bool
    {
        return true;
    }
}

// The web bootstrap loads .env into $_ENV; a bare CLI process has none of it.
foreach (D4::$env as $key => $value) {
    if (!array_key_exists($key, $_ENV)) {
        $_ENV[$key] = $value;
    }
}
$_ENV['PINAKES_E2E_BYPASS_RATE_LIMIT'] = '';
// An environment without any encryption key (CI) gets one for this run.
$restoreEncryptionKey = D4::ensureEncryptionKey();

$db = D4::db();
$run = bin2hex(random_bytes(4));
$prefix = "zzd4r{$run}";
$secret = "6L{$prefix}-SECRET-" . bin2hex(random_bytes(6));
$secretRow = D4::settingRow($db, 'contacts', 'recaptcha_secret_key');
$siteRow = D4::settingRow($db, 'contacts', 'recaptcha_site_key');
// Every Settings › Contacts save below writes all of these keys: each one is
// put back exactly as found (an absent row stays absent).
$contactKeys = ['page_title', 'page_content', 'contact_email', 'contact_phone', 'google_maps_embed', 'privacy_text', 'notification_email'];
$contactRows = [];
foreach ($contactKeys as $key) {
    $contactRows[$key] = D4::settingRow($db, 'contacts', $key);
}
$restored = false;
// Armed before the first write: a leaked test secret makes the real contact
// and donation forms of this installation refuse every visitor.
register_shutdown_function(static function () use ($db, $secretRow, $siteRow, $contactRows, &$restored): void {
    if ($restored) {
        return;
    }
    try {
        D4::restoreSetting($db, 'contacts', 'recaptcha_secret_key', $secretRow);
        D4::restoreSetting($db, 'contacts', 'recaptcha_site_key', $siteRow);
        foreach ($contactRows as $key => $row) {
            D4::restoreSetting($db, 'contacts', $key, $row);
        }
    } catch (\Throwable) {
        // Only reached when the run never got to its finally block.
    }
});
$userIds = [];
$bookIds = [];
$notificationMark = (int) $db->query('SELECT COALESCE(MAX(id), 0) FROM admin_notifications')->fetch_row()[0];

$rawSecret = static fn (): ?string => D4::settingRow($db, 'contacts', 'recaptcha_secret_key')[0] ?? null;
$mkUser = static function (string $tipo) use ($db, $prefix, $run, &$userIds): int {
    $email = "{$prefix}-{$tipo}@example.invalid";
    $card = strtoupper(substr("D4R{$run}{$tipo}", 0, 20));
    $stmt = $db->prepare("INSERT INTO utenti (codice_tessera, nome, cognome, email, password, stato, tipo_utente, email_verificata) VALUES (?, 'Recaptcha', ?, ?, 'x', 'attivo', ?, 1)");
    $stmt->bind_param('ssss', $card, $prefix, $email, $tipo);
    $stmt->execute();
    $stmt->close();
    $userIds[] = (int) $db->insert_id;
    return (int) $db->insert_id;
};
$as = static function (int $userId, string $tipo): void {
    $_SESSION = [
        'user' => ['id' => $userId, 'tipo_utente' => $tipo, 'stato' => 'attivo', 'name' => 'Recaptcha'],
        'csrf_token' => 'flows-d4-recaptcha',
        'csrf_token_time' => time(),
    ];
    SessionRoleRevalidator::reset();
};
/** A save of Settings › Contacts with the current values and the given secret fields. */
$save = static function (array $secretFields) use ($db): void {
    $current = [];
    foreach (['page_title', 'page_content', 'contact_email', 'contact_phone', 'google_maps_embed', 'privacy_text', 'recaptcha_site_key', 'notification_email'] as $key) {
        $current[$key] = (string) (D4::settingRow($db, 'contacts', $key)[0] ?? '');
    }
    unset($_SESSION['error_message'], $_SESSION['success_message']);
    $request = (new ServerRequestFactory())->createServerRequest('POST', '/admin/settings/contacts')->withParsedBody($current + $secretFields);
    (new SettingsController())->updateContactSettings($request, new Response(), $db);
    ConfigStore::clearCache();
};
$contactAccepted = static function (string $tag) use ($db, $prefix): array {
    $probe = new D4RecaptchaProbe('contact_form');
    $controller = new ContactController();
    if (!method_exists($controller, 'setRecaptchaTransport')) {
        return ['location' => '(ContactController has no injectable reCAPTCHA transport)', 'sent' => null, 'calls' => 0, 'stored' => 0];
    }
    $controller->setRecaptchaTransport($probe);
    $request = (new ServerRequestFactory())->createServerRequest('POST', '/contatti/invia', ['REMOTE_ADDR' => '198.51.100.9'])
        ->withParsedBody([
            'nome' => 'Mario', 'cognome' => "{$prefix} {$tag}", 'email' => "{$prefix}@example.invalid",
            'messaggio' => 'Prova', 'privacy' => '1', 'recaptcha_token' => 'token-from-the-browser',
        ]);
    $response = $controller->submitForm($request, new Response(), $db);
    $cognome = "{$prefix} {$tag}";
    $stmt = $db->prepare('SELECT COUNT(*) FROM contact_messages WHERE cognome = ?');
    $stmt->bind_param('s', $cognome);
    $stmt->execute();
    $stored = (int) $stmt->get_result()->fetch_row()[0];
    $stmt->close();
    return ['location' => $response->getHeaderLine('Location'), 'sent' => $probe->last['secret'] ?? null, 'calls' => $probe->calls, 'stored' => $stored];
};

try {
    D4::app($db);
    $admin = $mkUser('admin');
    $staff = $mkUser('staff');
    D4::setSetting($db, 'contacts', 'recaptcha_site_key', 'flows-d4-site-key');
    // ContactController mails every accepted message to this address with the
    // real Mailer (no injection point): emptied for the run, so the contact
    // form exercised below never sends a real e-mail.
    D4::setSetting($db, 'contacts', 'notification_email', '');

    // -----------------------------------------------------------------------
    D4::section('1. The saved secret is encrypted at rest');
    // -----------------------------------------------------------------------
    $as($admin, 'admin');
    $save(['recaptcha_secret_key' => $secret]);
    $stored = (string) $rawSecret();
    D4::check(str_starts_with($stored, 'ENC:v2:'), 'system_settings holds an ENC:v2: value', substr($stored, 0, 12));
    D4::check(!str_contains($stored, $secret), 'which does not contain the secret');
    D4::check(SettingsEncryption::decrypt($stored, 'contacts', 'recaptcha_secret_key') === $secret, 'and decrypts to it under its own category/key');
    D4::check(SettingsEncryption::decrypt($stored, 'email', 'smtp_password') === null, 'but not when moved to another setting (AAD)');
    $encrypted = $stored;

    // -----------------------------------------------------------------------
    D4::section('2. Contact form with the encrypted secret');
    // -----------------------------------------------------------------------
    $r = $contactAccepted('cifrato');
    D4::check($r['calls'] === 1 && $r['sent'] === $secret, 'the verifier receives the real secret, not the ciphertext', json_encode($r['sent']));
    D4::check(str_contains($r['location'], 'success=1') && $r['stored'] === 1, 'the message is accepted and stored', $r['location']);

    // -----------------------------------------------------------------------
    D4::section('3. Contact form with a legacy clear-text secret');
    // -----------------------------------------------------------------------
    D4::setSetting($db, 'contacts', 'recaptcha_secret_key', $secret);
    $r = $contactAccepted('chiaro');
    D4::check($r['calls'] === 1 && $r['sent'] === $secret, 'the verifier receives the secret as stored', json_encode($r['sent']));
    D4::check(str_contains($r['location'], 'success=1') && $r['stored'] === 1, 'the message is accepted and stored', $r['location']);

    // -----------------------------------------------------------------------
    D4::section('4–5. Donation form (desiderata) with both shapes');
    // -----------------------------------------------------------------------
    $plugin = new DesiderataPlugin($db, new App\Support\HookManager($db));
    $plugin->ensureSchema();
    $plugin->setEmailService(new D4RecaptchaMail($db));
    $bookId = (new App\Models\BookRepository($db))->createBasic(['titolo' => "{$prefix} cercato", 'copie_totali' => 0, 'is_desiderata' => 1]);
    $bookIds[] = $bookId;
    $offers = static fn (): int => (int) $db->query("SELECT COUNT(*) FROM desiderata_offers WHERE title LIKE '" . $db->real_escape_string($prefix) . "%'")->fetch_row()[0];
    foreach (['cifrato' => $encrypted, 'chiaro' => $secret] as $shape => $value) {
        D4::setSetting($db, 'contacts', 'recaptcha_secret_key', $value);
        $probe = new D4RecaptchaProbe('desiderata_offer');
        $plugin->setRecaptchaTransport($probe);
        $_SESSION = [];
        $before = $offers();
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/desiderata/offers')->withParsedBody([
            'donor_name' => 'Donatore', 'donor_email' => "{$prefix}-{$shape}@example.invalid", 'title' => "{$prefix} {$shape}",
            'consent' => '1', 'book_id' => (string) $bookId, 'recaptcha_token' => 'token-from-the-browser',
        ]);
        $response = $plugin->offer($request, new Response());
        D4::check($probe->calls === 1 && ($probe->last['secret'] ?? null) === $secret, "[{$shape}] the verifier receives the real secret", json_encode($probe->last['secret'] ?? null));
        D4::check($response->getStatusCode() !== 422 && $response->getStatusCode() === 303, "[{$shape}] the donation is accepted, not answered 422", 'status ' . $response->getStatusCode());
        D4::check($offers() === $before + 1, "[{$shape}] exactly one proposal is written");
    }
    $plugin->setRecaptchaTransport(null);

    // -----------------------------------------------------------------------
    D4::section('6. The settings page never prints the secret');
    // -----------------------------------------------------------------------
    foreach (['cifrato' => $encrypted, 'chiaro' => $secret] as $shape => $value) {
        D4::setSetting($db, 'contacts', 'recaptcha_secret_key', $value);
        $as($admin, 'admin');
        $page = D4::get($db, '/admin/settings', ['tab' => 'contacts']);
        D4::check($page['status'] === 200 && str_contains($page['body'], 'name="recaptcha_secret_key"'), "[{$shape}] admin: the page renders with the secret field", 'status ' . $page['status'] . ' ' . $page['error']);
        D4::check(!str_contains($page['body'], $secret), "[{$shape}] admin: the HTML does not contain the secret");
        D4::check(!str_contains($page['body'], 'ENC:v2:') && !str_contains($page['body'], substr($encrypted, 7, 24)), "[{$shape}] admin: nor its ciphertext");
        preg_match('#<input[^>]*name="recaptcha_secret_key"[^>]*>#s', $page['body'], $m);
        D4::check(isset($m[0]) && preg_match('#\svalue="[^"]+"#', $m[0]) === 0, "[{$shape}] admin: the field carries no value", $m[0] ?? '(no field)');
        D4::check(isset($m[0]) && preg_match('#placeholder="[^"]+"#', $m[0]) === 1, "[{$shape}] admin: a placeholder says a key is already set", $m[0] ?? '');
        D4::check(str_contains($page['body'], 'name="recaptcha_secret_key_clear"'), "[{$shape}] admin: an explicit control removes the key");
        D4::check(!str_contains($page['body'], 'id="recaptcha-secret-unreadable"'), "[{$shape}] admin: a readable key raises no warning");

        $as($staff, 'staff');
        $page = D4::get($db, '/admin/settings', ['tab' => 'contacts']);
        D4::check($page['status'] === 200 && !str_contains($page['body'], $secret) && !str_contains($page['body'], 'ENC:v2:'), "[{$shape}] staff: nothing of the secret in the HTML", 'status ' . $page['status']);
        D4::check(!str_contains($page['body'], 'name="recaptcha_secret_key"') && !str_contains($page['body'], 'name="recaptcha_secret_key_clear"'), "[{$shape}] staff: the field stays disabled and unsubmittable");
    }
    D4::setSetting($db, 'contacts', 'recaptcha_secret_key', '');
    $as($admin, 'admin');
    $page = D4::get($db, '/admin/settings', ['tab' => 'contacts']);
    preg_match('#<input[^>]*name="recaptcha_secret_key"[^>]*>#s', $page['body'], $m);
    D4::check(isset($m[0]) && preg_match('#placeholder="[^"]+"#', $m[0]) === 0 && !str_contains($page['body'], 'name="recaptcha_secret_key_clear"'), 'no key stored: no "already set" placeholder, nothing to remove', $m[0] ?? '');

    // -----------------------------------------------------------------------
    D4::section('7. An empty field leaves the secret alone');
    // -----------------------------------------------------------------------
    D4::setSetting($db, 'contacts', 'recaptcha_secret_key', $encrypted);
    $as($admin, 'admin');
    $save(['recaptcha_secret_key' => '']);
    D4::check($rawSecret() === $encrypted, 'admin save, field empty: the stored value is byte for byte the same');
    $save([]);
    D4::check($rawSecret() === $encrypted, 'admin save, field absent: unchanged');
    D4::setSetting($db, 'contacts', 'recaptcha_secret_key', $secret);
    $save(['recaptcha_secret_key' => '']);
    D4::check($rawSecret() === $secret, 'a legacy clear-text value is not touched by an empty save either');
    D4::setSetting($db, 'contacts', 'recaptcha_secret_key', $encrypted);
    $as($staff, 'staff');
    $save(['recaptcha_secret_key' => 'staff-attempt', 'recaptcha_secret_key_clear' => '1']);
    D4::check($rawSecret() === $encrypted, 'a staff save can neither replace nor remove it');
    $as($admin, 'admin');
    $newSecret = $secret . '-nuovo';
    $save(['recaptcha_secret_key' => $newSecret]);
    $stored = (string) $rawSecret();
    D4::check(str_starts_with($stored, 'ENC:v2:') && SettingsEncryption::decrypt($stored, 'contacts', 'recaptcha_secret_key') === $newSecret, 'a new value replaces it, encrypted');
    $save(['recaptcha_secret_key' => '', 'recaptcha_secret_key_clear' => '1']);
    D4::check($rawSecret() === '', 'the explicit control removes it');
    $r = $contactAccepted('senza');
    D4::check($r['calls'] === 0 && str_contains($r['location'], 'success=1'), 'with no secret the form works without verification, as before', $r['location']);

    // -----------------------------------------------------------------------
    D4::section('8. Without an encryption key the save is refused');
    // -----------------------------------------------------------------------
    D4::setSetting($db, 'contacts', 'recaptcha_secret_key', $secret);
    $restoreKeyForSection = D4::withoutEncryptionKey();
    try {
        $save(['recaptcha_secret_key' => 'another-secret']);
        D4::check($rawSecret() === $secret, 'the save is refused: the stored value is left as it was', (string) $rawSecret());
        D4::check($rawSecret() !== 'another-secret' && !str_contains((string) $rawSecret(), 'another-secret'), 'the new secret is not stored in clear text');
        D4::check((string) ($_SESSION['error_message'] ?? '') !== '', 'and the administrator is told the key could not be saved');
        D4::setSetting($db, 'contacts', 'recaptcha_secret_key', $encrypted);
        $save(['recaptcha_secret_key' => 'another-secret']);
        D4::check($rawSecret() === $encrypted, 'an encrypted value already stored is left intact too');
        D4::setSetting($db, 'contacts', 'recaptcha_secret_key', $secret);
        $r = $contactAccepted('nokey');
        D4::check($r['sent'] === $secret && str_contains($r['location'], 'success=1'), 'a clear-text secret keeps verifying without an encryption key', $r['location']);
    } finally {
        $restoreKeyForSection();
    }

    // -----------------------------------------------------------------------
    D4::section('9. An unreadable ciphertext fails closed');
    // -----------------------------------------------------------------------
    D4::setSetting($db, 'contacts', 'recaptcha_secret_key', 'ENC:v2:' . base64_encode(random_bytes(60)));
    $controller = new ContactController();
    if (method_exists($controller, 'setRecaptchaTransport')) {
        // Google's answer to a secret it does not know.
        $controller->setRecaptchaTransport(new class implements \ReCaptcha\RequestMethod {
            public function submit(\ReCaptcha\RequestParameters $params): string
            {
                return (string) json_encode(['success' => false, 'error-codes' => ['invalid-input-secret']]);
            }
        });
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/contatti/invia')->withParsedBody([
            'nome' => 'Mario', 'cognome' => "{$prefix} rotto", 'email' => "{$prefix}@example.invalid",
            'messaggio' => 'Prova', 'privacy' => '1', 'recaptcha_token' => 'token',
        ]);
        $response = $controller->submitForm($request, new Response(), $db);
        D4::check(str_contains($response->getHeaderLine('Location'), 'error=recaptcha'), 'the form refuses instead of skipping the check', $response->getHeaderLine('Location'));
        // The administrator is the one who can fix it, and the page used to
        // say only "already set": it now says the stored key cannot be read.
        $as($admin, 'admin');
        $page = D4::get($db, '/admin/settings', ['tab' => 'contacts']);
        $warning = preg_match('#<div[^>]*id="recaptcha-secret-unreadable"[^>]*>.*?</div>\s*</div>\s*</div>#s', $page['body'], $w) === 1 ? $w[0] : '';
        D4::check($page['status'] === 200 && $warning !== '', 'admin: the Contacts tab shows a warning for the unreadable key', 'status ' . $page['status']);
        D4::check($warning !== '' && str_contains(html_entity_decode(strip_tags($warning), ENT_QUOTES, 'UTF-8'), __('La chiave segreta reCAPTCHA salvata non è leggibile con la chiave di cifratura attuale: i moduli protetti rifiutano ogni invio. Inseriscila di nuovo.')), 'which tells to enter the key again', trim(strip_tags($warning)));
        D4::check(!str_contains($page['body'], 'ENC:v2:'), 'admin: still no ciphertext in the HTML');
        $as($staff, 'staff');
        $page = D4::get($db, '/admin/settings', ['tab' => 'contacts']);
        // Staff cannot change the key (the field is disabled for them): the
        // call to enter it again is for the administrator only.
        D4::check($page['status'] === 200 && !str_contains($page['body'], 'id="recaptcha-secret-unreadable"') && !str_contains($page['body'], 'ENC:v2:'), 'staff: no call to re-enter a key they cannot edit, nothing of the ciphertext', 'status ' . $page['status']);
    } else {
        D4::check(false, 'ContactController accepts an injected reCAPTCHA transport');
    }
} finally {
    $_SESSION = [];
    $like = $db->real_escape_string($prefix) . '%';
    try {
        $offerIds = array_map('intval', array_column($db->query("SELECT id FROM desiderata_offers WHERE title LIKE '{$like}'")->fetch_all(MYSQLI_ASSOC), 'id'));
        if ($offerIds !== []) {
            // related_id alone does not say which table it points at: only the
            // desiderata offer notifications ('general') of this run's offers.
            $db->query("DELETE FROM admin_notifications WHERE id > {$notificationMark} AND type = 'general' AND related_id IN (" . implode(',', $offerIds) . ')');
            $db->query('DELETE FROM desiderata_offers WHERE id IN (' . implode(',', $offerIds) . ')');
        }
    } catch (\Throwable $e) {
        fwrite(STDERR, 'cleanup (offers): ' . $e->getMessage() . PHP_EOL);
    }
    $db->query("DELETE n FROM admin_notifications n JOIN contact_messages m ON m.id = n.related_id AND n.type = 'new_message' WHERE m.cognome LIKE '{$like}'");
    $db->query("DELETE FROM contact_messages WHERE cognome LIKE '{$like}'");
    foreach ($bookIds as $id) {
        $db->query("DELETE FROM libri WHERE id = {$id}");
    }
    foreach ($userIds as $id) {
        $db->query("DELETE FROM utenti WHERE id = {$id}");
    }
    D4::restoreSetting($db, 'contacts', 'recaptcha_secret_key', $secretRow);
    D4::restoreSetting($db, 'contacts', 'recaptcha_site_key', $siteRow);
    foreach ($contactRows as $key => $row) {
        D4::restoreSetting($db, 'contacts', $key, $row);
    }
    $restored = true;
    $restoreEncryptionKey();
    D4::check(($rawSecret)() === ($secretRow[0] ?? null), 'the installation\'s own secret is back as it was found');
    $db->close();
}

D4::finish();
