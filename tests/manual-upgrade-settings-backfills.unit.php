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

$slot = D4::db();
$slotName = (string) $slot->query('SELECT DATABASE()')->fetch_row()[0];
$sandboxName = $slotName . '_mubf';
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
} finally {
    if ($sandbox !== null) {
        $sandbox->close();
    }
    $slot->query("DROP DATABASE IF EXISTS `{$sandboxName}`");
    $restoreEncryptionKey();
}

D4::finish();
