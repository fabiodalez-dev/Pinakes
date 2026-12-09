<?php
declare(strict_types=1);

/**
 * Flows review D5-A6 — the SRU server switch in the admin must really switch
 * the public /api/sru endpoint, and show its real state.
 *
 * The installer stored the switch twice (server_enabled='1' and
 * enable_server='1'). The admin form updated only server_enabled, while the
 * endpoint stays up as long as EITHER key is truthy: on a fresh install the
 * server could not be turned off from the UI. The admin page also read only
 * server_enabled === 'true', so right after an install it showed the server as
 * off while it was answering.
 *
 * Runs the REAL pieces against a sandbox database: Installer's Z39 defaults,
 * PluginController::updateSettings(), the plugin's endpoint.php and the
 * admin/plugins view.
 *
 *   A. Fresh install defaults: the endpoint is up and the admin page says so.
 *   B. Switching it off from the admin takes the endpoint down (503), and on
 *      again brings it back.
 *   C. An existing install left with the stale pair (server_enabled=false,
 *      enable_server=1): the page shows the real state (on), and one save
 *      with the box unchecked turns it off.
 *   D. App\Support\Z39ServerSwitchBackfill (the upgrade step for existing
 *      installs): aligns the two keys to the state the endpoint applies
 *      today, never changes that state, leaves other settings alone, does
 *      nothing on an install that never configured the plugin, and a second
 *      run changes nothing.
 *
 * Needs MySQL (sandbox database <DB_NAME>_d5z39, dropped at the end).
 * Run: php tests/flows-d5-z39-server-toggle.unit.php
 */

use App\Controllers\PluginController;
use App\Support\HookManager;
use App\Support\PluginManager;
use App\Support\Z39ServerSwitchBackfill;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

$ROOT = dirname(__DIR__);
require $ROOT . '/vendor/autoload.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
Dotenv\Dotenv::createImmutable($ROOT)->safeLoad();

// Plugin settings are stored encrypted (server_enabled included, once saved
// from the admin): PluginManager refuses to write them without a key. Where
// the environment has none (CI), the test brings its own for its duration.
$ownKey = ($_ENV['PLUGIN_ENCRYPTION_KEY'] ?? '') === '' && (string) getenv('PLUGIN_ENCRYPTION_KEY') === ''
    && ($_ENV['APP_KEY'] ?? '') === '' && (string) getenv('APP_KEY') === '';
if ($ownKey) {
    $_ENV['PLUGIN_ENCRYPTION_KEY'] = bin2hex(random_bytes(32));
    putenv('PLUGIN_ENCRYPTION_KEY=' . $_ENV['PLUGIN_ENCRYPTION_KEY']);
}
require_once $ROOT . '/installer/classes/Installer.php';
require_once $ROOT . '/storage/plugins/z39-server/endpoint.php';

$failed = 0;
$passed = 0;
$check = static function (bool $cond, string $label) use (&$failed, &$passed): void {
    if ($cond) { $passed++; echo "  OK   $label\n"; }
    else       { $failed++; echo "  FAIL $label\n"; }
};

// .env decoded by the application's own parser (quotes, escapes), then the
// E2E_DB_* overrides first, as the other suites resolve them.
$dotenv = is_file($ROOT . '/.env') ? Dotenv\Dotenv::parse((string) file_get_contents($ROOT . '/.env')) : [];
$env = [];
foreach (['HOST', 'USER', 'PASS', 'NAME', 'PORT', 'SOCKET'] as $part) {
    $override = getenv('E2E_DB_' . $part);
    $env['DB_' . $part] = $override !== false && $override !== '' ? $override : (string) ($dotenv['DB_' . $part] ?? '');
}
$socket = $env['DB_SOCKET'];
$dbHost = $env['DB_HOST'] !== '' ? $env['DB_HOST'] : 'localhost';
$dbPort = (int) ($env['DB_PORT'] !== '' ? $env['DB_PORT'] : 3306);
// One transport for mysqli AND PDO. mysqli uses the socket only when the host
// is "localhost" (with E2E_DB_HOST=127.0.0.1 it goes over TCP and ignores
// DB_SOCKET); the PDO DSN below makes the same choice, so both reach the
// same server.
$useSocket = $socket !== '' && strtolower($dbHost) === 'localhost';
$connect = static function (?string $database) use ($env, $socket, $dbHost, $dbPort, $useSocket): mysqli {
    $db = $useSocket
        ? new mysqli('localhost', $env['DB_USER'], $env['DB_PASS'], $database, $dbPort, $socket)
        : new mysqli($dbHost, $env['DB_USER'], $env['DB_PASS'], $database, $dbPort);
    $db->set_charset('utf8mb4');
    return $db;
};

$sandbox = ($env['DB_NAME'] !== '' ? $env['DB_NAME'] : 'pinakes_test') . '_d5z39';
// Never a configured database (E2E_DB_NAME, the .env DB_NAME, a DB_NAME the
// process environment carries): the sandbox is dropped and recreated.
$realNames = array_map('strtolower', array_filter([$env['DB_NAME'], (string) ($dotenv['DB_NAME'] ?? ''), (string) (getenv('DB_NAME') ?: '')], static fn (string $n): bool => $n !== ''));
if (preg_match('/^[A-Za-z0-9_]{1,64}$/', $sandbox) !== 1 || in_array(strtolower($sandbox), $realNames, true)) {
    fwrite(STDERR, "refusing sandbox database name '{$sandbox}'\n");
    exit(1);
}
$admin = $connect(null);
$admin->query("DROP DATABASE IF EXISTS `{$sandbox}`");
$admin->query("CREATE DATABASE `{$sandbox}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$db = $connect($sandbox);
$pdo = null;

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
    $db->query(
        "INSERT INTO plugins (name, display_name, description, version, author, is_active, path, main_file, installed_at)
         VALUES ('z39-server', 'Z39.50/SRU', 'test', '1.0.0', 'test', 1, 'z39-server', 'Z39ServerPlugin.php', NOW())"
    );
    $pluginId = (int) $db->insert_id;

    // Same server as $connect(): the same transport choice ($useSocket).
    $dsn = ($useSocket ? "mysql:unix_socket={$socket};" : "mysql:host={$dbHost};port={$dbPort};")
        . "dbname={$sandbox};charset=utf8mb4";
    $pdo = new PDO($dsn, $env['DB_USER'], $env['DB_PASS'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

    $pluginManager = new PluginManager($db, new HookManager($db));
    $controller = new PluginController($pluginManager);
    $_SESSION = ['user' => ['id' => 1, 'tipo_utente' => 'admin']];

    $sruStatus = static function () use ($db, $pluginId): int {
        $request = (new ServerRequestFactory())->createServerRequest('GET', 'http://localhost/api/sru')
            ->withQueryParams(['operation' => 'explain', 'version' => '1.2']);
        try {
            return handleSRURequest($request, new Response(), $db, $pluginId)->getStatusCode();
        } catch (\Throwable $e) {
            // Past the "enabled" gate the sandbox lacks the catalogue tables:
            // that still proves the gate let the request through.
            return 200;
        }
    };
    $save = static function (bool $serverOn) use ($controller, $pluginId): array {
        // Exactly what admin/plugins.php posts (settings[enable_server]).
        $request = (new ServerRequestFactory())->createServerRequest('POST', "http://localhost/admin/plugins/{$pluginId}/settings")
            ->withParsedBody(['settings' => ['enable_server' => $serverOn ? '1' : '0', 'enable_client' => '1', 'servers' => '[]']]);
        $response = $controller->updateSettings($request, new Response(), ['id' => (string) $pluginId]);
        $json = json_decode((string) $response->getBody(), true);
        return is_array($json) ? $json : [];
    };
    /** The state the admin page puts on the "Configura Z39.50" button. */
    $shownAsEnabled = static function () use ($pluginManager, $pluginId, $ROOT): ?bool {
        // Not getAllPlugins(): it would auto-register (and create the tables
        // of) every bundled plugin in the sandbox.
        $plugins = [$pluginManager->getPlugin($pluginId)];
        $pluginSettings = [];
        foreach ($plugins as $plugin) {
            $pluginSettings[$plugin['id']] = $pluginManager->getSettings((int) $plugin['id']);
        }
        $pluginHasSettings = [];
        ob_start();
        try {
            (static function () use ($plugins, $pluginSettings, $pluginHasSettings, $ROOT): void {
                require $ROOT . '/app/Views/admin/plugins.php';
            })();
        } finally {
            $html = (string) ob_get_clean();
        }
        return preg_match('/data-enable-server="([01])"/', $html, $m) === 1 ? $m[1] === '1' : null;
    };
    $setRaw = static function (string $key, string $value) use ($db, $pluginId): void {
        $stmt = $db->prepare(
            'INSERT INTO plugin_settings (plugin_id, setting_key, setting_value, autoload, created_at) VALUES (?, ?, ?, 1, NOW())
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'
        );
        $stmt->bind_param('iss', $pluginId, $key, $value);
        $stmt->execute();
        $stmt->close();
    };

    // -----------------------------------------------------------------------
    echo "A. Fresh install defaults\n";
    // -----------------------------------------------------------------------
    $method = new ReflectionMethod(Installer::class, 'configureZ39DefaultSettings');
    $method->setAccessible(true);
    $method->invoke(new Installer(sys_get_temp_dir()), $pdo);
    $check((int) $db->query("SELECT COUNT(*) FROM plugin_settings WHERE plugin_id = {$pluginId}")->fetch_row()[0] > 5, 'the installer wrote the Z39 defaults');
    $check($sruStatus() !== 503, 'the SRU endpoint is up after an install');
    $check($shownAsEnabled() === true, 'the admin page shows the server as enabled');

    // -----------------------------------------------------------------------
    echo "B. The admin switch drives the endpoint\n";
    // -----------------------------------------------------------------------
    $result = $save(false);
    $check(($result['success'] ?? null) === true, 'saving with the server box unchecked succeeds');
    $check($sruStatus() === 503, 'the SRU endpoint answers 503 once switched off');
    $check($shownAsEnabled() === false, 'the admin page shows it as disabled');

    $result = $save(true);
    $check(($result['success'] ?? null) === true && $sruStatus() !== 503, 'switching it on again brings the endpoint back');
    $check($shownAsEnabled() === true, 'and the admin page shows it as enabled');

    // -----------------------------------------------------------------------
    echo "C. Existing install with the stale pair\n";
    // -----------------------------------------------------------------------
    // What an install made before this fix holds after "disabling" in the UI.
    $pluginManager->setSetting($pluginId, 'server_enabled', 'false', true);
    $setRaw('enable_server', '1');
    $check($sruStatus() !== 503, 'setup: the endpoint is still answering');
    $check($shownAsEnabled() === true, 'the admin page shows the real state: enabled');
    $save(false);
    $check($sruStatus() === 503, 'one save with the box unchecked switches it off');

    // -----------------------------------------------------------------------
    echo "D. Upgrade backfill for existing installs\n";
    // -----------------------------------------------------------------------
    $values = static function () use ($pluginManager, $pluginId): array {
        $all = $pluginManager->getSettings($pluginId);
        return ['server_enabled' => $all['server_enabled'] ?? null, 'enable_server' => $all['enable_server'] ?? null];
    };
    $rawRows = static function () use ($db, $pluginId): array {
        $rows = [];
        foreach ($db->query("SELECT setting_key, setting_value FROM plugin_settings WHERE plugin_id = {$pluginId} ORDER BY setting_key")->fetch_all(MYSQLI_NUM) as $r) {
            $rows[$r[0]] = $r[1];
        }
        return $rows;
    };
    $clearSwitch = static function () use ($db, $pluginId): void {
        $db->query("DELETE FROM plugin_settings WHERE plugin_id = {$pluginId} AND setting_key IN ('server_enabled', 'enable_server')");
    };
    $otherBefore = array_diff_key($rawRows(), ['server_enabled' => 1, 'enable_server' => 1]);

    // (1) A pre-fix install, never touched from the admin: '1' / '1'.
    $clearSwitch();
    $setRaw('server_enabled', '1');
    $setRaw('enable_server', '1');
    $check(Z39ServerSwitchBackfill::run($db) === true && $sruStatus() !== 503, 'installer defaults: the endpoint stays up');
    $check($values() === ['server_enabled' => 'true', 'enable_server' => '1'], 'and both keys now say "on" in the admin form\'s format');

    // (2) The ambiguous one: unchecked in the admin, kept up by the stale key.
    $clearSwitch();
    $pluginManager->setSetting($pluginId, 'server_enabled', 'false', true);
    $setRaw('enable_server', '1');
    $before = $sruStatus();
    $check(Z39ServerSwitchBackfill::run($db) === true && $sruStatus() === $before && $before !== 503, 'stale pair: the endpoint that was answering still answers');
    $check($values() === ['server_enabled' => 'true', 'enable_server' => '1'] && $shownAsEnabled() === true, 'and the admin page now shows it as on');

    // (3) Saved from the admin as on (encrypted), second key never written.
    $clearSwitch();
    $pluginManager->setSetting($pluginId, 'server_enabled', 'true', true);
    $check(Z39ServerSwitchBackfill::run($db) === true && $sruStatus() !== 503 && $values() === ['server_enabled' => 'true', 'enable_server' => '1'], 'on with one key only: stays on, second key created');

    // (4) Really off.
    $clearSwitch();
    $pluginManager->setSetting($pluginId, 'server_enabled', 'false', true);
    $check($sruStatus() === 503, 'setup: the endpoint is off');
    $check(Z39ServerSwitchBackfill::run($db) === true && $sruStatus() === 503 && $values() === ['server_enabled' => 'false', 'enable_server' => '0'], 'off stays off, second key created as off');

    // Idempotent: a second run rewrites nothing (the stored ciphertext is the same).
    $snapshot = $rawRows();
    $check(Z39ServerSwitchBackfill::run($db) === true && $rawRows() === $snapshot, 'a second run changes no row');
    $check(array_diff_key($rawRows(), ['server_enabled' => 1, 'enable_server' => 1]) === $otherBefore, 'every other Z39 setting is untouched');

    // (5) Never configured: no row is invented.
    $clearSwitch();
    $check(Z39ServerSwitchBackfill::run($db) === true && $values() === ['server_enabled' => null, 'enable_server' => null] && $sruStatus() === 503, 'no switch rows: none created, the endpoint stays off');

    // (5b) Stored with a key this process does not have: it reads as "off".
    $pluginManager->setSetting($pluginId, 'server_enabled', 'true', true);
    $pluginManager->setSetting($pluginId, 'enable_server', '1', true);
    $snapshot = $rawRows();
    $realKey = $_ENV['PLUGIN_ENCRYPTION_KEY'] ?? null;
    $_ENV['PLUGIN_ENCRYPTION_KEY'] = 'another-key';
    $check(Z39ServerSwitchBackfill::run($db) === false && $rawRows() === $snapshot, 'a switch that cannot be decrypted is left as it is, and retried');
    if ($realKey === null) { unset($_ENV['PLUGIN_ENCRYPTION_KEY']); } else { $_ENV['PLUGIN_ENCRYPTION_KEY'] = $realKey; }
    $check(Z39ServerSwitchBackfill::run($db) === true && $sruStatus() !== 503, 'and with the right key again the server is still on');

    // (6) Plugin not installed at all.
    $db->query('DELETE FROM plugin_settings');
    $db->query('DELETE FROM plugins');
    $check(Z39ServerSwitchBackfill::run($db) === true, 'without the plugin the backfill is a no-op');
} finally {
    $pdo = null;
    $db->close();
    $admin->query("DROP DATABASE IF EXISTS `{$sandbox}`");
    $admin->close();
    if ($ownKey) {
        unset($_ENV['PLUGIN_ENCRYPTION_KEY']);
        putenv('PLUGIN_ENCRYPTION_KEY');
    }
}

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
