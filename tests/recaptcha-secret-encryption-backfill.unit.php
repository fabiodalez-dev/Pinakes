<?php
declare(strict_types=1);

/**
 * RecaptchaSecretEncryptionBackfill — encrypt the reCAPTCHA secret an existing
 * installation already holds in clear text.
 *
 * New saves store the secret as ENC:v2: (see
 * tests/flows-d4-recaptcha-secret-encryption.unit.php) and every reader
 * decrypts transparently, so an installation that never opens Settings ›
 * Contacts again would keep its secret in clear text for ever. The backfill
 * closes that gap on upgrade. It needs the application's encryption key, which
 * SQL does not have: it is a PHP class, to be called from
 * Updater::runMigrations().
 *
 * Runs the REAL class against a sandbox database seeded with the OLD state:
 *
 *   A. Clear-text secret → ENC:v2:, decrypting to the same secret.
 *   B. Still verifiable: the contact form and the donation form's verifier
 *      hand the real secret to Google (injected transport).
 *   C. Idempotent: a second run changes nothing (the ciphertext is not
 *      re-encrypted) and still reports success.
 *   D. Every other setting is byte for byte what it was.
 *   E. An empty secret, and an installation with no row at all, are left alone.
 *   F. No encryption key: nothing is written, false is returned, and the clear
 *      text keeps verifying.
 *
 * Needs a user allowed to create the sandbox database (E2E_MIG_DB, default
 * the configured database name plus a suffix).
 * Run: php tests/recaptcha-secret-encryption-backfill.unit.php
 */

/** The class under test: one place to update if it is renamed or moved. */
const BACKFILL_CLASS = 'App\\Support\\RecaptchaSecretEncryptionBackfill';

require __DIR__ . '/helpers/flows-d4-harness.php';
require D4::$root . '/storage/plugins/desiderata/wrapper.php';

use App\Controllers\ContactController;
use App\Support\ConfigStore;
use App\Support\SettingsEncryption;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

final class BackfillRecaptchaProbe implements \ReCaptcha\RequestMethod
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

        return (string) json_encode(['success' => true, 'score' => 0.9, 'action' => $this->action, 'hostname' => 'localhost']);
    }
}

foreach (D4::$env as $key => $value) {
    if (!array_key_exists($key, $_ENV)) {
        $_ENV[$key] = $value;
    }
}
// An environment without any encryption key (CI) gets one for this run.
$restoreEncryptionKey = D4::ensureEncryptionKey();

// Read before D4::db(): it exports the slot's own DB_NAME to the process.
// getenv() returns false when unset; "0" is a valid name and must be kept.
$processDbName = getenv('DB_NAME');
$processDbName = $processDbName === false ? '' : (string) $processDbName;
$e2eDbName = getenv('E2E_DB_NAME');
$e2eDbName = $e2eDbName === false ? '' : (string) $e2eDbName;
$slot = D4::db();
$slotName = (string) $slot->query('SELECT DATABASE()')->fetch_row()[0];
// Named after the configured database, so it is created where this user may.
$migOverride = getenv('E2E_MIG_DB'); // "0" is a name like any other
$sandboxName = $migOverride !== false && $migOverride !== '' ? $migOverride : $slotName . '_d4rcbf';
// It is dropped and recreated: never the database the run points at, nor the
// one .env / E2E_DB_NAME configures (compared case-insensitively).
$realNames = array_map('strtolower', array_filter([$slotName, $e2eDbName, (string) (D4::$env['DB_NAME'] ?? ''), $processDbName], static fn (string $n): bool => $n !== ''));
if (preg_match('/^[A-Za-z0-9_]{1,64}$/', $sandboxName) !== 1 || in_array(strtolower($sandboxName), $realNames, true)) {
    fwrite(STDERR, "invalid sandbox name\n");
    exit(1);
}
$secret = '6Lbackfill-SECRET-' . bin2hex(random_bytes(6));
$sandbox = null;

try {
    $slot->query("DROP DATABASE IF EXISTS `{$sandboxName}`");
    $slot->query("CREATE DATABASE `{$sandboxName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    // The tables the two forms and the settings store touch, with this
    // release's own definitions.
    foreach (['system_settings', 'contact_messages', 'admin_notifications'] as $table) {
        $slot->query("CREATE TABLE `{$sandboxName}`.`{$table}` LIKE `{$slotName}`.`{$table}`");
    }
    $sandbox = D4::connect($sandboxName);

    // ── The OLD state: what a 0.9.6 installation holds ──────────────────────
    $seed = $sandbox->prepare('INSERT INTO system_settings (category, setting_key, setting_value) VALUES (?, ?, ?)');
    $smtpCipher = SettingsEncryption::encrypt('smtp-pass-' . bin2hex(random_bytes(4)), 'email', 'smtp_password');
    foreach ([
        ['contacts', 'recaptcha_secret_key', $secret],
        ['contacts', 'recaptcha_site_key', '6Lsite-key'],
        ['contacts', 'page_title', 'Contattaci'],
        ['contacts', 'notification_email', ''],
        ['email', 'smtp_password', $smtpCipher],
        ['app', 'name', 'Biblioteca di prova'],
    ] as [$category, $key, $value]) {
        $seed->bind_param('sss', $category, $key, $value);
        $seed->execute();
    }
    $seed->close();

    $raw = static function () use ($sandbox): ?string {
        $row = $sandbox->query("SELECT setting_value FROM system_settings WHERE category = 'contacts' AND setting_key = 'recaptcha_secret_key'")->fetch_row();
        return $row === null ? null : $row[0];
    };
    $others = static fn (): string => (string) json_encode($sandbox->query(
        "SELECT category, setting_key, setting_value FROM system_settings WHERE NOT (category = 'contacts' AND setting_key = 'recaptcha_secret_key') ORDER BY category, setting_key"
    )->fetch_all(MYSQLI_NUM));
    $run = static function () use ($sandbox): mixed {
        if (!class_exists(BACKFILL_CLASS)) {
            return 'missing class';
        }
        $result = (BACKFILL_CLASS)::run($sandbox);
        ConfigStore::clearCache();
        return $result;
    };
    /** What each reader hands to Google, reading its settings from the sandbox. */
    $secretSeenBy = static function () use ($sandbox): array {
        return ConfigStore::usingConnection($sandbox, static function () use ($sandbox): array {
            ConfigStore::clearCache();
            $seen = [];
            $probe = new BackfillRecaptchaProbe('contact_form');
            $controller = new ContactController();
            $controller->setRecaptchaTransport($probe);
            $request = (new ServerRequestFactory())->createServerRequest('POST', '/contatti/invia', ['REMOTE_ADDR' => '198.51.100.9'])->withParsedBody([
                'nome' => 'Mario', 'cognome' => 'Backfill', 'email' => 'backfill@example.invalid',
                'messaggio' => 'Prova', 'privacy' => '1', 'recaptcha_token' => 'token',
            ]);
            $response = $controller->submitForm($request, new Response(), $sandbox);
            $seen['contact'] = $probe->last['secret'] ?? null;
            $seen['contact_location'] = $response->getHeaderLine('Location');

            $probe = new BackfillRecaptchaProbe('desiderata_offer');
            $plugin = new DesiderataPlugin($sandbox, new App\Support\HookManager($sandbox));
            $plugin->setRecaptchaTransport($probe);
            $verify = new ReflectionMethod($plugin, 'verifyRecaptcha');
            try {
                $verify->invoke($plugin, ['recaptcha_token' => 'token']);
                $seen['donation_refused'] = false;
            } catch (\Throwable $e) {
                $seen['donation_refused'] = $e->getMessage();
            }
            $seen['donation'] = $probe->last['secret'] ?? null;
            ConfigStore::clearCache();
            return $seen;
        });
    };

    $othersBefore = $others();

    D4::section('A. A clear-text secret is encrypted');
    $result = $run();
    D4::check($result === true, 'run() reports success', var_export($result, true));
    $stored = (string) $raw();
    D4::check(str_starts_with($stored, 'ENC:v2:') && !str_contains($stored, $secret), 'the row now holds ENC:v2:…, without the secret', substr($stored, 0, 14));
    D4::check(SettingsEncryption::decrypt($stored, 'contacts', 'recaptcha_secret_key') === $secret, 'which decrypts to the same secret under contacts/recaptcha_secret_key');

    D4::section('B. Both forms still verify with it');
    $seen = $secretSeenBy();
    D4::check($seen['contact'] === $secret && str_contains($seen['contact_location'], 'success=1'), 'contact form: the verifier receives the real secret and the message is accepted', json_encode($seen));
    D4::check($seen['donation'] === $secret && $seen['donation_refused'] === false, 'donation form: the verifier receives the real secret and does not refuse', json_encode($seen));

    D4::section('C. A second run changes nothing');
    $result = $run();
    D4::check($result === true, 'run() reports success again', var_export($result, true));
    D4::check($raw() === $stored, 'the ciphertext is byte for byte the one of the first run');

    D4::section('D. Nothing else was touched');
    D4::check($others() === $othersBefore, 'every other setting (the SMTP ciphertext included) is unchanged');

    D4::section('E. Nothing to encrypt');
    $sandbox->query("UPDATE system_settings SET setting_value = '' WHERE category = 'contacts' AND setting_key = 'recaptcha_secret_key'");
    D4::check($run() === true && $raw() === '', 'an empty secret stays empty');
    $sandbox->query("DELETE FROM system_settings WHERE category = 'contacts' AND setting_key = 'recaptcha_secret_key'");
    D4::check($run() === true && $raw() === null, 'a missing row is not created');
    $legacyCipher = 'ENC:' . base64_encode(random_bytes(40));
    $stmt = $sandbox->prepare("INSERT INTO system_settings (category, setting_key, setting_value) VALUES ('contacts', 'recaptcha_secret_key', ?)");
    $stmt->bind_param('s', $legacyCipher);
    $stmt->execute();
    $stmt->close();
    D4::check($run() === true && $raw() === $legacyCipher, 'a value that is already ciphertext is never wrapped a second time');

    D4::section('F. Without an encryption key nothing is written');
    $stmt = $sandbox->prepare("UPDATE system_settings SET setting_value = ? WHERE category = 'contacts' AND setting_key = 'recaptcha_secret_key'");
    $stmt->bind_param('s', $secret);
    $stmt->execute();
    $stmt->close();
    $restoreKeyForSection = D4::withoutEncryptionKey();
    try {
        $result = $run();
        D4::check($result === false, 'run() returns false', var_export($result, true));
        D4::check($raw() === $secret, 'the clear text is left exactly as it was');
        $seen = $secretSeenBy();
        D4::check($seen['contact'] === $secret && $seen['donation'] === $secret && $seen['donation_refused'] === false, 'and both forms keep verifying with it', json_encode($seen));
    } finally {
        $restoreKeyForSection();
    }
    D4::check($run() === true && str_starts_with((string) $raw(), 'ENC:v2:'), 'once the key is back, the next run encrypts it');
} finally {
    // Close before dropping: an open connection keeps a metadata lock.
    if ($sandbox instanceof mysqli) {
        $sandbox->close();
    }
    ConfigStore::clearCache();
    $slot->query("DROP DATABASE IF EXISTS `{$sandboxName}`");
    $slot->close();
    $restoreEncryptionKey();
}

D4::finish();
