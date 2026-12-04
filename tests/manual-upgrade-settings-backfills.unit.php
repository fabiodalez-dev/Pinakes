<?php
declare(strict_types=1);

/**
 * scripts/manual-upgrade.php must repair the same settings the admin updater
 * repairs after its migrations.
 *
 * Updater::runMigrations() (admin panel, Docker) encrypts the reCAPTCHA secret
 * an earlier release stored in clear text and aligns the SRU server's two
 * switches. The standalone upgrader, the path the updater itself suggests when
 * the files are not writable, ran only ContributorBackfill: after a CLI/manual
 * upgrade the secret stayed in clear text and the switches stayed apart.
 *
 * Runs the REAL post-migration step of manual-upgrade.php (the function is
 * loaded from the script's source, as tests/manual-upgrade-space.unit.php
 * does: the script itself is a web page with login and upload) against a
 * sandbox database seeded with the OLD state:
 *
 *   A. Clear-text reCAPTCHA secret -> ENC:v2:, decrypting to the same secret,
 *      with the key only in .env (the script never loads .env into the
 *      process environment).
 *   B. SRU switch stored under one key only -> both keys, same state.
 *   C. Every backfill the admin updater runs is run by the CLI too (same
 *      labels, same order): the two paths share one list.
 *   D. A second run changes nothing.
 *   E. PLUGIN_ENCRYPTION_KEY exported empty: the secret is encrypted with
 *      APP_KEY, as the application resolves it, never with the .env value.
 *
 * Needs MySQL (sandbox <DB_NAME>_mubf, dropped at the end).
 * Run: php tests/manual-upgrade-settings-backfills.unit.php
 */

require __DIR__ . '/helpers/flows-d4-harness.php';

use App\Support\HookManager;
use App\Support\PluginManager;
use App\Support\SettingsEncryption;
use App\Support\Updater;

// The post-migration step of the standalone upgrader, loaded from its source.
$source = (string) file_get_contents(D4::$root . '/scripts/manual-upgrade.php');
$start = strpos($source, '// POST-UPGRADE SETTINGS BACKFILLS');
$end = strpos($source, '// LOGIN THROTTLE STATE');
$cliStep = null;
if ($start !== false && $end !== false && $end > $start) {
    $fixture = tempnam(sys_get_temp_dir(), 'mu_backfills_');
    file_put_contents($fixture, "<?php\nnamespace ManualUpgradeFixture;\n" . substr($source, $start, $end - $start));
    require $fixture;
    @unlink($fixture);
    if (function_exists('ManualUpgradeFixture\\runSettingsBackfillsAfterUpgrade')) {
        $cliStep = 'ManualUpgradeFixture\\runSettingsBackfillsAfterUpgrade';
    }
}

foreach (D4::$env as $key => $value) {
    if (!array_key_exists($key, $_ENV)) {
        $_ENV[$key] = $value;
    }
}
$restoreEncryptionKey = D4::ensureEncryptionKey();

// Read before D4::db(): it exports the slot's own DB_NAME to the process.
$processDbName = (string) (getenv('DB_NAME') ?: '');
$slot = D4::db();
$slotName = (string) $slot->query('SELECT DATABASE()')->fetch_row()[0];
$sandboxName = $slotName . '_mubf';
// The sandbox is dropped and recreated: never one of the databases this
// checkout is configured with (the slot E2E_DB_NAME picks, the .env DB_NAME,
// a DB_NAME the process environment carries), checked before the first DROP.
$configuredNames = array_map('strtolower', array_filter([
    $slotName,
    (string) (getenv('E2E_DB_NAME') ?: ''),
    (string) (D4::$env['DB_NAME'] ?? ''),
    $processDbName,
], static fn (string $n): bool => $n !== ''));
if (preg_match('/^[A-Za-z0-9_]{1,64}$/', $sandboxName) !== 1 || in_array(strtolower($sandboxName), $configuredNames, true)) {
    fwrite(STDERR, "refusing sandbox database name '{$sandboxName}': it is a configured database\n");
    exit(1);
}
$secret = '6Lmanual-SECRET-' . bin2hex(random_bytes(6));
$sandbox = null;

try {
    $slot->query("DROP DATABASE IF EXISTS `{$sandboxName}`");
    $slot->query("CREATE DATABASE `{$sandboxName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $sandbox = D4::connect($sandboxName);
    $schema = (string) file_get_contents(D4::$root . '/installer/database/schema.sql');
    $sandbox->query('SET FOREIGN_KEY_CHECKS=0');
    foreach (['system_settings', 'plugins', 'plugin_settings', 'plugin_hooks', 'plugin_data', 'plugin_logs'] as $table) {
        if (preg_match('/CREATE TABLE `' . $table . '` \(.*?\n\) ENGINE=[^;]*;/s', $schema, $m) !== 1) {
            throw new RuntimeException("CREATE TABLE {$table} not found in schema.sql");
        }
        $sandbox->query($m[0]);
    }
    $sandbox->query('SET FOREIGN_KEY_CHECKS=1');

    // The OLD state: what a 0.9.6 installation holds.
    $stmt = $sandbox->prepare("INSERT INTO system_settings (category, setting_key, setting_value) VALUES ('contacts', 'recaptcha_secret_key', ?)");
    $stmt->bind_param('s', $secret);
    $stmt->execute();
    $stmt->close();
    $sandbox->query(
        "INSERT INTO plugins (name, display_name, description, version, author, is_active, path, main_file, installed_at)
         VALUES ('z39-server', 'Z39.50/SRU', 'test', '1.0.0', 'test', 1, 'z39-server', 'Z39ServerPlugin.php', NOW())"
    );
    $pluginId = (int) $sandbox->insert_id;
    $sandbox->query("INSERT INTO plugin_settings (plugin_id, setting_key, setting_value, autoload, created_at) VALUES ({$pluginId}, 'server_enabled', 'true', 1, NOW())");

    $raw = static fn (): ?string => ($r = $sandbox->query("SELECT setting_value FROM system_settings WHERE category = 'contacts' AND setting_key = 'recaptcha_secret_key'")->fetch_row()) === null ? null : (string) $r[0];
    $switches = static function () use ($sandbox, $pluginId): array {
        $all = (new PluginManager($sandbox, new HookManager($sandbox)))->getSettings($pluginId);
        return ['server_enabled' => $all['server_enabled'] ?? null, 'enable_server' => $all['enable_server'] ?? null];
    };

    D4::section('A. The manual upgrade encrypts a clear-text reCAPTCHA secret');
    D4::check($cliStep !== null, 'manual-upgrade.php has a post-migration settings step');
    // The standalone script reads .env into an array and never into the
    // process environment: the key reaches the step only through that array.
    $dotEnvKey = (string) ($_ENV['PLUGIN_ENCRYPTION_KEY'] ?? getenv('PLUGIN_ENCRYPTION_KEY') ?: ($_ENV['APP_KEY'] ?? getenv('APP_KEY')));
    $restoreProcessKeys = D4::withoutEncryptionKey();
    try {
        $log = $cliStep === null ? [] : $cliStep($sandbox, D4::$root, ['DB_NAME' => $sandboxName, 'PLUGIN_ENCRYPTION_KEY' => $dotEnvKey]);
    } finally {
        $restoreProcessKeys();
    }
    $stored = (string) $raw();
    D4::check(str_starts_with($stored, 'ENC:v2:') && !str_contains($stored, $secret), 'the secret is stored encrypted', substr($stored, 0, 14));
    D4::check(SettingsEncryption::decrypt($stored, 'contacts', 'recaptcha_secret_key') === $secret, 'and decrypts to the same secret');

    D4::section('B. The manual upgrade aligns the SRU server switches');
    D4::check($switches() === ['server_enabled' => 'true', 'enable_server' => '1'], 'both switches say "on"', (string) json_encode($switches()));

    D4::section('C. The CLI runs every backfill the admin updater runs');
    $adminLabels = array_keys(Updater::runSettingsBackfills($sandbox));
    $logged = [];
    foreach ($log as $line) {
        foreach ($adminLabels as $label) {
            if (str_contains((string) $line, $label)) {
                $logged[] = $label;
            }
        }
    }
    D4::check($adminLabels !== [] && $logged === $adminLabels, 'the manual upgrade log names each of them', (string) json_encode($log));
    D4::check(array_filter($log, static fn ($l): bool => str_starts_with((string) $l, '[OK]')) === $log && $log !== [], 'and each one is reported as completed');

    D4::section('D. A second run changes nothing');
    $snapshot = [$raw(), $switches(), $sandbox->query('SELECT setting_key, setting_value FROM plugin_settings ORDER BY setting_key')->fetch_all()];
    if ($cliStep !== null) {
        $cliStep($sandbox, D4::$root, ['PLUGIN_ENCRYPTION_KEY' => $dotEnvKey]);
    }
    D4::check([$raw(), $switches(), $sandbox->query('SELECT setting_key, setting_value FROM plugin_settings ORDER BY setting_key')->fetch_all()] === $snapshot, 'every row is byte for byte the same');

    D4::section('E. PLUGIN_ENCRYPTION_KEY exported EMPTY: the backfill uses the key the application uses');
    // The application's immutable Dotenv keeps a variable the environment
    // defines, even empty, and SettingsEncryption then falls back to APP_KEY.
    // The backfill must encrypt with that key, not with the .env one. Run in a
    // process of its own, started with the empty variable really exported.
    $stmt = $sandbox->prepare("UPDATE system_settings SET setting_value = ? WHERE category = 'contacts' AND setting_key = 'recaptcha_secret_key'");
    $stmt->bind_param('s', $secret);
    $stmt->execute();
    $stmt->close();
    $appKey = 'mubf-app-key-' . bin2hex(random_bytes(12));
    $fileKey = 'mubf-file-key-' . bin2hex(random_bytes(12));
    $child = tempnam(sys_get_temp_dir(), 'mu_backfills_child_');
    file_put_contents($child, '<?php
require ' . var_export(__DIR__ . '/helpers/flows-d4-harness.php', true) . ';
$source = (string) file_get_contents(D4::$root . "/scripts/manual-upgrade.php");
$start = strpos($source, "// POST-UPGRADE SETTINGS BACKFILLS");
$end = strpos($source, "// LOGIN THROTTLE STATE");
eval("namespace ManualUpgradeFixture;\n" . substr($source, $start, $end - $start));
$db = D4::connect($argv[1]);
foreach (ManualUpgradeFixture\runSettingsBackfillsAfterUpgrade($db, D4::$root, ["PLUGIN_ENCRYPTION_KEY" => $argv[2]]) as $line) {
    echo $line, "\n";
}
');
    $childEnv = array_filter(getenv(), static fn ($k): bool => !in_array($k, ['PLUGIN_ENCRYPTION_KEY', 'APP_KEY'], true), ARRAY_FILTER_USE_KEY);
    // Through env(1): proc_open() drops a variable whose value is empty.
    $proc = proc_open(
        ['/usr/bin/env', 'PLUGIN_ENCRYPTION_KEY=', 'APP_KEY=' . $appKey, PHP_BINARY, $child, $sandboxName, $fileKey],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        null,
        $childEnv
    );
    $childOut = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    $childExit = proc_close($proc);
    @unlink($child);
    D4::check($childExit === 0, 'the manual upgrade step ran', trim((string) $childOut));
    $stored = (string) $raw();
    $decryptWith = static function (string $value, string $rawKey): string|false {
        if (!str_starts_with($value, 'ENC:v2:')) {
            return false;
        }
        $bin = (string) base64_decode(substr($value, 7), true);
        return openssl_decrypt(substr($bin, 28), 'aes-256-gcm', hash('sha256', $rawKey, true), OPENSSL_RAW_DATA,
            substr($bin, 0, 12), substr($bin, 12, 16), "pinakes-settings-v2\0contacts\0recaptcha_secret_key");
    };
    D4::check($decryptWith($stored, $appKey) === $secret, 'the secret decrypts with APP_KEY, the key the application uses', substr($stored, 0, 14));
    D4::check($decryptWith($stored, $fileKey) === false, 'and not with the .env PLUGIN_ENCRYPTION_KEY the application never sees');
} finally {
    if ($sandbox !== null) {
        $sandbox->close();
    }
    $slot->query("DROP DATABASE IF EXISTS `{$sandboxName}`");
    $restoreEncryptionKey();
}

D4::finish();
