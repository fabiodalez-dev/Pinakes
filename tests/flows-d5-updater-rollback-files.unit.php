<?php
declare(strict_types=1);

/**
 * Flows review D5-A4 — a rolled-back update must put back EVERYTHING the
 * update replaced, and a rollback that cannot finish must not destroy what is
 * there.
 *
 * 1. Updater::backupAppFiles() saved app/, config/, locale/, public/assets,
 *    installer/ and vendor/ only. An update also replaces public/index.php,
 *    the root index.php, cron/, scripts/ and the bundled plugins under
 *    storage/plugins: after a failed migration those stayed at the NEW version
 *    while app/ went back to the old one.
 * 2. restoreAppFiles() deleted each destination and then copied the backup
 *    over it. When that copy failed halfway (a full disk is the usual reason an
 *    update fails at all) the installation was left without app/.
 *
 * Runs the REAL private backupAppFiles()/restoreAppFiles() on a temporary
 * installation root. copy() is shadowed in the App\Support namespace so a
 * write failure can be injected at a chosen file.
 *
 *   A. backup -> "update" -> rollback: every replaced path is the old one.
 *   B. A restore copy that fails: the exception surfaces, the destination
 *      still holds every file it had, nothing is left half-restored.
 *   C. A rollback copy written by the PREVIOUS version (six directories and
 *      version.json, nothing else) is still restored without error; what it
 *      does not contain is left as it is.
 *
 * No database needed. Run: php tests/flows-d5-updater-rollback-files.unit.php
 */

namespace App\Support {
    function copy(string $from, string $to, $context = null): bool
    {
        $needle = $GLOBALS['pkFailCopyOf'] ?? null;
        if (is_string($needle) && str_ends_with(str_replace('\\', '/', $from), $needle)) {
            // What a full disk does: a warning and false.
            @trigger_error('copy(): write failed: No space left on device', E_USER_WARNING);
            return false;
        }
        return \copy($from, $to);
    }
}

namespace {
    function __(string $s, ...$args): string
    {
        return $args ? sprintf($s, ...$args) : $s;
    }
    require dirname(__DIR__) . '/app/Support/Updater.php';

    $failed = 0;
    $passed = 0;
    $check = static function (bool $cond, string $label) use (&$failed, &$passed): void {
        if ($cond) { $passed++; echo "  OK   $label\n"; }
        else       { $failed++; echo "  FAIL $label\n"; }
    };

    $tmpRoot = sys_get_temp_dir() . '/pk_d5rollback_' . bin2hex(random_bytes(5));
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
    /** @param array<string, string> $files relative path => content */
    $write = static function (string $root, array $files): void {
        foreach ($files as $relative => $content) {
            $path = $root . '/' . $relative;
            if (!is_dir(dirname($path))) {
                mkdir(dirname($path), 0775, true);
            }
            file_put_contents($path, $content);
        }
    };
    /** @return array<string, string> relative path => content, sorted */
    $tree = static function (string $root, array $skip = ['storage/tmp']) : array {
        $out = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $item) {
            $relative = substr(str_replace('\\', '/', $item->getPathname()), strlen($root) + 1);
            foreach ($skip as $prefix) {
                if (str_starts_with($relative, $prefix)) {
                    continue 2;
                }
            }
            $out[$relative] = (string) file_get_contents($item->getPathname());
        }
        ksort($out);
        return $out;
    };

    $oldFiles = [
        'index.php'                         => 'old root index',
        'public/index.php'                  => 'old front controller',
        'public/assets/main.css'            => 'old css',
        'public/uploads/cover.jpg'          => 'user upload',
        'app/Support/A.php'                 => 'old A',
        'app/Support/B.php'                 => 'old B',
        'app/Controllers/C.php'             => 'old C',
        'config/settings.php'               => 'old config',
        'locale/it_IT.json'                 => 'old locale',
        'installer/index.php'               => 'old installer',
        'vendor/autoload.php'               => 'old vendor',
        'cron/full-maintenance.php'         => 'old cron',
        'scripts/manual-upgrade.php'        => 'old script',
        'storage/plugins/z39-server/plugin.json' => 'old bundled plugin',
        'storage/plugins/z39-server/src/S.php'   => 'old bundled plugin class',
        'storage/plugins/my-own/plugin.json'     => 'user plugin',
        'version.json'                      => '{"version":"1.0.0"}',
    ];
    /** What copyDirectory() + updateBundledPlugins() do to the tree. */
    $applyUpdate = static function (string $root) use ($write, $oldFiles): void {
        $new = [];
        foreach ($oldFiles as $relative => $content) {
            if (!str_starts_with($relative, 'public/uploads/') && !str_starts_with($relative, 'storage/plugins/my-own/')) {
                $new[$relative] = str_replace('old', 'NEW', $content);
            }
        }
        $new['version.json'] = '{"version":"2.0.0"}';
        $new['app/Support/NewInThisRelease.php'] = 'NEW file';
        $new['cron/new-job.php'] = 'NEW cron job';
        $new['storage/plugins/brand-new/plugin.json'] = 'NEW bundled plugin';
        $write($root, $new);
    };
    $mkRoot = static function (string $name) use ($tmpRoot, $write, $oldFiles): string {
        $root = $tmpRoot . '/' . $name;
        mkdir($root . '/storage/tmp', 0775, true);
        mkdir($root . '/storage/backups', 0775, true);
        $write($root, $oldFiles);
        return $root;
    };

    $ref = new ReflectionClass(App\Support\Updater::class);
    $mkUpdater = static function (string $root) use ($ref): object {
        $updater = $ref->newInstanceWithoutConstructor();
        $ref->getProperty('rootPath')->setValue($updater, $root);
        $ref->getProperty('backupPath')->setValue($updater, $root . '/storage/backups');
        return $updater;
    };
    $call = static fn (object $updater, string $method, array $args = []) => $ref->getMethod($method)->invoke($updater, ...$args);

    try {
        // -------------------------------------------------------------------
        echo "A. backup -> update -> rollback restores every replaced path\n";
        // -------------------------------------------------------------------
        $root = $mkRoot('a');
        $before = $tree($root);
        $updater = $mkUpdater($root);
        $backup = (string) $call($updater, 'backupAppFiles');
        $applyUpdate($root);
        $check($tree($root) !== $before, 'setup: the update changed the tree');
        $call($updater, 'restoreAppFiles', [$backup]);
        $after = $tree($root);

        foreach ([
            'public/index.php'                         => 'the front controller',
            'index.php'                                => 'the root index.php',
            'cron/full-maintenance.php'                => 'cron/',
            'scripts/manual-upgrade.php'               => 'scripts/',
            'storage/plugins/z39-server/plugin.json'   => 'a bundled plugin manifest',
            'storage/plugins/z39-server/src/S.php'     => 'a bundled plugin class',
            'app/Support/A.php'                        => 'app/',
            'vendor/autoload.php'                      => 'vendor/',
            'version.json'                             => 'version.json',
        ] as $relative => $label) {
            $check(($after[$relative] ?? null) === $oldFiles[$relative], "{$label} is back to the old version");
        }
        $check(!isset($after['cron/new-job.php']) && !isset($after['app/Support/NewInThisRelease.php']), 'files the update added to cron/ and app/ are gone');
        $check(!isset($after['storage/plugins/brand-new/plugin.json']), 'a bundled plugin the update added is gone');
        $check(($after['storage/plugins/my-own/plugin.json'] ?? null) === 'user plugin', 'a plugin the user installed is untouched');
        $check(($after['public/uploads/cover.jpg'] ?? null) === 'user upload', 'user uploads are untouched');
        $check($after === $before, 'the whole tree is byte-identical to the one before the update');
        $leftovers = array_filter(array_keys($after), static fn (string $p): bool => str_contains($p, '.rollback-') || str_contains($p, '.replaced-'));
        $check($leftovers === [], 'no staging directory is left behind');

        // -------------------------------------------------------------------
        echo "B. A restore copy that fails does not destroy the destination\n";
        // -------------------------------------------------------------------
        $root = $mkRoot('b');
        $updater = $mkUpdater($root);
        $backup = (string) $call($updater, 'backupAppFiles');
        $applyUpdate($root);
        $updated = $tree($root);

        // The disk fills up while app/ is being copied back.
        $GLOBALS['pkFailCopyOf'] = '/app/Support/B.php';
        $thrown = null;
        try {
            $call($updater, 'restoreAppFiles', [$backup]);
        } catch (\Throwable $e) {
            $thrown = $e;
        } finally {
            $GLOBALS['pkFailCopyOf'] = null;
        }
        $after = $tree($root);
        $check($thrown !== null, 'the failed rollback is reported');
        $appBefore = array_filter($updated, static fn (string $p): bool => str_starts_with($p, 'app/'), ARRAY_FILTER_USE_KEY);
        $appAfter = array_filter($after, static fn (string $p): bool => str_starts_with($p, 'app/'), ARRAY_FILTER_USE_KEY);
        $check(count($appAfter) === count($appBefore) && count($appAfter) === 4, 'app/ still has every file (' . count($appAfter) . ' of ' . count($appBefore) . ')');
        $check($appAfter === $appBefore, 'app/ is exactly as it was before the rollback attempt');
        $leftovers = array_filter(array_keys($after), static fn (string $p): bool => str_contains($p, '.rollback-') || str_contains($p, '.replaced-'));
        $check($leftovers === [], 'the partial copy was cleaned up');
        $check(is_dir($backup) && is_file($backup . '/app/Support/A.php'), 'the backup is still there for a manual restore');

        // A second attempt, with room on the disk, completes the rollback.
        $call($updater, 'restoreAppFiles', [$backup]);
        $final = $tree($root);
        $check(($final['app/Support/B.php'] ?? null) === 'old B' && ($final['public/index.php'] ?? null) === 'old front controller', 'a retry completes the rollback');

        // -------------------------------------------------------------------
        echo "C. A rollback copy made by the previous version still restores\n";
        // -------------------------------------------------------------------
        $root = $mkRoot('c');
        $updater = $mkUpdater($root);
        // Exactly what the 0.9.6 backupAppFiles() left under storage/tmp.
        $oldBackup = $root . '/storage/tmp/pinakes_app_backup_2026-11-20_101500';
        $legacy = [];
        foreach ($oldFiles as $relative => $content) {
            foreach (['app/', 'config/', 'locale/', 'public/assets/', 'installer/', 'vendor/'] as $prefix) {
                if (str_starts_with($relative, $prefix)) {
                    $legacy[$relative] = $content;
                }
            }
        }
        $legacy['version.json'] = $oldFiles['version.json'];
        $write($oldBackup, $legacy);
        $applyUpdate($root);
        $updated = $tree($root);

        $thrown = null;
        try {
            $call($updater, 'restoreAppFiles', [$oldBackup]);
        } catch (\Throwable $e) {
            $thrown = $e;
        }
        $after = $tree($root);
        $check($thrown === null, 'the old-format copy restores without error' . ($thrown === null ? '' : ' — ' . $thrown->getMessage()));
        $check(($after['app/Support/A.php'] ?? null) === 'old A' && ($after['vendor/autoload.php'] ?? null) === 'old vendor'
            && ($after['public/assets/main.css'] ?? null) === 'old css' && ($after['version.json'] ?? null) === $oldFiles['version.json'], 'the six directories and version.json are back to the old version');
        $check(!isset($after['app/Support/NewInThisRelease.php']), 'files the update added to app/ are gone');
        $notInBackup = ['public/index.php', 'index.php', 'cron/full-maintenance.php', 'cron/new-job.php', 'scripts/manual-upgrade.php',
            'storage/plugins/z39-server/plugin.json', 'storage/plugins/brand-new/plugin.json', 'storage/plugins/my-own/plugin.json'];
        $untouched = true;
        foreach ($notInBackup as $relative) {
            $untouched = $untouched && ($after[$relative] ?? null) === ($updated[$relative] ?? null) && isset($after[$relative]);
        }
        $check($untouched, 'paths the old copy does not contain (front controllers, cron/, scripts/, plugins) are left as they are');
        $leftovers = array_filter(array_keys($after), static fn (string $p): bool => str_contains($p, '.rollback-') || str_contains($p, '.replaced-'));
        $check($leftovers === [], 'no staging directory is left behind');
    } finally {
        if (is_dir($tmpRoot)) {
            $rm($tmpRoot);
        }
    }

    echo "\n$passed passed, $failed failed\n";
    exit($failed === 0 ? 0 : 1);
}
