<?php
declare(strict_types=1);

/**
 * Flows review D5-A7 — installing a plugin from a ZIP.
 *
 * 1. PluginManager::installFromZip() limited the uploaded file to 100 MB but
 *    not what it expands to, and read every entry whole into memory: a package
 *    of a few hundred kilobytes could write gigabytes into storage/plugins.
 * 2. PluginManager::deleteDirectory() used is_dir() alone, which follows
 *    symbolic links: removing a plugin directory that contains a link to a
 *    directory emptied the directory it points to.
 * 3. PluginController::upload() passed a missing client filename (null, which
 *    PSR-7 allows) to pathinfo(): a TypeError, answered as a 500 that echoed
 *    the PHP message.
 *
 * Runs the REAL PluginManager against a sandbox database and a temporary
 * plugins directory (so nothing is written under storage/plugins).
 *
 *   A. A package that expands beyond the ceiling is refused and leaves no file
 *      behind; a normal package still installs, byte for byte.
 *   B. deleteDirectory() removes a link without touching its target.
 *   C. An upload without a filename is a 400 "only ZIP files", not a 500.
 *
 * Needs MySQL for A (sandbox database <DB_NAME>_d5zip, dropped at the end).
 * Run: php tests/flows-d5-plugin-zip-install.unit.php
 */

use App\Controllers\PluginController;
use App\Support\HookManager;
use App\Support\PluginManager;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\Response;
use Slim\Psr7\UploadedFile;

$ROOT = dirname(__DIR__);
require $ROOT . '/vendor/autoload.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
Dotenv\Dotenv::createImmutable($ROOT)->safeLoad();

$failed = 0;
$passed = 0;
$check = static function (bool $cond, string $label) use (&$failed, &$passed): void {
    if ($cond) { $passed++; echo "  OK   $label\n"; }
    else       { $failed++; echo "  FAIL $label\n"; }
};

$tmpRoot = sys_get_temp_dir() . '/pk_d5zip_' . bin2hex(random_bytes(5));
mkdir($tmpRoot . '/plugins', 0700, true);
$rm = static function (string $dir) use (&$rm): void {
    foreach (scandir($dir) ?: [] as $f) {
        if ($f === '.' || $f === '..') {
            continue;
        }
        $p = $dir . '/' . $f;
        is_dir($p) && !is_link($p) ? $rm($p) : unlink($p);
    }
    rmdir($dir);
};
$managerRef = new ReflectionClass(PluginManager::class);

// ---------------------------------------------------------------------------
echo "B. deleteDirectory() does not follow symbolic links\n";
// ---------------------------------------------------------------------------
$outside = $tmpRoot . '/outside';
mkdir($outside . '/sub', 0700, true);
file_put_contents($outside . '/keep.txt', 'user data');
file_put_contents($outside . '/sub/keep2.txt', 'user data 2');
$pluginDir = $tmpRoot . '/plugins/with-link';
mkdir($pluginDir . '/src', 0700, true);
file_put_contents($pluginDir . '/src/a.php', '<?php');
symlink($outside, $pluginDir . '/linked-dir');
symlink($outside . '/keep.txt', $pluginDir . '/linked-file');

$bare = $managerRef->newInstanceWithoutConstructor();
$delete = $managerRef->getMethod('deleteDirectory');
$delete->setAccessible(true);
$delete->invoke($bare, $pluginDir);
$check(!file_exists($pluginDir) && !is_link($pluginDir . '/linked-dir'), 'the plugin directory is removed, links included');
$check(is_file($outside . '/keep.txt') && is_file($outside . '/sub/keep2.txt'), 'the directory a link pointed to still has its files');

$linkOnly = $tmpRoot . '/plugins/just-a-link';
symlink($outside, $linkOnly);
$delete->invoke($bare, $linkOnly);
$check(!is_link($linkOnly) && is_file($outside . '/keep.txt'), 'a plugin path that is itself a link is unlinked, its target kept');

// ---------------------------------------------------------------------------
echo "C. An upload without a client filename\n";
// ---------------------------------------------------------------------------
$_SESSION = ['user' => ['id' => 1, 'tipo_utente' => 'admin']];
$controller = new PluginController($bare);
$tmpUpload = $tmpRoot . '/upload.bin';
file_put_contents($tmpUpload, 'not a zip');
$stream = (new StreamFactory())->createStreamFromFile($tmpUpload);
$request = (new ServerRequestFactory())->createServerRequest('POST', 'http://localhost/admin/plugins/upload')
    ->withUploadedFiles(['plugin_file' => new UploadedFile($stream, null, 'application/zip', 9, UPLOAD_ERR_OK)]);
$response = $controller->upload($request, new Response());
$json = json_decode((string) $response->getBody(), true);
$check($response->getStatusCode() === 400, 'it is a 400 (got ' . $response->getStatusCode() . ')');
$check(is_array($json) && ($json['message'] ?? '') === 'Solo file ZIP sono accettati.' && !str_contains((string) json_encode($json), 'pathinfo'), 'with the "only ZIP files" message, no PHP error text');

// ---------------------------------------------------------------------------
echo "A. The extraction ceiling\n";
// ---------------------------------------------------------------------------
// E2E_DB_* first, then .env (decoded by the application's parser).
$dotenv = is_file($ROOT . '/.env') ? Dotenv\Dotenv::parse((string) file_get_contents($ROOT . '/.env')) : [];
$env = [];
foreach (['HOST', 'USER', 'PASS', 'NAME', 'PORT', 'SOCKET'] as $part) {
    $override = getenv('E2E_DB_' . $part);
    $env['DB_' . $part] = $override !== false && $override !== '' ? $override : (string) ($dotenv['DB_' . $part] ?? '');
}
$socket = $env['DB_SOCKET'];
$connect = static function (?string $database) use ($env, $socket): mysqli {
    $db = new mysqli($env['DB_HOST'] !== '' ? $env['DB_HOST'] : 'localhost', $env['DB_USER'], $env['DB_PASS'], $database,
        (int) ($env['DB_PORT'] !== '' ? $env['DB_PORT'] : 3306), $socket !== '' ? $socket : null);
    $db->set_charset('utf8mb4');
    return $db;
};
$sandbox = ($env['DB_NAME'] !== '' ? $env['DB_NAME'] : 'pinakes_test') . '_d5zip';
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

try {
    $schema = (string) file_get_contents($ROOT . '/installer/database/schema.sql');
    $db->query('SET FOREIGN_KEY_CHECKS=0');
    foreach (['plugins', 'plugin_settings', 'plugin_hooks', 'plugin_data', 'plugin_logs'] as $table) {
        if (preg_match('/CREATE TABLE `' . $table . '` \(.*?\n\) ENGINE=[^;]*;/s', $schema, $m) !== 1) {
            throw new RuntimeException("CREATE TABLE {$table} not found in schema.sql");
        }
        $db->query($m[0]);
    }
    $db->query('SET FOREIGN_KEY_CHECKS=1');

    $manager = new PluginManager($db, new HookManager($db));
    // Everything this test extracts stays in the temporary directory.
    $managerRef->getProperty('pluginsDir')->setValue($manager, $tmpRoot . '/plugins');

    /** @param array<string, string> $files name => content; @param array<string, string> $bigFiles name => path on disk */
    $mkZip = static function (string $name, array $files, array $bigFiles = []) use ($tmpRoot): string {
        $path = $tmpRoot . '/' . $name . '.zip';
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach ($files as $entry => $content) {
            $zip->addFromString($entry, $content);
        }
        foreach ($bigFiles as $entry => $source) {
            $zip->addFile($source, $entry);
        }
        $zip->close();
        return $path;
    };
    $manifest = static fn (string $name): string => (string) json_encode([
        'name' => $name, 'display_name' => 'D5 test ' . $name, 'version' => '1.0.0', 'main_file' => 'plugin.php', 'description' => 'test',
    ]);
    $mainFile = "<?php\n// test plugin: no class, nothing to run\n";
    $entriesIn = static function (string $dir): array {
        if (!is_dir($dir)) {
            return [];
        }
        return array_values(array_diff(scandir($dir) ?: [], ['.', '..']));
    };

    // 300 MB of zeros: about 300 KB once compressed.
    $zeros = $tmpRoot . '/zeros.bin';
    $fh = fopen($zeros, 'wb');
    ftruncate($fh, 300 * 1024 * 1024);
    fclose($fh);
    $bomb = $mkZip('zz_d5_bomb', ['zz_d5_bomb/plugin.json' => $manifest('zz_d5_bomb'), 'zz_d5_bomb/plugin.php' => $mainFile], ['zz_d5_bomb/filler.bin' => $zeros]);
    unlink($zeros);
    $check(filesize($bomb) < 5 * 1024 * 1024, 'setup: the package is small on disk (' . round(filesize($bomb) / 1024) . ' KB) and expands to 300 MB');

    $result = $manager->installFromZip($bomb);
    $check(($result['success'] ?? null) === false, 'the package is refused');
    $check(str_contains((string) ($result['message'] ?? ''), 'troppo grande'), 'because of its expanded size (message: ' . (string) ($result['message'] ?? '') . ')');
    $check($entriesIn($tmpRoot . '/plugins') === [], 'nothing is left in the plugins directory (' . implode(', ', $entriesIn($tmpRoot . '/plugins')) . ')');
    $check((int) $db->query('SELECT COUNT(*) FROM plugins')->fetch_row()[0] === 0, 'no plugin row is created');
    // Whatever the outcome above, do not leave 300 MB around for the next check.
    foreach ($entriesIn($tmpRoot . '/plugins') as $leftover) {
        $rm($tmpRoot . '/plugins/' . $leftover);
    }
    $db->query('DELETE FROM plugins');

    $payload = random_bytes(3 * 1024 * 1024 + 17); // spans several read chunks
    $good = $mkZip('zz_d5_good', [
        'zz_d5_good/plugin.json'      => $manifest('zz_d5_good'),
        // PluginManager derives the class name from the plugin name.
        'zz_d5_good/plugin.php'       => "<?php\nclass Zz_d5_goodPlugin\n{\n    public function __construct(\$db = null, \$hookManager = null)\n    {\n    }\n}\n",
        'zz_d5_good/assets/data.bin'  => $payload,
        'zz_d5_good/assets/empty.txt' => '',
        'zz_d5_good/src/deep/A.php'   => "<?php\n// nested\n",
    ]);
    $result = $manager->installFromZip($good);
    $installed = $tmpRoot . '/plugins/zz_d5_good';
    $check(($result['success'] ?? null) === true, 'a normal package still installs' . (($result['success'] ?? null) === true ? '' : ' — ' . (string) ($result['message'] ?? '')));
    $check(is_file($installed . '/assets/data.bin') && hash_file('sha256', $installed . '/assets/data.bin') === hash('sha256', $payload), 'a multi-megabyte file is extracted byte for byte');
    $check(is_file($installed . '/assets/empty.txt') && filesize($installed . '/assets/empty.txt') === 0, 'an empty file is extracted as an empty file');
    $check(is_file($installed . '/src/deep/A.php') && is_file($installed . '/plugin.json'), 'nested directories and the manifest are in place');
    $check((int) $db->query("SELECT COUNT(*) FROM plugins WHERE name = 'zz_d5_good'")->fetch_row()[0] === 1, 'and the plugin is registered');
} finally {
    $db->close();
    $admin->query("DROP DATABASE IF EXISTS `{$sandbox}`");
    $admin->close();
    if (is_dir($tmpRoot)) {
        $rm($tmpRoot);
    }
}

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
