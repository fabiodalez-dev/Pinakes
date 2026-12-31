<?php
declare(strict_types=1);

/**
 * Most bundled plugins sit behind a wrapper that forwards unknown calls through
 * __call(). For such an object is_callable() is true for ANY method name and
 * method_exists() is false for a method only the inner class has, so the core
 * misread the plugins in both directions (issue #611):
 *
 * - a switched-off plugin without tables logged a failed schema sync on every
 *   maintenance pass;
 * - frbr-lrm's data repair was never seen, so an update from the admin page
 *   left the rows of deleted works as they were;
 * - the settings address of a plugin without a settings page answered with an
 *   error instead of 404.
 *
 * Runs in a disposable database.
 */

require dirname(__DIR__) . '/vendor/autoload.php';
require __DIR__ . '/helpers/hardening-sandbox-db.php';

use App\Controllers\PluginController;
use App\Support\HookManager;
use App\Support\PluginManager;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

$passed = 0;
$failed = 0;
$check = static function (bool $ok, string $label, string $detail = '') use (&$passed, &$failed): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $label . ($ok || $detail === '' ? '' : "  [{$detail}]") . "\n";
    $ok ? $passed++ : $failed++;
};

$_ENV['PLUGIN_ENCRYPTION_KEY'] = bin2hex(random_bytes(16));
$sandbox = hardeningSandboxDb('wrap');
if ($sandbox === null) {
    fwrite(STDERR, "FAIL: no database configured — this suite is mandatory\n");
    exit(1);
}
register_shutdown_function($sandbox['drop']);
$db = $sandbox['db'];

$log = dirname(__DIR__) . '/storage/logs/app.log';
/** Runs $work and returns the "Schema sync of inactive" lines it logged. */
$syncWarnings = static function (callable $work) use ($log): array {
    clearstatcache();
    $from = is_file($log) ? (int) filesize($log) : 0;
    $work();
    $new = is_file($log) ? (string) file_get_contents($log, false, null, $from) : '';
    return array_values(array_filter(explode("\n", $new), static fn (string $l): bool => str_contains($l, 'Schema sync of inactive')));
};
$manager = static fn (): PluginManager => new PluginManager($db, new HookManager($db));
$sync = static function () use ($manager): void {
    $manager()->autoRegisterBundledPlugins();
};
$pluginId = static fn (string $name): int => (int) ($db->query("SELECT id FROM plugins WHERE name = '{$name}'")->fetch_row()[0] ?? 0);

$sync();

echo "== every wrapper shows what its plugin declares\n";
$instantiate = new ReflectionMethod(PluginManager::class, 'instantiatePlugin');
$wrapped = 0;
foreach ($db->query('SELECT id, name, path, main_file FROM plugins ORDER BY name')->fetch_all(MYSQLI_ASSOC) as $row) {
    $object = $instantiate->invoke($manager(), $row, false);
    $inner = (new ReflectionObject($object))->hasProperty('instance')
        ? (new ReflectionProperty($object, 'instance'))->getValue($object)
        : null;
    if (!is_object($inner)) {
        continue;
    }
    $wrapped++;
    // The methods PluginManager looks for with method_exists().
    $hidden = array_filter(
        ['expectedTables', 'expectedColumns', 'expectedForeignKeys', 'needsDataRepair'],
        static fn (string $m): bool => method_exists($inner, $m) && !method_exists($object, $m)
    );
    $check($hidden === [], $row['name'], 'hidden by the wrapper: ' . implode(', ', $hidden));
}
$check($wrapped > 5, 'the wrapped plugins were found', (string) $wrapped);

echo "== switched-off plugins\n";
$db->query('UPDATE plugins SET is_active = 0');
$lines = $syncWarnings($sync);
$check($lines === [], 'a healthy sync logs no failure', (string) ($lines[0] ?? ''));

// A sync that really fails must still be logged: the foreign key cannot come
// back while the table it points at is missing.
$ncip = $pluginId('ncip-server');
$check($manager()->activatePlugin($ncip)['success'] === true, 'setup: ncip-server created its tables');
$db->query('UPDATE plugins SET is_active = 0');
foreach ($db->query("SELECT DISTINCT CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ncip_transactions'
      AND COLUMN_NAME = 'prenotazione_id' AND REFERENCED_TABLE_NAME IS NOT NULL")->fetch_all() as [$fk]) {
    $db->query("ALTER TABLE ncip_transactions DROP FOREIGN KEY `{$fk}`");
}
$db->query('SET FOREIGN_KEY_CHECKS = 0');
$db->query('RENAME TABLE prenotazioni TO zz_prenotazioni');
$db->query('SET FOREIGN_KEY_CHECKS = 1');
$lines = $syncWarnings($sync);
$check(count($lines) === 1 && str_contains($lines[0], 'ncip-server'), 'a sync that fails is still logged, once', implode(' | ', $lines));
$db->query('RENAME TABLE zz_prenotazioni TO prenotazioni');

echo "== frbr-lrm repairs the rows of deleted works after an update\n";
$frbr = $pluginId('frbr-lrm');
$check($manager()->activatePlugin($frbr)['success'] === true, 'setup: frbr-lrm is active');
$db->query("INSERT INTO opere (titolo_uniforme, deleted_at) VALUES ('Deleted work', '2026-01-02 03:04:05'), ('Live work', NULL)");
$deletedWork = (int) $db->insert_id;
$db->query("INSERT INTO espressioni (opera_id) VALUES ({$deletedWork}), (" . ($deletedWork + 1) . ')');
$orphan = (int) $db->insert_id;
$db->query("INSERT INTO libri (titolo, espressione_id) VALUES ('Book of the deleted work', {$orphan}), ('Book of the live work', " . ($orphan + 1) . ')');
$book = (int) $db->insert_id;
// Same version on disk and in the database, hooks in place: what an update from
// the admin page leaves behind.
$sync();
$value = static fn (string $sql): mixed => $db->query($sql)->fetch_row()[0];
$check($value("SELECT deleted_at FROM espressioni WHERE id = {$orphan}") === '2026-01-02 03:04:05', 'the expression of the deleted work is deleted with it');
$check($value("SELECT espressione_id FROM libri WHERE id = {$book}") === null, 'its book no longer points at it');
$check($value('SELECT deleted_at FROM espressioni WHERE id = ' . ($orphan + 1)) === null
    && (int) $value('SELECT espressione_id FROM libri WHERE id = ' . ($book + 1)) === $orphan + 1, 'the live work is untouched');

echo "== settings address of a plugin without a settings page\n";
$_SESSION['user'] = ['id' => 1, 'tipo_utente' => 'admin'];
$controller = new PluginController($manager());
foreach (['openurl-resolver', 'open-library', 'deezer'] as $name) {
    $id = $pluginId($name);
    try {
        $answer = (string) $controller->settingsPage(
            (new ServerRequestFactory())->createServerRequest('GET', "/admin/plugins/{$id}/settings"),
            new Response(),
            ['id' => (string) $id]
        )->getStatusCode();
    } catch (\Throwable $e) {
        $answer = $e::class . ': ' . $e->getMessage();
    }
    $check($id > 0 && $answer === '404', "{$name} answers 404", $answer);
}

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
