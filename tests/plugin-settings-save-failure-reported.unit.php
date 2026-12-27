<?php
declare(strict_types=1);

/**
 * Plugin settings: a save that did not happen must not be reported as saved.
 *
 * Bug: PluginController::updateSettings() wrote the four Z39.50/SRU settings
 * with PluginManager::setSetting() and ignored the return value. Every plugin
 * setting is stored encrypted, and setSetting() refuses to write a non-empty
 * value in clear when neither PLUGIN_ENCRYPTION_KEY nor APP_KEY is configured
 * (it returns false). The admin got "Impostazioni Z39.50 salvate
 * correttamente." and nothing had changed — the SRU server they had just
 * switched off kept answering. The GoodLib branch did check the results but
 * wrote its seven values one by one, so a failure in the middle left the
 * plugin half-saved.
 *
 * Runs the REAL PluginController::updateSettings() and PluginManager against
 * a sandbox database holding only the plugin tables from schema.sql:
 *
 *   A. No encryption key: saving the settings of every branch that writes
 *      encrypted values (z39-server, goodlib, open-library, discogs) answers
 *      success=false with an error status and a message, and the stored
 *      settings are exactly what they were before.
 *   B. With a key: the same saves answer success=true and the values are
 *      really stored (read back through PluginManager::getSetting()).
 *   C. A database failure on a later key of the same request (a trigger
 *      rejects one key) rolls back the keys already written: z39-server and
 *      goodlib never stay half-saved, and the answer is an error.
 *
 * The key is removed from the environment for section A and restored at the
 * end; where the environment has none (CI) section B brings its own.
 *
 * Needs MySQL (sandbox database <DB_NAME>_hbpsfail, dropped at the end).
 * Run: php tests/plugin-settings-save-failure-reported.unit.php
 */

use App\Controllers\PluginController;
use App\Support\HookManager;
use App\Support\PluginManager;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

$ROOT = dirname(__DIR__);
require $ROOT . '/vendor/autoload.php';
require_once __DIR__ . '/helpers/hardening-sandbox-db.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
Dotenv\Dotenv::createImmutable($ROOT)->safeLoad();

$failed = 0;
$passed = 0;
$check = static function (bool $cond, string $label) use (&$failed, &$passed): void {
    if ($cond) { $passed++; echo "  OK   $label\n"; }
    else       { $failed++; echo "  FAIL $label\n"; }
};

// Snapshot of every place PluginManager::getEncryptionKey() looks, restored in finally.
$keyNames = ['PLUGIN_ENCRYPTION_KEY', 'APP_KEY'];
$savedKeys = [];
foreach ($keyNames as $name) {
    $savedKeys[$name] = [
        'env' => array_key_exists($name, $_ENV) ? $_ENV[$name] : null,
        'server' => array_key_exists($name, $_SERVER) ? $_SERVER[$name] : null,
        'getenv' => getenv($name),
    ];
}
$clearKeys = static function () use ($keyNames): void {
    foreach ($keyNames as $name) {
        unset($_ENV[$name], $_SERVER[$name]);
        putenv($name);
    }
};
$setTestKey = static function () use ($clearKeys): void {
    $clearKeys();
    $_ENV['PLUGIN_ENCRYPTION_KEY'] = bin2hex(random_bytes(32));
    putenv('PLUGIN_ENCRYPTION_KEY=' . $_ENV['PLUGIN_ENCRYPTION_KEY']);
};

$s = hardeningDbSettings();
if ($s['user'] === '' || $s['base'] === '') {
    echo "  SKIP no database configured\n";
    exit(0);
}
// The suffix keeps its room: the base is cut, never the suffix, so the name
// cannot collapse onto a 64-character configured name. And it is refused
// outright if it equals the configured database (E2E_DB_NAME or .env DB_NAME),
// since it is dropped and recreated below.
$suffix = '_hbpsfail';
$sandbox = substr((string) preg_replace('/[^A-Za-z0-9_]/', '', $s['base']), 0, 64 - strlen($suffix)) . $suffix;
$realNames = array_map('strtolower', array_filter([$s['base'], $s['envName'], $s['processName']], static fn (string $n): bool => $n !== ''));
if (in_array(strtolower($sandbox), $realNames, true)) {
    fwrite(STDERR, "refusing sandbox database name '{$sandbox}': it is the configured database\n");
    exit(1);
}
$admin = hardeningSandboxConnect('');
$admin->query("DROP DATABASE IF EXISTS `{$sandbox}`");
$admin->query("CREATE DATABASE `{$sandbox}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$db = hardeningSandboxConnect($sandbox);

try {
    // The plugin tables exactly as schema.sql declares them.
    $schema = (string) file_get_contents($ROOT . '/installer/database/schema.sql');
    $db->query('SET FOREIGN_KEY_CHECKS=0');
    foreach (['plugins', 'plugin_settings', 'plugin_hooks', 'plugin_data', 'plugin_logs'] as $table) {
        if (preg_match('/CREATE TABLE `' . $table . '` \(.*?\n\) ENGINE=[^;]*;/s', $schema, $m) !== 1) {
            throw new RuntimeException("CREATE TABLE {$table} not found in schema.sql");
        }
        $db->query($m[0]);
    }
    $db->query('SET FOREIGN_KEY_CHECKS=1');

    $ids = [];
    foreach (['z39-server', 'goodlib', 'open-library', 'discogs'] as $name) {
        $stmt = $db->prepare(
            "INSERT INTO plugins (name, display_name, description, version, author, is_active, path, main_file, installed_at)
             VALUES (?, ?, 'test', '1.0.0', 'test', 1, ?, 'Plugin.php', NOW())"
        );
        $stmt->bind_param('sss', $name, $name, $name);
        $stmt->execute();
        $ids[$name] = (int) $db->insert_id;
        $stmt->close();
    }

    // Starting state: the plaintext rows the installer writes for Z39 and GoodLib.
    $seed = static function () use ($db, $ids): void {
        $db->query('DELETE FROM plugin_settings');
        $rows = [
            [$ids['z39-server'], 'server_enabled', '1'],
            [$ids['z39-server'], 'enable_server', '1'],
            [$ids['z39-server'], 'enable_client', '0'],
            [$ids['z39-server'], 'servers', '[]'],
            [$ids['goodlib'], 'archive_enabled', '1'],
            [$ids['goodlib'], 'zlib_enabled', '1'],
            [$ids['goodlib'], 'gutenberg_enabled', '1'],
            [$ids['goodlib'], 'show_frontend', '1'],
            [$ids['goodlib'], 'show_admin', '1'],
            [$ids['goodlib'], 'zlib_domain', 'z-lib.fm'],
        ];
        $stmt = $db->prepare('INSERT INTO plugin_settings (plugin_id, setting_key, setting_value, autoload, created_at) VALUES (?, ?, ?, 1, NOW())');
        foreach ($rows as [$pid, $key, $value]) {
            $stmt->bind_param('iss', $pid, $key, $value);
            $stmt->execute();
        }
        $stmt->close();
    };
    $rawRows = static function () use ($db): array {
        $rows = [];
        foreach ($db->query('SELECT plugin_id, setting_key, setting_value FROM plugin_settings ORDER BY plugin_id, setting_key')->fetch_all(MYSQLI_NUM) as $r) {
            $rows[$r[0] . ':' . $r[1]] = $r[2];
        }
        return $rows;
    };

    // A fresh PluginManager per scenario: it caches the encryption key it found.
    $save = static function (string $plugin, array $settings) use ($db, $ids): array {
        $pluginManager = new PluginManager($db, new HookManager($db));
        $controller = new PluginController($pluginManager);
        $_SESSION = ['user' => ['id' => 1, 'tipo_utente' => 'admin']];
        $request = (new ServerRequestFactory())->createServerRequest('POST', "http://localhost/admin/plugins/{$ids[$plugin]}/settings")
            ->withParsedBody(['settings' => $settings]);
        $response = $controller->updateSettings($request, new Response(), ['id' => (string) $ids[$plugin]]);
        $json = json_decode((string) $response->getBody(), true);
        return ['status' => $response->getStatusCode(), 'json' => is_array($json) ? $json : []];
    };
    $stored = static function (string $plugin, string $key) use ($db, $ids): mixed {
        return (new PluginManager($db, new HookManager($db)))->getSetting($ids[$plugin], $key);
    };
    $isError = static function (array $r): bool {
        return ($r['json']['success'] ?? null) === false
            && $r['status'] >= 400
            && is_string($r['json']['message'] ?? null) && $r['json']['message'] !== '';
    };

    // Exactly what admin/plugins.php posts for each modal.
    $z39Off = ['enable_server' => '0', 'enable_client' => '1', 'servers' => '[{"name":"SBN","url":"https://opac.sbn.it/sru"}]'];
    $goodlibForm = [
        'archive_enabled' => '0', 'zlib_enabled' => '1', 'gutenberg_enabled' => '0', 'show_frontend' => '1', 'show_admin' => '0',
        'zlib_domain' => 'z-library.sk',
    ];

    // -----------------------------------------------------------------------
    echo "A. No encryption key: every encrypted save answers an error and changes nothing\n";
    // -----------------------------------------------------------------------
    $clearKeys();
    $seed();
    $before = $rawRows();

    $r = $save('z39-server', $z39Off);
    $check($isError($r), 'z39-server: switching the SRU server off answers an error, not "salvate correttamente" (status ' . $r['status'] . ', success=' . var_export($r['json']['success'] ?? null, true) . ')');
    $check($rawRows() === $before, 'z39-server: the stored settings are unchanged');
    $check(str_contains((string) ($r['json']['message'] ?? ''), 'PLUGIN_ENCRYPTION_KEY'), 'z39-server: the message points at the missing encryption key');

    $r = $save('goodlib', $goodlibForm);
    $check($isError($r), 'goodlib: the save answers an error (status ' . $r['status'] . ')');
    $check(str_contains((string) ($r['json']['message'] ?? ''), 'PLUGIN_ENCRYPTION_KEY'), 'goodlib: the message points at the missing encryption key');
    $check($rawRows() === $before, 'goodlib: the stored settings are unchanged');

    $r = $save('open-library', ['google_books_api_key' => 'AIzaTestKey123']);
    $check($isError($r), 'open-library: saving a Google Books key answers an error (status ' . $r['status'] . ')');
    $r = $save('discogs', ['api_token' => 'discogs-test-token']);
    $check($isError($r), 'discogs: saving a token answers an error (status ' . $r['status'] . ')');
    $check($rawRows() === $before, 'open-library / discogs: nothing was written');

    // -----------------------------------------------------------------------
    echo "B. With a key: the saves succeed and the values are stored\n";
    // -----------------------------------------------------------------------
    $setTestKey();
    $seed();

    $r = $save('z39-server', $z39Off);
    $check(($r['json']['success'] ?? null) === true && $r['status'] === 200, 'z39-server: success');
    $check($stored('z39-server', 'server_enabled') === 'false' && $stored('z39-server', 'enable_server') === '0'
        && $stored('z39-server', 'enable_client') === '1'
        && $stored('z39-server', 'servers') === '[{"name":"SBN","url":"https://opac.sbn.it/sru"}]', 'z39-server: all four values are stored');

    $r = $save('goodlib', $goodlibForm);
    $check(($r['json']['success'] ?? null) === true && $r['status'] === 200, 'goodlib: success');
    $allStored = true;
    foreach ($goodlibForm as $key => $value) {
        $allStored = $allStored && $stored('goodlib', $key) === $value;
    }
    $check($allStored, 'goodlib: all six values are stored');

    // A page opened before an update does not know the source added since: what
    // it does not send is left alone, not switched off.
    $save('goodlib', ['archive_enabled' => '1'] + $goodlibForm);
    $olderForm = $goodlibForm;
    unset($olderForm['archive_enabled']);
    $r = $save('goodlib', ['anna_enabled' => '1', 'zlib_enabled' => '0'] + $olderForm);
    $check(($r['json']['success'] ?? null) === true && $stored('goodlib', 'zlib_enabled') === '0', 'goodlib: a form without the new source is saved');
    $check($stored('goodlib', 'archive_enabled') === '1', 'goodlib: and the source it does not show keeps its value');
    $check($stored('goodlib', 'anna_enabled') === null, 'goodlib: a source that is gone is not stored');
    $save('goodlib', $goodlibForm);

    $r = $save('open-library', ['google_books_api_key' => 'AIzaTestKey123']);
    $check(($r['json']['success'] ?? null) === true && $stored('open-library', 'google_books_api_key') === 'AIzaTestKey123', 'open-library: success and the key is stored');
    $r = $save('discogs', ['api_token' => 'discogs-test-token']);
    $check(($r['json']['success'] ?? null) === true && $stored('discogs', 'api_token') === 'discogs-test-token', 'discogs: success and the token is stored');

    // -----------------------------------------------------------------------
    echo "C. A failure on a later key rolls back the keys already written\n";
    // -----------------------------------------------------------------------
    $seed();
    $before = $rawRows();
    $triggerOk = true;
    try {
        foreach (['INSERT', 'UPDATE'] as $event) {
            $db->query(
                "CREATE TRIGGER psfail_" . strtolower($event) . " BEFORE {$event} ON plugin_settings FOR EACH ROW
                 BEGIN
                   IF NEW.setting_key IN ('enable_client', 'show_admin') THEN
                     SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'psfail: simulated write failure';
                   END IF;
                 END"
            );
        }
    } catch (\Throwable $e) {
        $triggerOk = false;
        echo "  SKIP C — cannot create a trigger in the sandbox: " . $e->getMessage() . "\n";
    }
    if ($triggerOk) {
        $r = $save('z39-server', $z39Off);
        $check($isError($r), 'z39-server: a failure on enable_client answers an error (status ' . $r['status'] . ')');
        $check($rawRows() === $before, 'z39-server: server_enabled / enable_server written before it are rolled back');
        // The key is configured here: pointing the administrator at it would
        // send them to check the wrong thing (the cause is the failed write).
        $check(!str_contains((string) ($r['json']['message'] ?? ''), 'PLUGIN_ENCRYPTION_KEY'), 'z39-server: with a key configured the message does not blame the key');

        $r = $save('goodlib', $goodlibForm);
        $check($isError($r), 'goodlib: a failure on show_admin answers an error (status ' . $r['status'] . ')');
        $check($rawRows() === $before, 'goodlib: the flags written before it are rolled back');
        $check(!str_contains((string) ($r['json']['message'] ?? ''), 'PLUGIN_ENCRYPTION_KEY'), 'goodlib: with a key configured the message does not blame the key');
        $db->query('DROP TRIGGER IF EXISTS psfail_insert');
        $db->query('DROP TRIGGER IF EXISTS psfail_update');
    }
} finally {
    try {
        $db->query("DROP DATABASE IF EXISTS `{$sandbox}`");
        $db->close();
    } catch (\Throwable) {
        // best effort: the next run drops it before rebuilding
    }
    $admin->close();
    $clearKeys();
    foreach ($savedKeys as $name => $was) {
        if ($was['env'] !== null) {
            $_ENV[$name] = $was['env'];
        }
        if ($was['server'] !== null) {
            $_SERVER[$name] = $was['server'];
        }
        if ($was['getenv'] !== false) {
            putenv($name . '=' . $was['getenv']);
        }
    }
}

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
