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
 *   A. backup -> "update" -> rollback: every replaced path is the old one,
 *      including the root .htaccess, storage/.htaccess, bin/, data/ and
 *      public/installer/ that the release package also ships.
 *   B. The copy staged next to a directory cannot be written (no room for a
 *      SECOND copy of vendor/ on a nearly full disk): the rollback falls back
 *      to overwriting in place and the old version is there all the same.
 *      When even the in-place copy fails, the failure is reported, no file
 *      is missing and the backup is kept for a retry.
 *   C. A rollback copy written by the PREVIOUS version (six directories and
 *      version.json, nothing else) is still restored without error; what it
 *      does not contain is left as it is.
 *   D. A directory that cannot be renamed (a mount point: storage/plugins
 *      in Docker) is restored in place: its content ends up equal to the
 *      backup, and nothing else is affected.
 *   E. A directory whose restore really fails does not stop the rollback:
 *      the following directories, both front controllers and version.json
 *      are still restored, ONE exception at the end names what failed, and
 *      the directory that failed has lost no file.
 *   F. A file with ".." inside its NAME (a..b.json) is backed up and
 *      restored; only a ".." path SEGMENT is a traversal.
 *   G. Symbolic links the operator put in a restored directory (a plugin
 *      linked into storage/plugins) are still there after the rollback,
 *      whether the directory was swapped by rename or restored in place.
 *   H. A directory that cannot be renamed, on a disk with room for only one
 *      copy of it: the staged copy is deleted BEFORE the in-place restore
 *      starts, so the in-place copy has the room the staged copy took.
 *
 * No database needed. Run: php tests/flows-d5-updater-rollback-files.unit.php
 */

namespace App\Support {
    function copy(string $from, string $to, $context = null): bool
    {
        $fromHit = false;
        foreach ((array) ($GLOBALS['pkFailCopyOf'] ?? []) as $needle) {
            $fromHit = $fromHit || str_ends_with(str_replace('\\', '/', $from), (string) $needle);
        }
        $into = $GLOBALS['pkFailCopyInto'] ?? null;
        // A disk with room for ONE copy of storage/plugins: writing into the
        // directory fails while a staged copy of it still takes the space.
        $diskOf = $GLOBALS['pkDiskFullWhileStagedIn'] ?? null;
        if (is_string($diskOf) && str_starts_with(str_replace('\\', '/', $to), $diskOf . '/plugins/')) {
            $staged = glob($diskOf . '/.plugins.rollback-*') ?: [];
            $GLOBALS['pkInPlaceCopiesWithStaging'] = ($GLOBALS['pkInPlaceCopiesWithStaging'] ?? 0) + ($staged === [] ? 0 : 1);
            if ($staged !== []) {
                @trigger_error('copy(): write failed: No space left on device', E_USER_WARNING);
                return false;
            }
        }
        if ($fromHit || (is_string($into) && str_contains(str_replace('\\', '/', $to), $into))) {
            // What a full disk does: a warning and false.
            @trigger_error('copy(): write failed: No space left on device', E_USER_WARNING);
            return false;
        }
        return \copy($from, $to);
    }

    /**
     * A directory that cannot be renamed: what rename() answers for a mount
     * point or a Docker volume (EBUSY / EXDEV), while writing INSIDE it works.
     * Deterministic and independent of the host filesystem; the paths to
     * refuse are listed by suffix in $GLOBALS['pkFailRenameOf'].
     */
    function rename(string $from, string $to, $context = null): bool
    {
        foreach ((array) ($GLOBALS['pkFailRenameOf'] ?? []) as $suffix) {
            if (str_ends_with(str_replace('\\', '/', $from), $suffix) || str_ends_with(str_replace('\\', '/', $to), $suffix)) {
                @trigger_error('rename(): Device or resource busy', E_USER_WARNING);
                return false;
            }
        }
        return \rename($from, $to);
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
        '.htaccess'                         => 'old root htaccess',
        'storage/.htaccess'                 => 'old storage htaccess',
        'bin/pinakes'                       => 'old bin',
        'data/dewey/levels.json'            => 'old dewey data',
        'public/installer/index.php'        => 'old public installer',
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
            '.htaccess'                                => 'the root .htaccess',
            'storage/.htaccess'                        => 'storage/.htaccess',
            'bin/pinakes'                              => 'bin/',
            'data/dewey/levels.json'                   => 'data/',
            'public/installer/index.php'               => 'public/installer/',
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
        echo "A2. storage/plugins is itself a link to a shared directory\n";
        // -------------------------------------------------------------------
        $root = $mkRoot('a2');
        $shared = $tmpRoot . '/a2-shared-plugins';
        rename($root . '/storage/plugins', $shared);
        symlink($shared, $root . '/storage/plugins');
        $updater = $mkUpdater($root);
        $backup = (string) $call($updater, 'backupAppFiles');
        $applyUpdate($root);
        $call($updater, 'restoreAppFiles', [$backup]);
        $check(is_link($root . '/storage/plugins') && readlink($root . '/storage/plugins') === $shared, 'storage/plugins is still the link');
        $check(file_get_contents($shared . '/z39-server/plugin.json') === 'old bundled plugin', 'the shared directory is back to the old plugins');
        $check(!file_exists($shared . '/brand-new/plugin.json'), 'a bundled plugin the update added is gone from it');
        $check(file_get_contents($shared . '/my-own/plugin.json') === 'user plugin', 'a plugin the user installed is untouched');

        // -------------------------------------------------------------------
        echo "B. No room for the staged copy: the rollback restores in place\n";
        // -------------------------------------------------------------------
        $root = $mkRoot('b');
        $before = $tree($root);
        $updater = $mkUpdater($root);
        $backup = (string) $call($updater, 'backupAppFiles');
        $applyUpdate($root);

        // Every copy written NEXT TO a destination (".<dir>.rollback-*", also
        // the front controllers' staging file) fails, as on a disk with no
        // room for a second vendor/; overwriting the files in place works.
        $GLOBALS['pkFailCopyInto'] = '.rollback-';
        $thrown = null;
        try {
            $call($updater, 'restoreAppFiles', [$backup]);
        } catch (\Throwable $e) {
            $thrown = $e;
        } finally {
            $GLOBALS['pkFailCopyInto'] = null;
        }
        $after = $tree($root);
        $check($thrown === null, 'the rollback completes without error' . ($thrown === null ? '' : ' — ' . substr($thrown->getMessage(), 0, 120)));
        foreach ([
            'app/Support/A.php'          => 'app/',
            'vendor/autoload.php'        => 'vendor/',
            'public/assets/main.css'     => 'public/assets',
            'public/index.php'           => 'the front controller',
            'index.php'                  => 'the root index.php',
            'version.json'               => 'version.json',
        ] as $relative => $label) {
            $check(($after[$relative] ?? null) === $oldFiles[$relative], "{$label} is back to the old version");
        }
        $check($after === $before, 'the whole tree is byte-identical to the one before the update');
        $leftovers = array_filter(array_keys($after), static fn (string $p): bool => str_contains($p, '.rollback-') || str_contains($p, '.replaced-'));
        $check($leftovers === [], 'the partial staged copy was cleaned up');

        // B2. The disk is really full: even the in-place overwrite fails.
        $root = $mkRoot('b2');
        $updater = $mkUpdater($root);
        $backup = (string) $call($updater, 'backupAppFiles');
        $applyUpdate($root);
        $updated = $tree($root);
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
        $appBefore = array_keys(array_filter($updated, static fn (string $p): bool => str_starts_with($p, 'app/'), ARRAY_FILTER_USE_KEY));
        $appAfter = array_keys(array_filter($after, static fn (string $p): bool => str_starts_with($p, 'app/'), ARRAY_FILTER_USE_KEY));
        $check(array_diff($appBefore, $appAfter) === [], 'no file of app/ is missing (' . count($appAfter) . ' of ' . count($appBefore) . ')');
        $leftovers = array_filter(array_keys($after), static fn (string $p): bool => str_contains($p, '.rollback-') || str_contains($p, '.replaced-'));
        $check($leftovers === [], 'the partial copy was cleaned up');
        $check(is_dir($backup) && is_file($backup . '/app/Support/A.php'), 'the backup is still there for a manual restore');

        // A second attempt, with room on the disk, completes the rollback.
        $call($updater, 'restoreAppFiles', [$backup]);
        $final = $tree($root);
        $check(($final['app/Support/B.php'] ?? null) === 'old B' && ($final['public/index.php'] ?? null) === 'old front controller'
            && !isset($final['app/Support/NewInThisRelease.php']), 'a retry completes the rollback');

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

        // -------------------------------------------------------------------
        echo "D. A directory that cannot be renamed is restored in place\n";
        // -------------------------------------------------------------------
        $root = $mkRoot('d');
        $before = $tree($root);
        $updater = $mkUpdater($root);
        $backup = (string) $call($updater, 'backupAppFiles');
        $applyUpdate($root);
        $inode = fileinode($root . '/storage/plugins');
        $GLOBALS['pkFailRenameOf'] = ['/storage/plugins'];
        $thrown = null;
        try {
            $call($updater, 'restoreAppFiles', [$backup]);
        } catch (\Throwable $e) {
            $thrown = $e;
        } finally {
            $GLOBALS['pkFailRenameOf'] = [];
        }
        $after = $tree($root);
        $check($thrown === null, 'the rollback completes without error' . ($thrown === null ? '' : ' — ' . $thrown->getMessage()));
        $check(fileinode($root . '/storage/plugins') === $inode, 'storage/plugins is the same directory (never renamed away or recreated)');
        $check(($after['storage/plugins/z39-server/plugin.json'] ?? null) === 'old bundled plugin'
            && ($after['storage/plugins/z39-server/src/S.php'] ?? null) === 'old bundled plugin class', 'its files are the ones of the backup');
        $check(!isset($after['storage/plugins/brand-new/plugin.json']), 'a plugin the update added is removed from it');
        $check(($after['storage/plugins/my-own/plugin.json'] ?? null) === 'user plugin', 'the user plugin is still there');
        $check($after === $before, 'the whole tree is byte-identical to the one before the update');
        $leftovers = array_filter(array_keys($after), static fn (string $p): bool => str_contains($p, '.rollback-') || str_contains($p, '.replaced-'));
        $check($leftovers === [], 'no staging directory is left behind');

        // -------------------------------------------------------------------
        echo "E. One directory that really fails does not stop the rollback\n";
        // -------------------------------------------------------------------
        $root = $mkRoot('e');
        $updater = $mkUpdater($root);
        $backup = (string) $call($updater, 'backupAppFiles');
        $applyUpdate($root);
        $updated = $tree($root);
        // app/ is the FIRST directory of the list: everything else comes after it.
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
        $check($thrown !== null && str_contains($thrown->getMessage(), 'app'), 'one exception at the end names the directory that failed' . ($thrown === null ? '' : ' (' . substr($thrown->getMessage(), 0, 90) . ')'));
        foreach ([
            'config/settings.php'                    => 'config/ (the next directory)',
            'vendor/autoload.php'                    => 'vendor/',
            'cron/full-maintenance.php'              => 'cron/',
            'scripts/manual-upgrade.php'             => 'scripts/',
            'storage/plugins/z39-server/plugin.json' => 'storage/plugins',
            'public/index.php'                       => 'public/index.php',
            'index.php'                              => 'the root index.php',
            'version.json'                           => 'version.json',
        ] as $relative => $label) {
            $check(($after[$relative] ?? null) === $oldFiles[$relative], "{$label} is still restored");
        }
        $appBefore = array_keys(array_filter($updated, static fn (string $p): bool => str_starts_with($p, 'app/'), ARRAY_FILTER_USE_KEY));
        $appAfter = array_keys(array_filter($after, static fn (string $p): bool => str_starts_with($p, 'app/'), ARRAY_FILTER_USE_KEY));
        $check($appBefore !== [] && array_diff($appBefore, $appAfter) === [], 'the directory that failed has lost no file (' . count($appAfter) . ' of ' . count($appBefore) . ')');

        // Two failures: both are reported, in one exception.
        $root = $mkRoot('e2');
        $updater = $mkUpdater($root);
        $backup = (string) $call($updater, 'backupAppFiles');
        $applyUpdate($root);
        $GLOBALS['pkFailCopyOf'] = ['/Support/B.php', '/public/index.php'];
        $thrown = null;
        try {
            $call($updater, 'restoreAppFiles', [$backup]);
        } catch (\Throwable $e) {
            $thrown = $e;
        } finally {
            $GLOBALS['pkFailCopyOf'] = null;
            $GLOBALS['pkFailRenameOf'] = [];
        }
        $after = $tree($root);
        $check($thrown !== null && str_contains($thrown->getMessage(), 'app') && str_contains($thrown->getMessage(), 'public/index.php'), 'two failures are listed in the same exception');
        $check(($after['index.php'] ?? null) === 'old root index' && ($after['version.json'] ?? null) === $oldFiles['version.json'], 'and what follows them is restored all the same');

        // A front controller that cannot be renamed over is overwritten instead.
        $root = $mkRoot('e3');
        $updater = $mkUpdater($root);
        $backup = (string) $call($updater, 'backupAppFiles');
        $applyUpdate($root);
        $GLOBALS['pkFailRenameOf'] = ['/public/index.php'];
        $thrown = null;
        try {
            $call($updater, 'restoreAppFiles', [$backup]);
        } catch (\Throwable $e) {
            $thrown = $e;
        } finally {
            $GLOBALS['pkFailRenameOf'] = [];
        }
        $after = $tree($root);
        $check($thrown === null && ($after['public/index.php'] ?? null) === 'old front controller', 'a front controller that cannot be renamed over is still restored');

        // -------------------------------------------------------------------
        echo "F. \"..\" inside a file name is not a path traversal\n";
        // -------------------------------------------------------------------
        $root = $mkRoot('f');
        $write($root, [
            'storage/plugins/x/data/a..b.json' => 'old plugin data',
            'scripts/notes..old.txt'           => 'old note',
        ]);
        $before = $tree($root);
        $updater = $mkUpdater($root);
        $thrown = null;
        $backup = '';
        try {
            $backup = (string) $call($updater, 'backupAppFiles');
        } catch (\Throwable $e) {
            $thrown = $e;
        }
        $check($thrown === null && is_file($backup . '/storage/plugins/x/data/a..b.json'), 'the backup accepts a..b.json' . ($thrown === null ? '' : ' — ' . $thrown->getMessage()));
        if ($thrown === null) {
            $applyUpdate($root);
            $write($root, ['storage/plugins/x/data/a..b.json' => 'NEW plugin data']);
            $thrown = null;
            try {
                $call($updater, 'restoreAppFiles', [$backup]);
            } catch (\Throwable $e) {
                $thrown = $e;
            }
            $after = $tree($root);
            $check($thrown === null && ($after['storage/plugins/x/data/a..b.json'] ?? null) === 'old plugin data', 'and the rollback brings it back');
            $check($after === $before, 'the whole tree is byte-identical to the one before the update');
        }
        // A directory walk never yields a ".." segment, so the predicate the
        // copy and ZIP checks share is asked directly (declared: no other way).
        $isTraversal = $ref->hasMethod('hasTraversalSegment') ? $ref->getMethod('hasTraversalSegment') : null;
        $ask = static fn (string $path): ?bool => $isTraversal === null ? null : (bool) $isTraversal->invoke(null, $path);
        $check($ask('../public/index.php') === true && $ask('app/../../etc/passwd') === true && $ask('app\\..\\x.php') === true && $ask('..') === true, 'a real ".." segment is still refused (also with backslashes)');
        $check($ask('data/a..b.json') === false && $ask('notes..old.txt') === false && $ask('v1...final/x') === false, 'names that merely contain dots are accepted');

        // -------------------------------------------------------------------
        echo "G. Symbolic links in a restored directory survive the rollback\n";
        // -------------------------------------------------------------------
        foreach (['swapped by rename' => [], 'restored in place' => ['/storage/plugins']] as $how => $refuseRename) {
            $root = $mkRoot('g' . count($refuseRename));
            // A plugin kept outside the installation and linked in, and a
            // linked file inside a bundled plugin.
            $external = $tmpRoot . '/external-' . count($refuseRename);
            $write($external, ['linked-plugin/plugin.json' => 'external plugin']);
            symlink($external . '/linked-plugin', $root . '/storage/plugins/linked-plugin');
            symlink($external . '/linked-plugin/plugin.json', $root . '/storage/plugins/z39-server/extra.json');
            $updater = $mkUpdater($root);
            $backup = (string) $call($updater, 'backupAppFiles');
            $applyUpdate($root);
            $GLOBALS['pkFailRenameOf'] = $refuseRename;
            $thrown = null;
            try {
                $call($updater, 'restoreAppFiles', [$backup]);
            } catch (\Throwable $e) {
                $thrown = $e;
            } finally {
                $GLOBALS['pkFailRenameOf'] = [];
            }
            $link = $root . '/storage/plugins/linked-plugin';
            $fileLink = $root . '/storage/plugins/z39-server/extra.json';
            $check($thrown === null, "{$how}: the rollback completes" . ($thrown === null ? '' : ' — ' . $thrown->getMessage()));
            $check(is_link($link) && readlink($link) === $external . '/linked-plugin', "{$how}: the linked plugin directory is still a link to the same place");
            $check(is_link($fileLink) && readlink($fileLink) === $external . '/linked-plugin/plugin.json', "{$how}: a linked file inside a restored plugin is still there");
            $check(@file_get_contents($external . '/linked-plugin/plugin.json') === 'external plugin', "{$how}: what the link points to is untouched");
            $check(@file_get_contents($root . '/storage/plugins/z39-server/plugin.json') === 'old bundled plugin', "{$how}: the directory itself is back to the old version");
        }

        // -------------------------------------------------------------------
        echo "H. Unrenameable directory, room for one copy: staging goes first\n";
        // -------------------------------------------------------------------
        $root = $mkRoot('h');
        $before = $tree($root);
        $updater = $mkUpdater($root);
        $backup = (string) $call($updater, 'backupAppFiles');
        $applyUpdate($root);
        // The update deleted a file the old version had: restoring it needs
        // room, which the staged copy is still taking if it is removed late.
        unlink($root . '/storage/plugins/z39-server/src/S.php');
        $GLOBALS['pkFailRenameOf'] = ['/storage/plugins'];
        $GLOBALS['pkDiskFullWhileStagedIn'] = $root . '/storage';
        $GLOBALS['pkInPlaceCopiesWithStaging'] = 0;
        $thrown = null;
        try {
            $call($updater, 'restoreAppFiles', [$backup]);
        } catch (\Throwable $e) {
            $thrown = $e;
        } finally {
            $GLOBALS['pkFailRenameOf'] = [];
            $GLOBALS['pkDiskFullWhileStagedIn'] = null;
        }
        $after = $tree($root);
        $check($GLOBALS['pkInPlaceCopiesWithStaging'] === 0, 'no file is written in place while the staged copy still exists (' . $GLOBALS['pkInPlaceCopiesWithStaging'] . ' did)');
        $check($thrown === null, 'the rollback completes without error' . ($thrown === null ? '' : ' — ' . substr($thrown->getMessage(), 0, 160)));
        $check(($after['storage/plugins/z39-server/src/S.php'] ?? null) === 'old bundled plugin class', 'the file the update deleted is back');
        $check($after === $before, 'the whole tree is byte-identical to the one before the update');
        $leftovers = array_filter(array_keys($after), static fn (string $p): bool => str_contains($p, '.rollback-') || str_contains($p, '.replaced-'));
        $check($leftovers === [], 'no staging directory is left behind');
    } finally {
        $GLOBALS['pkFailCopyOf'] = null;
        $GLOBALS['pkFailCopyInto'] = null;
        $GLOBALS['pkFailRenameOf'] = [];
        $GLOBALS['pkDiskFullWhileStagedIn'] = null;
        if (is_dir($tmpRoot)) {
            $rm($tmpRoot);
        }
    }

    echo "\n$passed passed, $failed failed\n";
    exit($failed === 0 ? 0 : 1);
}
