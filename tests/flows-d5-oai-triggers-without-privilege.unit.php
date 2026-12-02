<?php
declare(strict_types=1);

/**
 * Flows review D5-A9 — the OAI-PMH plugin on a host that refuses triggers.
 *
 * The plugin is designed to work without its deletion triggers (Identify then
 * says deletedRecord=no). But mysqli runs in STRICT mode: a refused
 * CREATE TRIGGER (no TRIGGER privilege, or binary logging without SUPER, both
 * ordinary on shared hosting) is an exception, and installTriggers() rethrew
 * it. ensureSchema() failed, and so did onActivate()/onInstall(): the plugin
 * could not be activated at all on those hosts. In onUninstall() the first
 * refused DROP TRIGGER skipped the remaining ones.
 *
 * Runs the REAL App\Plugins\OaiPmhServer\OaiPmhServerPlugin against a sandbox
 * database, through a mysqli that refuses trigger statements exactly as the
 * server does for an account without the privilege (error 1142, thrown).
 *
 *   A. No TRIGGER privilege: onInstall() and onActivate() succeed, the tables
 *      and the hooks are there, no trigger exists.
 *   B. With the privilege, nothing changes: the trigger is created.
 *   C. onUninstall(): every trigger is attempted even when the first DROP is
 *      refused, and no exception escapes.
 *
 * Needs MySQL (sandbox database <DB_NAME>_d5oai, dropped at the end).
 * Run: php tests/flows-d5-oai-triggers-without-privilege.unit.php
 */

use App\Plugins\OaiPmhServer\OaiPmhServerPlugin;
use App\Support\HookManager;

$ROOT = dirname(__DIR__);
require $ROOT . '/vendor/autoload.php';
require_once $ROOT . '/storage/plugins/oai-pmh-server/OaiPmhServerPlugin.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

/** A connection whose account may not create (or drop) triggers. */
final class D5OaiRestrictedDb extends mysqli
{
    public bool $denyCreate = false;
    /** @var list<string> trigger names whose DROP is refused */
    public array $denyDrop = [];
    /** @var list<string> */
    public array $dropAttempts = [];

    public function query(string $query, int $result_mode = MYSQLI_STORE_RESULT): mysqli_result|bool
    {
        if ($this->denyCreate && preg_match('/^\s*CREATE\s+TRIGGER/i', $query) === 1) {
            throw new mysqli_sql_exception("TRIGGER command denied to user 'app'@'localhost' for table `libri`", 1142);
        }
        if (preg_match('/^\s*DROP\s+TRIGGER\s+IF\s+EXISTS\s+`?(\w+)`?/i', $query, $m) === 1) {
            $this->dropAttempts[] = $m[1];
            if (in_array($m[1], $this->denyDrop, true)) {
                throw new mysqli_sql_exception("TRIGGER command denied to user 'app'@'localhost' for table `libri`", 1142);
            }
        }
        return parent::query($query, $result_mode);
    }
}

$failed = 0;
$passed = 0;
$check = static function (bool $cond, string $label) use (&$failed, &$passed): void {
    if ($cond) { $passed++; echo "  OK   $label\n"; }
    else       { $failed++; echo "  FAIL $label\n"; }
};

$env = Dotenv\Dotenv::parse((string) file_get_contents($ROOT . '/.env'));
$socket = (string) ($env['DB_SOCKET'] ?? '');
$sandbox = (string) (getenv('E2E_DB_NAME') ?: ($env['DB_NAME'] ?? 'pinakes_test')) . '_d5oai';
/** @template T of mysqli @param class-string<T> $class @return T */
$connect = static function (string $class, ?string $database) use ($env, $socket): mysqli {
    $db = new $class($env['DB_HOST'] ?? 'localhost', $env['DB_USER'] ?? '', $env['DB_PASS'] ?? '', $database,
        (int) ($env['DB_PORT'] ?? 3306), $socket !== '' ? $socket : null);
    $db->set_charset('utf8mb4');
    return $db;
};

$admin = $connect(mysqli::class, null);
$admin->query("DROP DATABASE IF EXISTS `{$sandbox}`");
$admin->query("CREATE DATABASE `{$sandbox}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
/** @var D5OaiRestrictedDb $db */
$db = $connect(D5OaiRestrictedDb::class, $sandbox);

try {
    // The core tables the plugin relies on, as schema.sql declares them.
    $schema = (string) file_get_contents($ROOT . '/installer/database/schema.sql');
    $db->query('SET FOREIGN_KEY_CHECKS=0');
    foreach (['libri', 'plugins', 'plugin_hooks'] as $table) {
        if (preg_match('/CREATE TABLE `' . $table . '` \(.*?\n\) ENGINE=[^;]*;/s', $schema, $m) !== 1) {
            throw new RuntimeException("CREATE TABLE {$table} not found in schema.sql");
        }
        $db->query($m[0]);
    }
    $db->query('SET FOREIGN_KEY_CHECKS=1');
    $db->query(
        "INSERT INTO plugins (name, display_name, description, version, author, is_active, path, main_file, installed_at)
         VALUES ('oai-pmh-server', 'OAI-PMH', 'test', '1.0.0', 'test', 0, 'oai-pmh-server', 'wrapper.php', NOW())"
    );
    $pluginId = (int) $db->insert_id;

    $triggers = static function () use ($db): array {
        $names = [];
        foreach ($db->query('SELECT TRIGGER_NAME FROM INFORMATION_SCHEMA.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() ORDER BY TRIGGER_NAME')->fetch_all(MYSQLI_NUM) as $r) {
            $names[] = $r[0];
        }
        return $names;
    };
    $tableExists = static fn (string $t): bool => (int) $db->query(
        "SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$t}'"
    )->fetch_row()[0] === 1;
    $newPlugin = static function () use ($db, $pluginId): OaiPmhServerPlugin {
        $plugin = new OaiPmhServerPlugin($db, new HookManager($db));
        $plugin->setPluginId($pluginId);
        return $plugin;
    };
    $attempt = static function (callable $call): ?\Throwable {
        try {
            $call();
            return null;
        } catch (\Throwable $e) {
            return $e;
        }
    };

    // -----------------------------------------------------------------------
    echo "A. A host without the TRIGGER privilege\n";
    // -----------------------------------------------------------------------
    $db->denyCreate = true;
    $error = $attempt(static fn () => $newPlugin()->onInstall());
    $check($error === null, 'onInstall() succeeds' . ($error === null ? '' : ' — ' . get_class($error) . ': ' . $error->getMessage()));
    $error = $attempt(static fn () => $newPlugin()->onActivate());
    $check($error === null, 'onActivate() succeeds' . ($error === null ? '' : ' — ' . get_class($error) . ': ' . $error->getMessage()));
    $check($tableExists('oai_deleted_records') && $tableExists('oai_resumption_tokens'), 'the plugin tables exist');
    $hooks = (int) $db->query("SELECT COUNT(*) FROM plugin_hooks WHERE plugin_id = {$pluginId}")->fetch_row()[0];
    $check($hooks >= 2, "the plugin hooks are registered ({$hooks})");
    $check($triggers() === [], 'no trigger exists (the plugin runs with deletedRecord=no)');

    // -----------------------------------------------------------------------
    echo "B. A host with the privilege is unaffected\n";
    // -----------------------------------------------------------------------
    $db->denyCreate = false;
    $error = $attempt(static fn () => $newPlugin()->onActivate());
    $check($error === null, 'onActivate() succeeds');
    $check(in_array('trg_libri_soft_delete', $triggers(), true), 'the libri deletion trigger is created');

    // -----------------------------------------------------------------------
    echo "C. onUninstall() drops what it can\n";
    // -----------------------------------------------------------------------
    $db->dropAttempts = [];
    $db->denyDrop = ['trg_libri_soft_delete'];
    $error = $attempt(static fn () => $newPlugin()->onUninstall());
    $check($error === null, 'a refused DROP does not escape onUninstall()' . ($error === null ? '' : ' — ' . $error->getMessage()));
    $check($db->dropAttempts === ['trg_libri_soft_delete', 'trg_archival_soft_delete', 'trg_emeroteca_hard_delete'], 'all three triggers are attempted (' . implode(', ', $db->dropAttempts) . ')');

    $db->denyDrop = [];
    $error = $attempt(static fn () => $newPlugin()->onUninstall());
    $check($error === null && $triggers() === [], 'with the privilege, uninstall removes the trigger');
    $check($tableExists('oai_deleted_records'), 'and keeps the deletion history table, as before');
} finally {
    $db->close();
    $admin->query("DROP DATABASE IF EXISTS `{$sandbox}`");
    $admin->close();
}

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
