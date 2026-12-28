<?php
/**
 * Pinakes Manual Upgrade Script
 *
 * Standalone script to upgrade from v0.4.7.2 (or any older version) to v0.4.9.2+
 * Upload this file to the scripts/ directory of your Pinakes installation.
 *
 * Usage:
 *   1. Upload this file to your server's scripts/ directory (same installation that contains .env)
 *   2. Open https://yoursite.com/scripts/manual-upgrade.php in your browser
 *   3. Enter the access password, upload the release ZIP, and click Upgrade
 *   4. DELETE this file after upgrading
 *
 * Safety:
 *   - Creates a full DB backup before any changes
 *   - Preserves .env, uploads, covers and third-party plugins.
 *   - All migrations are idempotent (safe to run multiple times)
 */

// ============================================================
// CONFIGURATION — change the password before uploading!
// ============================================================
define('UPGRADE_PASSWORD', 'pinakes2026');
define('UPGRADE_PASSWORD_MIN_LENGTH', 10);

/** False for the shipped default, an empty value or one shorter than the minimum. */
function upgradePasswordConfigured(string $password): bool
{
    return !hash_equals('pinakes2026', $password)
        && strlen(trim($password)) >= UPGRADE_PASSWORD_MIN_LENGTH;
}

define('MAX_ZIP_SIZE', 512 * 1024 * 1024); // 512 MB (aligned with scripts/.user.ini)
// Coarse floor for an upgrade. One value, used by BOTH the disk_free_space()
// gate and the write probe that backs it: a probe smaller than the declared
// floor lets a quota between the two pass the check and fail on the first
// real write.
define('MIN_UPGRADE_FREE_BYTES', 200 * 1024 * 1024);

// ============================================================
// BOOTSTRAP
// ============================================================
error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');
ini_set('max_execution_time', '600');
ini_set('memory_limit', '512M');
// Note: upload_max_filesize and post_max_size are PHP_INI_PERDIR — set via scripts/.user.ini (512M)

// Auto-detect root: if script is in scripts/, use parent; if at root level, use __DIR__
if (is_file(dirname(__DIR__) . '/.env') || is_file(dirname(__DIR__) . '/version.json')) {
    $rootPath = dirname(__DIR__);
} elseif (is_file(__DIR__ . '/.env') || is_file(__DIR__ . '/version.json')) {
    $rootPath = __DIR__;
} else {
    die('<h2>Errore: impossibile trovare la directory di installazione Pinakes.</h2>'
        . '<p>Posiziona questo script nella cartella <code>scripts/</code> della tua installazione Pinakes.</p>');
}

session_start();

// ============================================================
// CLI MODE — run the upgrade from the shell AS THE FILE OWNER.
//
// When the web-server PHP user cannot write somewhere in the tree
// (e.g. it cannot create new directories under public/assets — issue
// #205), the web updater and this page hit the same permission wall.
// Running from the CLI executes as whoever owns the files, so the
// wall does not exist:
//
//     php scripts/manual-upgrade.php /path/to/pinakes-vX.Y.Z.zip
//
// Same flow as the web mode (DB backup -> extract -> copy -> guarded
// idempotent migrations); auth/CSRF are meaningless with shell access
// and are satisfied synthetically below.
// ============================================================
// Set by --assume-space-checked (CLI) or the matching checkbox (web): the
// operator has measured the free space by hand on a host where PHP cannot.
$upgradeAssumeSpace = false;
if (PHP_SAPI === 'cli') {
    $cliArgs = array_slice($argv, 1);
    $flagAt = array_search('--assume-space-checked', $cliArgs, true);
    if ($flagAt !== false) {
        $upgradeAssumeSpace = true;
        array_splice($cliArgs, (int) $flagAt, 1);
    }
    $zipArg = $cliArgs[0] ?? '';
    if ($zipArg === '--count-sql-statements') {
        $sqlFile = $cliArgs[1] ?? '';
        if ($sqlFile === '' || !is_file($sqlFile)) {
            fwrite(STDERR, "ERROR: SQL file not found: {$sqlFile}\n");
            exit(1);
        }
        $sql = file_get_contents($sqlFile);
        if ($sql === false) {
            fwrite(STDERR, "ERROR: cannot read SQL file: {$sqlFile}\n");
            exit(1);
        }
        fwrite(STDOUT, (string) count(splitSqlStatements($sql)) . "\n");
        exit(0);
    }
    if ($zipArg === '' || in_array($zipArg, ['-h', '--help'], true)) {
        fwrite(STDOUT, "Usage: php scripts/manual-upgrade.php [--assume-space-checked] /path/to/pinakes-vX.Y.Z.zip\n"
            . "       php scripts/manual-upgrade.php --count-sql-statements /path/to/migration.sql\n"
            . "  --assume-space-checked  continue when PHP cannot measure the free space on this host\n"
            . "                          (you have checked it yourself); a full disk still stops the upgrade\n");
        exit($zipArg === '' ? 1 : 0);
    }
    $zipReal = realpath($zipArg);
    if ($zipReal === false || !is_file($zipReal)) {
        fwrite(STDERR, "ERROR: ZIP not found: {$zipArg}\n");
        exit(1);
    }
    if (!str_ends_with(strtolower($zipReal), '.zip')) {
        fwrite(STDERR, "ERROR: the file must be a .zip release package\n");
        exit(1);
    }
    $cliToken = bin2hex(random_bytes(16));
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SESSION['upgrade_auth'] = true;
    $_SESSION['upgrade_csrf'] = $cliToken;
    $_POST['csrf_token'] = $cliToken;
    $_FILES['zipfile'] = [
        'name' => basename($zipReal),
        'tmp_name' => $zipReal, // only ever opened by ZipArchive, never moved/unlinked
        'error' => UPLOAD_ERR_OK,
        'size' => (int) filesize($zipReal),
    ];
}

// ============================================================
// HELPERS
// ============================================================

function loadEnv(string $path): array
{
    $vars = [];
    if (!is_file($path)) {
        return $vars;
    }
    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        return $vars;
    }
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#') {
            continue;
        }
        $pos = strpos($line, '=');
        if ($pos === false) {
            continue;
        }
        $key = trim(substr($line, 0, $pos));
        $value = trim(substr($line, $pos + 1));
        // Remove quotes and unescape
        $isDoubleQuoted = str_starts_with($value, '"') && str_ends_with($value, '"');
        $isSingleQuoted = str_starts_with($value, "'") && str_ends_with($value, "'");
        if ($isDoubleQuoted || $isSingleQuoted) {
            $value = substr($value, 1, -1);
            if ($isDoubleQuoted) {
                $value = preg_replace('/\\\\(["$\\\\])/', '$1', $value) ?? $value;
            }
        }
        $vars[$key] = $value;
    }
    return $vars;
}

function getDb(array $env): mysqli
{
    $host = $env['DB_HOST'] ?? 'localhost';
    $user = $env['DB_USER'] ?? '';
    $pass = $env['DB_PASS'] ?? '';
    $name = $env['DB_NAME'] ?? '';
    $port = (int) ($env['DB_PORT'] ?? 3306);
    $socket = $env['DB_SOCKET'] ?? null;

    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

    if (!empty($socket)) {
        $db = new mysqli($host, $user, $pass, $name, $port, $socket);
    } else {
        $db = new mysqli($host, $user, $pass, $name, $port);
    }

    $db->set_charset('utf8mb4');
    return $db;
}

function h(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
}

function formatBytes(float $bytes): string
{
    $units = ['B', 'KB', 'MB', 'GB'];
    $i = 0;
    while ($bytes >= 1024 && $i < count($units) - 1) {
        $bytes /= 1024;
        $i++;
    }
    return round($bytes, 2) . ' ' . $units[$i];
}

/**
 * Prove that $bytes can really be written by THIS account under storage/tmp.
 *
 * disk_free_space() sees the FILESYSTEM: on a cPanel account it happily reports
 * tens of gigabytes free while the account's own quota is exhausted, which is
 * how a healthy release came to look corrupt (issue #422). Only a real
 * allocation answers the question, so this writes real bytes — a sparse hole
 * consumes no quota, and the quota is precisely what is being measured.
 *
 * Bounded by construction: a request the filesystem provably cannot hold is
 * refused without writing anything, and above 16 MB the range is allocated by
 * touching one byte per 1 KiB block instead of streaming every byte (the same
 * blocks are charged, at a thousandth of the I/O). If free space is unreadable,
 * a large request returns unknown without allocating: neither an unbounded write
 * nor a successful 16 MB sample can safely establish the requested capacity.
 *
 * Deliberately duplicated from app/Support/Updater.php: this script must keep
 * working with no autoloader and no application classes, because it is the tool
 * used when the application itself will not boot.
 *
 * @return string '' when the space is there, 'nospace' when the write ran out
 *                of room, 'unavailable' when the probe could not be created,
 *                'unknown' when a large request cannot be bounded
 */
function probeWriteBytes(string $rootPath, int $bytes, ?string $directory = null): string
{
    if ($bytes <= 0) {
        return '';
    }
    $denseLimit = 16 * 1024 * 1024;
    $stride = 1024;

    $dir = $directory ?? rtrim(str_replace('\\', '/', $rootPath), '/') . '/storage/tmp';
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        return 'unavailable';
    }

    $free = function_exists('disk_free_space') ? @disk_free_space($dir) : false;
    if (is_float($free) && $free < $bytes) {
        return 'nospace';
    }
    $strided = $bytes > $denseLimit;
    if ($strided && !is_float($free)) {
        return 'unknown';
    }

    $probe = $dir . '/.upgrade_probe_' . bin2hex(random_bytes(4));
    $handle = @fopen($probe, 'wb');
    if ($handle === false) {
        return 'unavailable';
    }
    $ok = true;
    try {
        if ($strided) {
            for ($offset = 0; $offset < $bytes; $offset += $stride) {
                if (@fseek($handle, $offset, SEEK_SET) !== 0) {
                    $ok = false;
                    break;
                }
                $result = @fwrite($handle, '0');
                if ($result === false || $result === 0) {
                    $ok = false;
                    break;
                }
            }
        } else {
            $chunk = str_repeat('0', 1024 * 1024);
            $written = 0;
            while ($written < $bytes) {
                $slice = $bytes - $written >= strlen($chunk) ? $chunk : substr($chunk, 0, $bytes - $written);
                $result = @fwrite($handle, $slice);
                if ($result === false || $result === 0) {
                    $ok = false;
                    break;
                }
                $written += $result;
            }
        }
        if ($ok && !@fflush($handle)) {
            $ok = false;
        }
    } catch (Throwable $e) {
        $ok = false;
    } finally {
        @fclose($handle);
        @unlink($probe);
    }
    return $ok ? '' : 'nospace';
}

/**
 * Verify simultaneous writes on each destination filesystem. No application
 * bootstrap is required: this script also repairs installations that cannot boot.
 * @param array<string, int> $requirements
 */
function verifyUpgradeSpace(string $rootPath, array $requirements): void
{
    $volumes = [];
    foreach ($requirements as $path => $bytes) {
        $dir = $path;
        while (!is_dir($dir) && !file_exists($dir) && dirname($dir) !== $dir) {
            $dir = dirname($dir);
        }
        $stat = @stat($dir);
        if (!is_dir($dir) || !is_writable($dir) || $stat === false) {
            throw new RuntimeException('Directory di aggiornamento non scrivibile: ' . $path);
        }
        $key = (string) $stat['dev'];
        if (!isset($volumes[$key])) {
            $volumes[$key] = ['path' => $dir, 'bytes' => 0];
        }
        $volumes[$key]['bytes'] += max(4096, $bytes);
    }
    foreach ($volumes as $volume) {
        $dir = $volume['path'];
        $required = $volume['bytes'];
        $verdict = probeWriteBytes($rootPath, $required, $dir);
        if ($verdict === 'unknown' && !empty($GLOBALS['upgradeAssumeSpace'])) {
            // Only "cannot be measured" is waived. A bounded dense write still
            // proves the account can write right now, so a full disk or an
            // exhausted quota stops here instead of halfway through the dump.
            $verdict = probeWriteBytes($rootPath, 16 * 1024 * 1024, $dir);
            if ($verdict === '') {
                if (isset($GLOBALS['log']) && is_array($GLOBALS['log'])) {
                    $GLOBALS['log'][] = '[ATTENZIONE] Spazio in ' . $dir . ' non misurabile da PHP: si prosegue perché è stato dichiarato verificato a mano (richiesti ' . formatBytes($required) . ').';
                }
                continue;
            }
        }
        if ($verdict !== '') {
            $reason = match ($verdict) {
                'nospace' => "spazio su disco o quota dell'account insufficienti",
                'unknown' => 'spazio disponibile non verificabile: controlla la configurazione del filesystem',
                default => 'directory non scrivibile',
            };
            throw new RuntimeException('Preflight fallito in ' . $dir . ': ' . $reason
                . ' (richiesti ' . formatBytes($required) . ').');
        }
    }
}

/**
 * Space needed for the actual copy destinations.
 *
 * The same walk refuses a destination that is a symbolic link, before anything
 * is written: copyTree() refuses it too, but by then part of the live tree has
 * already been overwritten, and this script has no file rollback.
 *
 * @return array<string, int>
 */
function upgradeCopyRequirements(string $source, string $dest, array $preserve): array
{
    $requirements = [$dest => 4096];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($iterator as $item) {
        if ($item->isLink()) {
            continue;
        }
        $relative = substr($item->getPathname(), strlen($source) + 1);
        foreach ($preserve as $skip) {
            if ($relative === $skip || str_starts_with($relative, $skip . '/')) {
                continue 2;
            }
        }
        $target = $dest . '/' . $relative;
        if (is_link($target)) {
            throw new RuntimeException('Percorso destinazione simbolico non consentito: ' . $target);
        }
        $dir = $item->isDir() ? $target : dirname($target);
        $bytes = $item->isDir() ? 4096 : max(4096, (int) ceil($item->getSize() / 4096) * 4096);
        $requirements[$dir] = ($requirements[$dir] ?? 0) + $bytes;
    }
    return $requirements;
}

/**
 * Plugin paths the standalone upgrade must leave alone.
 *
 * The bundled plugins are part of the release and are copied with it; every
 * other entry of the package's plugin directory is skipped, and a plugin that
 * exists only in the installation is never touched by a copy. The whole
 * directory is preserved, as before, when the package does not say which
 * plugins are bundled, or when the installed directory is a symbolic link.
 * A single bundled plugin whose installed directory is a symbolic link is
 * preserved the same way: the copy never writes through a link, and refusing
 * the whole upgrade for it would close a route that worked while the whole
 * directory was preserved. Both link cases are written to the upgrade log.
 *
 * @return list<string>
 */
function upgradePreservedPluginPaths(string $source, string $dest = ''): array
{
    $plugins = 'storage/plugins';
    if ($dest !== '' && is_link($dest . '/' . $plugins)) {
        if (isset($GLOBALS['log']) && is_array($GLOBALS['log'])) {
            $GLOBALS['log'][] = '[ATTENZIONE] ' . $plugins . ' è un collegamento simbolico: i plugin inclusi nel pacchetto non vengono aggiornati. Copiali a mano dal pacchetto.';
        }
        return [$plugins];
    }
    $manifest = $source . '/app/Support/BundledPlugins.php';
    // This script also runs on older installations. Read the package's slug
    // list as data, without loading or executing PHP from the uploaded ZIP.
    $content = is_file($manifest) ? @file_get_contents($manifest) : false;
    if (!is_string($content) || preg_match('/public\s+const\s+LIST\s*=\s*\[(.*?)\]\s*;/s', $content, $list) !== 1
        || !preg_match_all("/'([a-z0-9][a-z0-9-]*)'/", $list[1], $bundled)) {
        return [$plugins];
    }
    $entries = is_dir($source . '/' . $plugins) ? scandir($source . '/' . $plugins) : false;
    if ($entries === false || array_intersect($entries, $bundled[1]) === []) {
        return [$plugins];
    }

    $preserved = array_values(array_diff($entries, ['.', '..', ...$bundled[1]]));
    if ($dest !== '') {
        foreach (array_intersect($entries, $bundled[1]) as $entry) {
            if (!is_link($dest . '/' . $plugins . '/' . $entry)) {
                continue;
            }
            $preserved[] = $entry;
            if (isset($GLOBALS['log']) && is_array($GLOBALS['log'])) {
                $GLOBALS['log'][] = '[ATTENZIONE] ' . $plugins . '/' . $entry . ' è un collegamento simbolico: questo plugin incluso nel pacchetto non viene aggiornato. Copialo a mano dal pacchetto.';
            }
        }
    }

    return array_map(
        static fn(string $entry): string => $plugins . '/' . $entry,
        $preserved
    );
}

/**
 * Why a write to this path failed, in words an operator can act on.
 *
 * Cheapest and most specific first, with error_get_last() captured before this
 * function performs any I/O of its own — it is process-global, so a diagnosis
 * that writes first ends up reporting its own error. Same wording as the
 * in-app updater, hardcoded in Italian like the rest of this script.
 */
function describeWriteFailure(string $rootPath, string $targetPath): string
{
    $last = error_get_last();
    $dir = dirname($targetPath);

    if (is_file($targetPath) && !is_writable($targetPath)) {
        return 'il file di destinazione esiste e non è scrivibile';
    }
    if (!is_dir($dir)) {
        return 'la directory di destinazione non esiste';
    }
    if (!is_writable($dir)) {
        return 'la directory di destinazione non è scrivibile';
    }
    if (probeWriteBytes($rootPath, 1024 * 1024, $dir) === 'nospace') {
        return 'spazio su disco o quota dell\'account esauriti';
    }

    $message = $last === null ? '' : trim($last['message']);
    return $message !== '' ? $message : 'causa sconosciuta';
}

function deleteDirectory(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $items = scandir($dir);
    if ($items === false) {
        return;
    }
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $dir . '/' . $item;
        if (is_link($path)) {
            @unlink($path);
            continue;
        }
        if (is_dir($path)) {
            deleteDirectory($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

/**
 * Split SQL into statements respecting quoted strings.
 * @return array<string>
 */
function splitSqlStatements(string $sql): array
{
    $statements = [];
    $current = '';
    $inSingle = false;
    $inDouble = false;
    $inBacktick = false;
    $length = strlen($sql);

    for ($i = 0; $i < $length; $i++) {
        $char = $sql[$i];

        // SQL comments may legally contain apostrophes, quotes and semicolons.
        // Copy them verbatim without letting their contents alter quote state
        // or terminate a statement. This is load-bearing for the standalone
        // manual upgrade path, which splits before stripping leading comments.
        if (!$inSingle && !$inDouble && !$inBacktick) {
            $isDashComment = $char === '-' && $i + 1 < $length && $sql[$i + 1] === '-'
                && ($i + 2 >= $length || ctype_space($sql[$i + 2]));
            if ($isDashComment || $char === '#') {
                while ($i < $length && $sql[$i] !== "\n") {
                    $current .= $sql[$i];
                    $i++;
                }
                if ($i < $length) {
                    $current .= "\n";
                }
                continue;
            }
            if ($char === '/' && $i + 1 < $length && $sql[$i + 1] === '*') {
                $current .= '/*';
                $i += 2;
                while ($i < $length) {
                    if ($sql[$i] === '*' && $i + 1 < $length && $sql[$i + 1] === '/') {
                        $current .= '*/';
                        $i++;
                        break;
                    }
                    $current .= $sql[$i];
                    $i++;
                }
                continue;
            }
        }

        // Handle backslash escapes inside quoted strings
        if (($inSingle || $inDouble) && $char === '\\' && $i + 1 < $length) {
            $current .= $char . $sql[$i + 1];
            $i++;
            continue;
        }

        // Single-quoted string
        if (!$inDouble && !$inBacktick && $char === "'") {
            if ($inSingle && $i + 1 < $length && $sql[$i + 1] === "'") {
                $current .= "''";
                $i++;
                continue;
            }
            $inSingle = !$inSingle;
            $current .= $char;
            continue;
        }

        // Double-quoted string
        if (!$inSingle && !$inBacktick && $char === '"') {
            $inDouble = !$inDouble;
            $current .= $char;
            continue;
        }

        // Backtick-quoted identifier
        if (!$inSingle && !$inDouble && $char === '`') {
            $inBacktick = !$inBacktick;
            $current .= $char;
            continue;
        }

        // Statement delimiter
        if ($char === ';' && !$inSingle && !$inDouble && !$inBacktick) {
            $trimmed = trim($current);
            if ($trimmed !== '') {
                $statements[] = $trimmed;
            }
            $current = '';
            continue;
        }
        $current .= $char;
    }
    $trimmed = trim($current);
    if ($trimmed !== '') {
        $statements[] = $trimmed;
    }
    return $statements;
}

/**
 * Recursively copy $src to $dst, skipping relative paths listed in $skip
 * $skip paths are relative to $rootDst (the top-level destination)
 */
function copyTree(string $src, string $dst, string $rootDst, array $skipRelative): int
{
    $count = 0;
    if (!is_dir($src)) {
        return $count;
    }
    if (!is_dir($dst)) {
        mkdir($dst, 0755, true);
    }
    $items = scandir($src);
    if ($items === false) {
        return $count;
    }
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $srcPath = $src . '/' . $item;
        $dstPath = $dst . '/' . $item;

        // Compute relative path from rootDst
        $relPath = substr($dstPath, strlen($rootDst) + 1);

        // Check if this path is in the skip list
        $shouldSkip = false;
        foreach ($skipRelative as $sp) {
            if ($relPath === $sp || str_starts_with($relPath, $sp . '/')) {
                $shouldSkip = true;
                break;
            }
        }
        if ($shouldSkip) {
            continue;
        }

        if (is_link($srcPath)) {
            throw new RuntimeException('Elemento simbolico non consentito nel pacchetto: ' . $srcPath);
        }
        if (is_link($dstPath)) {
            throw new RuntimeException('Percorso destinazione simbolico non consentito: ' . $dstPath);
        }

        if (is_dir($srcPath)) {
            $count += copyTree($srcPath, $dstPath, $rootDst, $skipRelative);
        } else {
            $dstDir = dirname($dstPath);
            if (is_link($dstDir)) {
                throw new RuntimeException('Percorso destinazione simbolico non consentito: ' . $dstPath);
            }
            if (!is_dir($dstDir) && !@mkdir($dstDir, 0755, true) && !is_dir($dstDir)) {
                throw new RuntimeException(
                    'Impossibile creare directory destinazione: ' . $dstDir
                    . ' — ' . describeWriteFailure($rootDst, $dstDir)
                );
            }
            $rootReal = realpath($rootDst);
            $dstDirReal = realpath($dstDir);
            if (
                $rootReal === false
                || $dstDirReal === false
                || !str_starts_with($dstDirReal . '/', rtrim($rootReal, '/') . '/')
            ) {
                throw new RuntimeException('Percorso destinazione non valido: ' . $dstPath);
            }
            // The file name alone is misleading: the loop stops at whatever
            // entry it had reached when the real problem (an exhausted quota, a
            // read-only target) occurred — that is how a healthy release came to
            // look corrupt. Say why, and here it matters more than in the app:
            // this script overwrites the live tree with no file rollback.
            if (!@copy($srcPath, $dstPath)) {
                throw new RuntimeException(
                    'Copia file fallita: ' . $srcPath . ' -> ' . $dstPath
                    . ' — ' . describeWriteFailure($rootDst, $dstPath)
                );
            }
            $count++;
        }
    }
    return $count;
}

// ============================================================
// MIGRATION ERRORS
//
// Same rule as Updater::isIgnorableMigrationError() (duplicated: this script
// runs the migrations before the new autoloader is usable). An error is
// skipped when the schema already is what the statement wanted; a missing
// table (1146) only for a statement that DROPS something, never for an
// UPDATE / INSERT / ALTER ... ADD that did not do its work.
// 1062 (duplicate entry) is accepted here as it always was on this path.
// ============================================================

function migrationErrorIsIgnorable(int $errno, string $statement): bool
{
    if (in_array($errno, [1060, 1061, 1062, 1050, 1068, 1091, 1022, 1826], true)) {
        return true;
    }
    if ($errno !== 1146) {
        return false;
    }
    $sql = (string) preg_replace('~^(\s+|--[^\n]*\n|/\*.*?\*/)+~s', '', $statement);
    if (preg_match('/^DROP\s/i', $sql) === 1) {
        return true;
    }
    if (preg_match('/^ALTER\s+(?:IGNORE\s+)?TABLE\s+[`\w.]+\s+(.*)$/is', $sql, $m) === 1) {
        foreach (explode(',', rtrim(trim($m[1]), ';')) as $clause) {
            if (preg_match('/^DROP\s/i', trim($clause)) !== 1) {
                return false;
            }
        }
        return true;
    }
    return false;
}

// ============================================================
// POST-UPGRADE SETTINGS BACKFILLS
//
// The settings repairs the admin updater runs after its migrations
// (Updater::runSettingsBackfills(): one list for both paths, so they cannot
// drift). Called after the new release's files are in place, so the class is
// the new one. A package that predates the list has nothing to run. Never
// fatal, like in the admin updater: the migrations are already committed and
// each repair leaves the installation working; the next upgrade retries.
// ============================================================

/**
 * @param array<string, string> $env the installation's .env, as loadEnv() read it
 * @return list<string> log lines, one per backfill
 */
function runSettingsBackfillsAfterUpgrade(\mysqli $db, string $rootPath, array $env): array
{
    $autoload = $rootPath . '/vendor/autoload.php';
    if (!is_file($autoload)) {
        return ['[WARN] Autoloader non trovato: riparazioni delle impostazioni rinviate'];
    }
    require_once $autoload;
    if (!method_exists(\App\Support\Updater::class, 'runSettingsBackfills')) {
        return [];
    }
    // The repairs encrypt with the application key. This script reads .env
    // into an array and never into the environment, so hand the key over the
    // way the application's immutable Dotenv does: a value the process
    // environment already has wins, .env fills in only what is missing. A
    // variable the environment defines EMPTY counts as defined (Dotenv keeps
    // it): SettingsEncryption then moves on to APP_KEY, as the application does.
    foreach (['PLUGIN_ENCRYPTION_KEY', 'APP_KEY'] as $keyName) {
        $inProcess = array_key_exists($keyName, $_ENV) || getenv($keyName) !== false;
        if (!$inProcess && (string) ($env[$keyName] ?? '') !== '') {
            $_ENV[$keyName] = (string) $env[$keyName];
        }
    }
    if (class_exists(\App\Support\SettingsEncryption::class)) {
        \App\Support\SettingsEncryption::resetKeyCache();
    }
    $lines = [];
    foreach (\App\Support\Updater::runSettingsBackfills($db) as $label => $problem) {
        $lines[] = $problem === ''
            ? '[OK] ' . $label . ' completato'
            : '[WARN] ' . $label . ' rinviato al prossimo aggiornamento: ' . $problem;
    }
    return $lines;
}

// ============================================================
// LOGIN THROTTLE STATE
//
// Kept inside the installation (storage/cache/upgrade-auth, private to the PHP
// user), never in the host-shared temp dir: there the file name was predictable
// (a hash of the client address), so a co-tenant could pre-create it to lock the
// operator out, delete it to reset the counter, or plant a symlink that the next
// write followed to any file this account can write. Same class of problem as
// App\Support\RateLimiter, fixed the same way. Self-contained: this script runs
// before, and without, the application.
// ============================================================
// BEGIN upgrade-auth-throttle
/**
 * The user this PHP process runs as, or null when it cannot be told. Without
 * the posix extension (not among the documented requirements) it is read from
 * the owner of a file this process creates: first inside the install
 * (storage/cache, then storage), which open_basedir always allows, and only
 * then in the system temp dir.
 */
function upgradeEffectiveUid(?string $rootPath = null): ?int
{
    if (function_exists('posix_geteuid')) {
        return posix_geteuid();
    }
    $dirs = [];
    if ($rootPath !== null) {
        $base = rtrim(str_replace('\\', '/', $rootPath), '/');
        $dirs[] = $base . '/storage/cache';
        $dirs[] = $base . '/storage';
    }
    $dirs[] = sys_get_temp_dir();
    return upgradeProbeFileOwner($dirs);
}

/**
 * Owner of a file created in the first of $dirs that accepts one (the file is
 * removed again), or null when none does. Exclusive create: never a planted
 * file or link.
 *
 * @param list<string> $dirs
 */
function upgradeProbeFileOwner(array $dirs): ?int
{
    foreach ($dirs as $dir) {
        if (!is_dir($dir) || is_link($dir)) {
            continue;
        }
        $probe = $dir . '/.pinakes_uid_' . bin2hex(random_bytes(8));
        $handle = @fopen($probe, 'x');
        if ($handle === false) {
            continue;
        }
        $stat = @fstat($handle);
        fclose($handle);
        @unlink($probe);
        if ($stat !== false) {
            return (int) $stat['uid'];
        }
    }
    return null;
}

/**
 * The throttle state directory, or null when it cannot be trusted. $problem
 * says why: 'foreign_owner' when the directory exists but belongs to another
 * user (typically created by a run as root), 'unavailable' otherwise. $euid is
 * the user the directory must belong to; it defaults to the PHP process user.
 */
function upgradeAuthStateDir(string $rootPath, ?string &$problem = null, ?int $euid = null): ?string
{
    $problem = null;
    $dir = upgradeAuthStateDirPath($rootPath);
    $euid ??= upgradeEffectiveUid($rootPath);
    if ($euid === null) {
        // Ownership cannot be checked, so the directory cannot be trusted:
        // another account could own it and reset the counter.
        $problem = 'uid_unknown';
        return null;
    }
    if (!is_dir($dir) && !is_link($dir)) {
        // A run as root must never create the directory (nor storage/cache on
        // the way): it would be root-owned and 0700, and the web server user
        // would then be locked out of the page for good.
        if ($euid !== 0) {
            @mkdir($dir, 0700, true);
        }
    }
    if (is_link($dir) || !is_dir($dir)) {
        $problem = 'unavailable';
        return null;
    }
    $owner = @fileowner($dir);
    if ($owner === false) {
        $problem = 'unavailable';
        return null;
    }
    if ($owner !== $euid) {
        $problem = 'foreign_owner';
        return null;
    }
    $perms = @fileperms($dir);
    if ($perms !== false && ($perms & 0077) !== 0) {
        @chmod($dir, 0700);
    }
    return $dir;
}

function upgradeAuthStateDirPath(string $rootPath): string
{
    return rtrim(str_replace('\\', '/', $rootPath), '/') . '/storage/cache/upgrade-auth';
}

/** State file for a client address, or null when the state directory cannot be trusted. */
function upgradeAuthStateFile(string $rootPath, string $clientAddr, ?string &$problem = null, ?int $euid = null): ?string
{
    $dir = upgradeAuthStateDir($rootPath, $problem, $euid);
    if ($dir === null) {
        return null;
    }
    $root = realpath($rootPath) ?: $rootPath;
    $file = $dir . '/' . hash('sha256', $root . "\0" . $clientAddr) . '.json';
    foreach ([$file, $file . '.lock'] as $path) {
        if (is_link($path)) {
            // Never follow a link out of the state directory.
            @unlink($path);
            if (is_link($path)) {
                $problem = 'unavailable';
                return null;
            }
        }
    }
    return $file;
}

/** What the operator is told when no trustworthy counter can be kept. */
function upgradeAuthUnavailableMessage(?string $problem, string $rootPath): string
{
    if ($problem === 'foreign_owner') {
        return 'Protezione dai tentativi non disponibile: la cartella storage/cache/upgrade-auth'
            . ' appartiene a un altro utente (di solito perché lo script è stato eseguito come root).'
            . ' Eliminala, oppure assegnala all\'utente del web server con chown, poi riprova.';
    }
    if ($problem === 'uid_unknown') {
        return 'Protezione dai tentativi non disponibile: non riesco a determinare l\'utente del web server'
            . ' (manca l\'estensione PHP posix e non posso creare file di prova in storage/).'
            . ' Abilita l\'estensione posix oppure rendi scrivibile storage/cache/ per l\'utente del web server, oppure esegui l\'aggiornamento da riga di comando.';
    }
    return 'Protezione dai tentativi non disponibile: rendi scrivibile storage/cache/ per l\'utente del web server, oppure esegui l\'aggiornamento da riga di comando.';
}

/** Failed-attempt count given to an unreadable state file: above any limit. */
const UPGRADE_AUTH_SATURATED = 1000000;

/**
 * Atomic read-modify-write of the throttle state. $mutate receives
 * ['failed' => int, 'lock_until' => int] and returns the state to store.
 * Returns the stored state, or null when the file cannot be used safely
 * (callers fail closed: no password check without a counter).
 *
 * @param callable(array{failed:int,lock_until:int}):array{failed:int,lock_until:int} $mutate
 * @return array{failed:int,lock_until:int}|null
 */
function upgradeAuthUpdate(string $file, callable $mutate): ?array
{
    // A separate, stable lock file serialises the read-modify-write; the state
    // file itself is only ever replaced whole (rename), so no reader can see a
    // half-written state, valid-looking or not.
    $lock = @fopen($file . '.lock', 'c');
    if ($lock === false) {
        return null;
    }
    try {
        if (!flock($lock, LOCK_EX) || !upgradeAuthIsSameRegularFile($lock, $file . '.lock')) {
            return null;
        }
        $state = ['failed' => 0, 'lock_until' => 0];
        $raw = '';
        clearstatcache(true, $file);
        if (is_link($file) || (file_exists($file) && !is_file($file))) {
            return null;
        }
        if (is_file($file)) {
            $in = @fopen($file, 'r');
            if ($in === false) {
                return null;
            }
            try {
                if (!upgradeAuthIsSameRegularFile($in, $file)) {
                    return null;
                }
                $raw = stream_get_contents($in);
            } finally {
                fclose($in);
            }
            if (!is_string($raw)) {
                return null;
            }
        }
        if ($raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $state['failed'] = max(0, (int) ($decoded['failed'] ?? 0));
                $state['lock_until'] = max(0, (int) ($decoded['lock_until'] ?? 0));
            } else {
                // Unreadable state is never a fresh counter: it counts as
                // attempts used up. Only a missing or empty file starts at zero.
                $state['failed'] = UPGRADE_AUTH_SATURATED;
            }
        }
        $new = $mutate($state);
        $json = json_encode($new);
        if ($json === false) {
            return null;
        }
        // Written whole to a fresh exclusive file, then renamed over the state.
        $tmp = $file . '.' . bin2hex(random_bytes(8)) . '.tmp';
        $out = @fopen($tmp, 'x');
        if ($out === false) {
            return null;
        }
        $complete = fwrite($out, $json) === strlen($json) && fflush($out);
        fclose($out);
        if (!$complete || !@rename($tmp, $file)) {
            @unlink($tmp);
            return null;
        }
        return $new;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/** True when $handle is the regular file currently linked at $path. */
function upgradeAuthIsSameRegularFile($handle, string $path): bool
{
    $opened = @fstat($handle);
    $atPath = @lstat($path);
    return $opened !== false && $atPath !== false
        && ($atPath['mode'] & 0170000) === 0100000
        && $opened['dev'] === $atPath['dev'] && $opened['ino'] === $atPath['ino'];
}
/**
 * Reserve one login attempt BEFORE the password is compared. Refusal and
 * counting happen in a single critical section, so concurrent requests cannot
 * all read "not locked" and then try the password in parallel: at most
 * $maxAttempts attempts are ever allowed per window, however many arrive at
 * once. The counter is cleared by the caller on success.
 *
 * @return array{allowed: bool}|null null when no trustworthy counter can be kept
 */
function upgradeAuthReserveAttempt(string $file, int $maxAttempts, int $lockSeconds): ?array
{
    $allowed = false;
    $stored = upgradeAuthUpdate($file, static function (array $state) use (&$allowed, $maxAttempts, $lockSeconds): array {
        if (time() < $state['lock_until']) {
            return $state; // locked: refused, nothing more to count
        }
        if ($state['failed'] >= $maxAttempts) {
            // Already over the limit (unreadable state): lock without letting
            // this attempt compare the password.
            return ['failed' => 0, 'lock_until' => time() + $lockSeconds];
        }
        $allowed = true;
        $state['failed']++;
        if ($state['failed'] >= $maxAttempts) {
            $state['lock_until'] = time() + $lockSeconds;
            $state['failed'] = 0;
        }
        return $state;
    });
    return $stored === null ? null : ['allowed' => $allowed];
}
/**
 * The password POST of the login form. The attempt is counted (and refused
 * when locked) before the password is looked at, in one critical section: see
 * upgradeAuthReserveAttempt(). Returns the error to show, '' on success, after
 * $onSuccess has run and the counter has been cleared.
 *
 * @param callable():void $onSuccess
 */
function upgradeAuthHandlePasswordPost(
    string $rootPath,
    string $clientAddr,
    string $submitted,
    string $configured,
    int $maxAttempts,
    int $lockSeconds,
    callable $onSuccess,
    ?int $euid = null
): string {
    $problem = null;
    $attemptFile = upgradeAuthStateFile($rootPath, $clientAddr, $problem, $euid);
    $reservation = $attemptFile !== null
        ? upgradeAuthReserveAttempt($attemptFile, $maxAttempts, $lockSeconds)
        : null;
    if ($attemptFile === null || $reservation === null) {
        // No trustworthy counter, no password check: a throttle that cannot be
        // kept is the same as no throttle.
        return upgradeAuthUnavailableMessage($problem ?? 'unavailable', $rootPath);
    }
    if (!$reservation['allowed']) {
        return 'Troppi tentativi. Riprova tra qualche minuto.';
    }
    if (!upgradePasswordConfigured($configured)) {
        // The shipped default, an empty value (which would accept an empty
        // password) and anything too short to survive guessing all count as
        // "not configured".
        return 'SICUREZZA: imposta nel file una password personale di almeno ' . UPGRADE_PASSWORD_MIN_LENGTH . ' caratteri prima di procedere.';
    }
    if (!hash_equals($configured, $submitted)) {
        return 'Password errata.';
    }
    $onSuccess();
    upgradeAuthUpdate($attemptFile, static fn (array $state): array => ['failed' => 0, 'lock_until' => 0]);
    return '';
}
// END upgrade-auth-throttle

// ============================================================
// MYSQLDUMP CLIENT
// ============================================================
// BEGIN upgrade-dump-credentials
function upgradeFindDumpBinary(): ?string
{
    if (!function_exists('proc_open')) {
        throw new RuntimeException('Il backup richiede la funzione PHP proc_open.');
    }
    // open_basedir may prohibit PHP from stat-ing system binaries. Probe the
    // fixed paths with the same process API that will run the actual dump.
    foreach (['/usr/bin', '/usr/local/bin', '/opt/homebrew/bin'] as $dir) {
        foreach (['mysqldump', 'mariadb-dump'] as $name) {
            $binary = $dir . '/' . $name;
            $process = @proc_open([$binary, '--no-defaults', '--version'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            if (is_resource($process)) {
                // A one-line banner: read stdout, then stderr, before waiting.
                stream_get_contents($pipes[1]);
                fclose($pipes[1]);
                stream_get_contents($pipes[2]);
                fclose($pipes[2]);
                if (proc_close($process) === 0) {
                    return $binary;
                }
            }
        }
    }
    return null;
}

const UPGRADE_DUMP_DIAGNOSTICS_BYTES = 2000;

/**
 * Pass the client options on an inherited pipe. The dump child reads its own
 * descriptor, so neither deployment ownership nor PHP's open_basedir matters.
 * $diagnostics receives the tail of the child's stderr on one line (at most
 * UPGRADE_DUMP_DIAGNOSTICS_BYTES, control characters removed, always valid
 * UTF-8 so h() cannot blank the whole error): it is the only place that says
 * why a mandatory backup failed (bad credentials, unknown database, no
 * /dev/fd on the host). mysqldump never echoes the password.
 * @param list<string> $arguments
 * @param-out string $diagnostics
 */
function upgradeRunDump(string $binary, array $arguments, array $env, string $backupFile, mixed &$diagnostics = null): int
{
    $diagnostics = '';
    $quote = static fn (string $value): string => '"' . strtr($value, [
        '\\' => '\\\\', '"' => '\\"', "\n" => '\n', "\r" => '\r', "\t" => '\t',
    ]) . '"';
    $options = "[client]\n"
        . 'host=' . $quote((string) ($env['DB_HOST'] ?? 'localhost')) . "\n"
        . 'user=' . $quote((string) ($env['DB_USER'] ?? '')) . "\n"
        . 'password=' . $quote((string) ($env['DB_PASS'] ?? '')) . "\n"
        . 'port=' . (int) ($env['DB_PORT'] ?? 3306) . "\n";
    $command = array_merge([$binary, '--defaults-extra-file=/dev/fd/3'], $arguments);
    $process = proc_open($command, [
        1 => ['file', $backupFile, 'wb'],
        2 => ['pipe', 'w'],
        3 => ['pipe', 'r'],
    ], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Impossibile avviare mysqldump.');
    }
    $sent = fwrite($pipes[3], $options);
    fclose($pipes[3]);
    // Keep diagnostic output separate from the SQL backup; drain it fully
    // before waiting for the child, keeping only a bounded tail.
    $tail = '';
    while (!feof($pipes[2])) {
        $chunk = fread($pipes[2], 8192);
        if ($chunk === false) {
            break;
        }
        $tail = substr($tail . $chunk, -UPGRADE_DUMP_DIAGNOSTICS_BYTES);
    }
    fclose($pipes[2]);
    $status = proc_close($process);
    if (preg_match('//u', $tail) !== 1) {
        // A cut multibyte sequence or a non-UTF-8 locale: keep the ASCII.
        $tail = (string) preg_replace('/[\x80-\xFF]/', '?', $tail);
    }
    $lines = preg_split('/[\r\n]+/', (string) preg_replace('/[\x00-\x09\x0B\x0C\x0E-\x1F\x7F]+/', ' ', $tail)) ?: [];
    $diagnostics = implode(' | ', array_filter(array_map('trim', $lines), static fn (string $l): bool => $l !== ''));
    if ($sent !== strlen($options)) {
        $diagnostics = trim('opzioni di connessione non consegnate a mysqldump. ' . $diagnostics);
        return 1;
    }
    return $status;
}
// END upgrade-dump-credentials

// ============================================================
// AUTH CHECK
// ============================================================

$authenticated = false;
$error = '';
$success = '';
$log = [];

$requestMethod = $_SERVER['REQUEST_METHOD'] ?? 'GET';

$maxAttempts = 5;
$lockSeconds = 300;

// File-based throttling (not session-scoped, so rotating cookies cannot bypass
// it). Web only: the CLI run is authenticated synthetically above and must not
// touch the throttle state — run as root, it would create the state directory
// root-owned and lock the web user out of this page for good.
if (PHP_SAPI !== 'cli' && $requestMethod === 'POST' && isset($_POST['password'])) {
    $error = upgradeAuthHandlePasswordPost(
        $rootPath,
        (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown'),
        (string) $_POST['password'],
        UPGRADE_PASSWORD,
        $maxAttempts,
        $lockSeconds,
        static function (): void {
            session_regenerate_id(true);
            $_SESSION['upgrade_auth'] = true;
        }
    );
}

$authenticated = !empty($_SESSION['upgrade_auth']);

// Generate CSRF token for the upgrade form
if ($authenticated && empty($_SESSION['upgrade_csrf'])) {
    $_SESSION['upgrade_csrf'] = bin2hex(random_bytes(32));
}

// ============================================================
// PERFORM UPGRADE
// ============================================================

if ($authenticated && $requestMethod === 'POST' && isset($_FILES['zipfile'])) {
    // CSRF validation
    $submittedToken = (string) ($_POST['csrf_token'] ?? '');
    $sessionToken = (string) ($_SESSION['upgrade_csrf'] ?? '');
    if (!hash_equals($sessionToken, $submittedToken)) {
        $error = 'Token CSRF non valido. Ricarica la pagina e riprova.';
        goto render;
    }
    // Regenerate token after use
    $_SESSION['upgrade_csrf'] = bin2hex(random_bytes(32));
    if (PHP_SAPI !== 'cli') {
        $upgradeAssumeSpace = ($_POST['assume_space_checked'] ?? '') === '1';
    }
    $log[] = '=== Pinakes Manual Upgrade — ' . date('Y-m-d H:i:s') . ' ===';

    try {
        // 1. Validate upload
        $file = $_FILES['zipfile'];
        if ($file['error'] !== UPLOAD_ERR_OK) {
            throw new RuntimeException('Upload error code: ' . $file['error']);
        }
        if ($file['size'] > MAX_ZIP_SIZE) {
            throw new RuntimeException('File troppo grande: ' . formatBytes($file['size']));
        }
        if (!str_ends_with(strtolower($file['name']), '.zip')) {
            throw new RuntimeException('Il file deve essere un .zip');
        }
        $log[] = '[OK] File caricato: ' . $file['name'] . ' (' . formatBytes($file['size']) . ')';

        // 1b. Pre-flight checks: permissions, disk space, ZipArchive
        if (!class_exists('ZipArchive')) {
            throw new RuntimeException('Estensione ZipArchive non disponibile. Contatta il provider hosting.');
        }

        verifyUpgradeSpace($rootPath, [
            $rootPath => 4096,
            $rootPath . '/storage/tmp' => MIN_UPGRADE_FREE_BYTES,
            $rootPath . '/storage/backups' => 4096,
        ]);

        $writableDirs = ['storage', 'storage/tmp', 'storage/backups', 'app', 'public', 'installer'];
        foreach ($writableDirs as $dir) {
            $dirPath = $rootPath . '/' . $dir;
            if (is_dir($dirPath) && !is_writable($dirPath)) {
                throw new RuntimeException('Directory non scrivibile: ' . $dir . '. Correggi i permessi prima di continuare.');
            }
        }
        $log[] = '[OK] Pre-flight: permessi, spazio disco, ZipArchive OK';

        // 2. Load .env and connect to DB
        $env = loadEnv($rootPath . '/.env');
        if (empty($env['DB_NAME'])) {
            throw new RuntimeException('.env non trovato o DB_NAME mancante');
        }
        $db = getDb($env);
        $log[] = '[OK] Connessione DB riuscita: ' . $env['DB_NAME'];

        // 3. Read current version
        $versionFile = $rootPath . '/version.json';
        $currentVersion = '0.0.0';
        if (is_file($versionFile)) {
            $vj = json_decode(file_get_contents($versionFile), true);
            $currentVersion = $vj['version'] ?? '0.0.0';
        }
        $log[] = '[INFO] Versione attuale: ' . $currentVersion;

        // 4. Create DB backup
        $backupDir = $rootPath . '/storage/backups';
        if (!is_dir($backupDir)) {
            mkdir($backupDir, 0775, true);
        }
        $backupFile = $backupDir . '/pre_upgrade_' . str_replace('.', '_', $currentVersion) . '_' . date('Ymd_His') . '.sql';

        // The dump is redirected straight to disk with no size limit of its own,
        // so a database larger than the coarse pre-flight floor can still exhaust
        // the quota mid-write — and this script has no file rollback. Estimate it
        // from information_schema and prove that much really fits first. The
        // estimate is deliberately generous: an SQL dump is text, so it runs
        // larger than the stored byte count it is derived from.
        $dumpEstimate = 0;
        $sizeRow = $db->query(
            "SELECT COALESCE(SUM(data_length + index_length), 0) AS bytes
               FROM information_schema.tables
              WHERE table_schema = DATABASE()"
        );
        if ($sizeRow instanceof mysqli_result) {
            $row = $sizeRow->fetch_assoc();
            $sizeRow->free();
            $dumpEstimate = (int) (((float) ($row['bytes'] ?? 0)) * 1.5);
        }
        $criticalBytes = 0;
        foreach (['.env', 'config.local.php', 'version.json'] as $criticalFile) {
            $criticalPath = $rootPath . '/' . $criticalFile;
            if (is_file($criticalPath)) {
                $criticalBytes += (int) filesize($criticalPath);
            }
        }
        verifyUpgradeSpace($rootPath, [
            $rootPath => 4096,
            $rootPath . '/storage/tmp' => MIN_UPGRADE_FREE_BYTES,
            $backupDir => max(0, $dumpEstimate) + $criticalBytes,
        ]);
        $log[] = '[OK] Spazio cumulativo per dump, backup critici e riserva verificato';

        $mysqldumpBin = upgradeFindDumpBinary();
        if ($mysqldumpBin) {
            $args = [];
            if (!empty($env['DB_SOCKET'])) {
                $args[] = '--socket=' . $env['DB_SOCKET'];
            }
            $args[] = '--single-transaction';
            $args[] = '--routines';
            $args[] = '--triggers';
            $args[] = $env['DB_NAME'];

            $dumpDiagnostics = '';
            $exitCode = upgradeRunDump($mysqldumpBin, $args, $env, $backupFile, $dumpDiagnostics);

            if ($exitCode === 0 && is_file($backupFile) && filesize($backupFile) > 100) {
                $log[] = '[OK] Backup DB creato: ' . basename($backupFile) . ' (' . formatBytes(filesize($backupFile)) . ')';
                if ($dumpDiagnostics !== '') {
                    $log[] = '[WARN] mysqldump: ' . $dumpDiagnostics;
                }
            } else {
                @unlink($backupFile);
                throw new RuntimeException('Backup DB fallito (mysqldump exit ' . $exitCode . ')'
                    . ($dumpDiagnostics !== '' ? ': ' . $dumpDiagnostics : '')
                    . '. Upgrade interrotto per sicurezza.');
            }
        } else {
            throw new RuntimeException('mysqldump non trovato. Upgrade interrotto per sicurezza (backup obbligatorio).');
        }

        // 5. Extract ZIP to temp directory
        $tempDir = $rootPath . '/storage/tmp/manual_upgrade_' . uniqid();
        if (!is_dir($tempDir)) {
            mkdir($tempDir, 0755, true);
        }

        $zip = new ZipArchive();
        $res = $zip->open($file['tmp_name']);
        if ($res !== true) {
            throw new RuntimeException('Impossibile aprire il ZIP (errore: ' . $res . ')');
        }
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entry = $zip->getNameIndex($i);
            if ($entry === false) {
                throw new RuntimeException('Archivio ZIP non valido');
            }
            $entry = str_replace('\\', '/', $entry);
            if (preg_match('#(^/|^\\\\|^[A-Za-z]:/|(^|/)\.\.(/|$))#', $entry)) {
                throw new RuntimeException('ZIP non valido: contiene percorsi pericolosi');
            }
        }
        // Check uncompressed size vs available disk space (re-query: value from pre-flight may be stale)
        $uncompressedBytes = 0;
        for ($j = 0; $j < $zip->numFiles; $j++) {
            $st = $zip->statIndex($j);
            if ($st !== false) {
                $uncompressedBytes += $st['size'];
            }
        }
        $requiredBytes = $uncompressedBytes + (100 * 1024 * 1024); // 100 MB safety margin
        try {
            verifyUpgradeSpace($rootPath, [$tempDir => $requiredBytes]);
        } catch (Throwable $e) {
            $zip->close();
            throw $e;
        }

        if (!$zip->extractTo($tempDir)) {
            $zip->close();
            throw new RuntimeException('Estrazione ZIP fallita in ' . basename($tempDir));
        }
        $zip->close();
        $log[] = '[OK] ZIP estratto in directory temporanea';

        // 6. Detect the inner folder (release ZIPs have a top-level folder)
        $extractedRoot = $tempDir;
        $items = @scandir($tempDir);
        if ($items !== false) {
            $dirs = array_filter(
                $items,
                fn($i) => $i !== '.' && $i !== '..' && is_dir($tempDir . '/' . $i) && !is_link($tempDir . '/' . $i)
            );
            if (count($dirs) === 1) {
                $candidate = reset($dirs);
                $candidatePath = $tempDir . '/' . $candidate;
                $tempReal = realpath($tempDir);
                $candidateReal = realpath($candidatePath);
                if (
                    $tempReal !== false
                    && $candidateReal !== false
                    && str_starts_with($candidateReal . '/', rtrim($tempReal, '/') . '/')
                    && is_file($candidateReal . '/version.json')
                ) {
                    $extractedRoot = $candidateReal;
                    $log[] = '[INFO] Rilevata cartella interna: ' . $candidate;
                }
            }
        }

        // 7. Read target version
        $targetVersionFile = $extractedRoot . '/version.json';
        $targetVersion = '0.0.0';
        if (is_file($targetVersionFile)) {
            $tvj = json_decode(file_get_contents($targetVersionFile), true);
            $targetVersion = $tvj['version'] ?? '0.0.0';
        }
        $log[] = '[INFO] Versione target: ' . $targetVersion;

        if (version_compare($targetVersion, $currentVersion, '<=')) {
            throw new RuntimeException(
                'Versione target non valida: ' . $targetVersion . ' (attuale: ' . $currentVersion . '). '
                . 'Il pacchetto deve essere più recente della versione installata.'
            );
        }

        // 8. Paths to preserve (DO NOT overwrite these)
        $preservePaths = [
            '.env',
            '.env.backup',
            'storage/uploads',
            'storage/digital', // Digital Library files (#480): may be a symlink to a larger disk
            ...upgradePreservedPluginPaths($extractedRoot, $rootPath),
            'storage/backups',
            'storage/cache',
            'storage/logs',
            'storage/calendar',
            'storage/tmp',
            'public/uploads',
            'public/.htaccess',
            'public/.user.ini',
            'public/robots.txt',
            'public/favicon.ico',
            'public/sitemap.xml',
            'config.local.php',
        ];

        // Recheck after extraction, using the actual incoming files and mounts.
        $copyRequirements = upgradeCopyRequirements($extractedRoot, $rootPath, $preservePaths);
        $backupTarget = $rootPath . '/storage/backups';
        $copyRequirements[$backupTarget] = ($copyRequirements[$backupTarget] ?? 0) + $criticalBytes;
        verifyUpgradeSpace($rootPath, $copyRequirements);

        // 8b. Backup critical files before overwriting
        $fileBackupDir = $rootPath . '/storage/backups/pre_upgrade_files_' . date('Ymd_His');
        if (!is_dir($fileBackupDir)) {
            mkdir($fileBackupDir, 0755, true);
        }
        $criticalFiles = ['.env', 'config.local.php', 'version.json'];
        foreach ($criticalFiles as $cf) {
            if (is_file($rootPath . '/' . $cf)) {
                if (!@copy($rootPath . '/' . $cf, $fileBackupDir . '/' . $cf)) {
                    throw new RuntimeException(
                        'Backup file critico fallito: ' . $cf
                        . ' — ' . describeWriteFailure($rootPath, $fileBackupDir . '/' . $cf)
                    );
                }
            }
        }
        $log[] = '[OK] Backup file critici in ' . basename($fileBackupDir);

        // 9. Copy new files over existing installation
        $log[] = '[INFO] Copia file in corso (preservando dati utente)...';
        $filesCopied = copyTree($extractedRoot, $rootPath, $rootPath, $preservePaths);
        $log[] = '[OK] ' . $filesCopied . ' file copiati';

        // 10. Run database migrations
        $migrationsPath = $rootPath . '/installer/database/migrations';
        $migrationsRun = [];

        if (is_dir($migrationsPath)) {
            $migrationFiles = glob($migrationsPath . '/migrate_*.sql') ?: [];
            usort($migrationFiles, static function (string $a, string $b): int {
                preg_match('/migrate_(.+)\.sql$/', basename($a), $ma);
                preg_match('/migrate_(.+)\.sql$/', basename($b), $mb);
                return version_compare($ma[1] ?? '0.0.0', $mb[1] ?? '0.0.0');
            });

            // Ensure migrations table exists
            $db->query("CREATE TABLE IF NOT EXISTS `migrations` (
                id INT PRIMARY KEY AUTO_INCREMENT,
                version VARCHAR(50) NOT NULL,
                filename VARCHAR(255) NOT NULL,
                batch INT NOT NULL DEFAULT 1,
                executed_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY unique_version (version)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            // Get max batch
            $batchResult = $db->query("SELECT COALESCE(MAX(batch), 0) + 1 as next_batch FROM migrations");
            $batchRow = $batchResult->fetch_assoc();
            $nextBatch = (int) ($batchRow['next_batch'] ?? 1);

            foreach ($migrationFiles as $migFile) {
                $filename = basename($migFile);
                if (!preg_match('/migrate_(.+)\.sql$/', $filename, $matches)) {
                    continue;
                }
                $migVersion = $matches[1];

                // Only run migrations newer than current version
                if (version_compare($migVersion, $currentVersion, '<=')) {
                    continue;
                }
                if (version_compare($migVersion, $targetVersion, '>')) {
                    continue;
                }

                // Check if already executed
                $checkStmt = $db->prepare("SELECT id FROM migrations WHERE version = ?");
                $checkStmt->bind_param('s', $migVersion);
                $checkStmt->execute();
                $checkResult = $checkStmt->get_result();
                $checkStmt->close();

                if ($checkResult->num_rows > 0) {
                    $log[] = '[SKIP] Migrazione ' . $migVersion . ' gia\' eseguita';
                    continue;
                }

                // Read and execute migration
                $sql = file_get_contents($migFile);
                if ($sql === false) {
                    throw new RuntimeException('Impossibile leggere la migrazione: ' . $filename);
                }

                $log[] = '[INFO] Esecuzione migrazione ' . $migVersion . '...';

                // Execute SQL statements individually (quote-aware split)
                $statements = splitSqlStatements($sql);
                $migrationFailed = false;
                // Ignorable errors: see migrationErrorIsIgnorable().
                $lastError = '';
                $lastErrno = 0;

                foreach ($statements as $stmtSql) {
                    // Strip only leading SQL comment block, preserve inline comments
                    $stmtSql = preg_replace('/\A(?:\s*--[^\r\n]*(?:\r?\n|$))+/', '', $stmtSql);
                    $stmtSql = trim((string) $stmtSql);
                    if ($stmtSql === '') {
                        continue;
                    }
                    try {
                        $db->query($stmtSql);
                    } catch (\mysqli_sql_exception $ex) {
                        $lastErrno = (int) $ex->getCode();
                        $lastError = $ex->getMessage();
                        if (migrationErrorIsIgnorable($lastErrno, $stmtSql)) {
                            continue;
                        }
                        $migrationFailed = true;
                        break;
                    }
                }

                if ($migrationFailed) {
                    try {
                        $db->rollback();
                    } catch (\Throwable $rollbackError) {
                        // Preserve the SQL error that aborted the migration.
                    }
                    throw new RuntimeException('Migrazione ' . $migVersion . ' fallita: [' . $lastErrno . '] ' . $lastError);
                } else {
                    // Record migration
                    $recStmt = $db->prepare("INSERT IGNORE INTO migrations (version, filename, batch) VALUES (?, ?, ?)");
                    $recStmt->bind_param('ssi', $migVersion, $filename, $nextBatch);
                    $recStmt->execute();
                    $recStmt->close();

                    $migrationsRun[] = $migVersion;
                    $log[] = '[OK] Migrazione ' . $migVersion . ' completata';
                }
            }
        } else {
            $log[] = '[WARN] Directory migrazioni non trovata: ' . $migrationsPath;
        }

        if (empty($migrationsRun)) {
            $log[] = '[INFO] Nessuna nuova migrazione da eseguire';
        } else {
            $log[] = '[OK] ' . count($migrationsRun) . ' migrazioni eseguite: ' . implode(', ', $migrationsRun);
        }

        // Keep the standalone upgrader equivalent to the in-app and Docker
        // migration paths: the 0.7.36 contributor backfill must finish before
        // the upgrade is reported as complete.
        if (version_compare($targetVersion, '0.7.36-rc.1', '>=')) {
            $autoload = $rootPath . '/vendor/autoload.php';
            if (!is_file($autoload)) {
                throw new RuntimeException('Autoloader non trovato per il backfill contributor');
            }
            require_once $autoload;
            if (!\App\Support\ContributorBackfill::run($db)) {
                throw new RuntimeException('Backfill contributor non completato');
            }
            $log[] = '[OK] Backfill contributor completato';
        }

        foreach (runSettingsBackfillsAfterUpgrade($db, $rootPath, $env) as $backfillLine) {
            $log[] = $backfillLine;
        }

        // Match Updater::installUpdate(): add any table or column of
        // schema.sql the database still lacks (a recorded migration is not
        // proof its statements ran). Non-fatal, like the web updater.
        try {
            $autoload = $rootPath . '/vendor/autoload.php';
            if (!is_file($autoload)) {
                throw new RuntimeException('Autoloader non trovato per la verifica dello schema');
            }
            require_once $autoload;
            $repair = \App\Support\SchemaRepair::repair($db, $rootPath);
            $log[] = sprintf('[OK] Verifica schema: %d tabelle e %d colonne aggiunte', count($repair['tables']), count($repair['columns']));
            foreach ($repair['failed'] as $failure) {
                $log[] = '[WARN] Verifica schema: ' . $failure;
            }
        } catch (Throwable $repairError) {
            $log[] = '[WARN] Verifica schema non riuscita: ' . $repairError->getMessage();
        }

        // Match Updater::installUpdate(): migrations may materialise or repair
        // physical-copy rows, so refresh the derived book/copy projection before
        // reporting the manual upgrade complete. Keep this non-fatal just like
        // the web updater; the migration itself is already committed and the
        // idempotent maintenance pass can retry later.
        try {
            $autoload = $rootPath . '/vendor/autoload.php';
            if (!is_file($autoload)) {
                throw new RuntimeException('Autoloader non trovato per il ricalcolo disponibilità');
            }
            require_once $autoload;
            $availability = (new \App\Support\DataIntegrity($db))->recalculateAllBookAvailability();
            if (!empty($availability['errors'])) {
                throw new RuntimeException(implode('; ', $availability['errors']));
            }
            $log[] = '[OK] Disponibilità libri ricalcolata dalle copie fisiche';
        } catch (Throwable $availabilityError) {
            $log[] = '[WARN] Ricalcolo disponibilità rinviato: ' . $availabilityError->getMessage();
        }

        // 11. Clear cache
        $cacheDir = $rootPath . '/storage/cache';
        if (is_dir($cacheDir)) {
            $cacheFiles = glob($cacheDir . '/*.php') ?: [];
            foreach ($cacheFiles as $cf) {
                @unlink($cf);
            }
            $log[] = '[OK] Cache svuotata (' . count($cacheFiles) . ' file)';
        }

        // 12. Cleanup temp
        deleteDirectory($tempDir);
        $log[] = '[OK] Directory temporanea rimossa';

        // 13. Done
        $finalVersionFile = $rootPath . '/version.json';
        $finalVersion = '?';
        if (is_file($finalVersionFile)) {
            $fvj = json_decode(file_get_contents($finalVersionFile), true);
            $finalVersion = $fvj['version'] ?? '?';
        }

        $log[] = '';
        $log[] = '=== UPGRADE COMPLETATO ===';
        $log[] = 'Versione precedente: ' . $currentVersion;
        $log[] = 'Versione attuale:    ' . $finalVersion;
        $log[] = '';
        $log[] = 'IMPORTANTE: Elimina questo file (scripts/manual-upgrade.php) dal server!';

        $success = 'Upgrade completato! ' . $currentVersion . ' -> ' . $finalVersion;

    } catch (Throwable $e) {
        $error = $e->getMessage();
        $log[] = '[FATAL] ' . $e->getMessage();
        error_log('[manual-upgrade] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());

        // Try to cleanup temp dir
        if (isset($tempDir) && is_dir($tempDir)) {
            deleteDirectory($tempDir);
        }
    }
}

// ============================================================
// UI
// ============================================================

render:
// After the label: the early exits jump here and must still know the installed version.
$currentVersion = '?';
$versionFile = $rootPath . '/version.json';
if (is_file($versionFile)) {
    $vj = json_decode(file_get_contents($versionFile), true);
    $currentVersion = $vj['version'] ?? '?';
}

// CLI: plain-text report on stdout/stderr, exit code for scripting — no HTML.
if (PHP_SAPI === 'cli') {
    foreach ($log as $logLine) {
        fwrite(STDOUT, $logLine . "\n");
    }
    if ($error !== '') {
        fwrite(STDERR, "ERROR: " . $error . "\n");
        exit(1);
    }
    if ($success !== '') {
        fwrite(STDOUT, $success . "\n");
    }
    exit(0);
}
?><!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Pinakes Manual Upgrade</title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif; background: #f3f4f6; min-height: 100vh; padding: 2rem 1rem; }
        .container { max-width: 700px; margin: 0 auto; }
        .card { background: white; border-radius: 1rem; box-shadow: 0 4px 24px rgba(0,0,0,0.08); padding: 2rem; margin-bottom: 1.5rem; }
        h1 { font-size: 1.5rem; color: #111; margin-bottom: 0.25rem; }
        .subtitle { color: #6b7280; font-size: 0.9rem; margin-bottom: 1.5rem; }
        .version-badge { display: inline-block; background: #e5e7eb; color: #374151; padding: 0.25rem 0.75rem; border-radius: 0.5rem; font-size: 0.85rem; font-weight: 600; font-family: monospace; }
        label { display: block; font-weight: 600; margin-bottom: 0.5rem; color: #374151; font-size: 0.9rem; }
        input[type="password"], input[type="file"] { width: 100%; padding: 0.75rem; border: 1px solid #d1d5db; border-radius: 0.5rem; font-size: 0.95rem; margin-bottom: 1rem; }
        input[type="file"] { background: #f9fafb; cursor: pointer; }
        button { padding: 0.75rem 1.5rem; background: #16a34a; color: white; border: none; border-radius: 0.5rem; font-size: 1rem; font-weight: 600; cursor: pointer; width: 100%; }
        button:hover { background: #15803d; }
        button.login-btn { background: #111827; }
        button.login-btn:hover { background: #000; }
        .alert { padding: 1rem; border-radius: 0.5rem; margin-bottom: 1rem; font-size: 0.9rem; }
        .alert-error { background: #fef2f2; border: 1px solid #fecaca; color: #991b1b; }
        .alert-success { background: #f0fdf4; border: 1px solid #bbf7d0; color: #166534; }
        .alert-warning { background: #fffbeb; border: 1px solid #fde68a; color: #92400e; }
        .log { background: #1e293b; color: #e2e8f0; padding: 1rem; border-radius: 0.5rem; font-family: 'SF Mono', 'Fira Code', monospace; font-size: 0.8rem; line-height: 1.6; max-height: 400px; overflow-y: auto; white-space: pre-wrap; word-break: break-all; }
        .log .ok { color: #4ade80; }
        .log .err { color: #f87171; }
        .log .warn { color: #fbbf24; }
        .log .info { color: #60a5fa; }
        .log .head { color: #c084fc; font-weight: bold; }
        .checklist { list-style: none; padding: 0; font-size: 0.85rem; color: #6b7280; }
        .checklist li { padding: 0.3rem 0; padding-left: 1.5rem; position: relative; }
        .checklist li::before { content: '\2713'; position: absolute; left: 0; color: #16a34a; font-weight: bold; }
        footer { text-align: center; color: #9ca3af; font-size: 0.8rem; margin-top: 2rem; }
    </style>
</head>
<body>
<div class="container">

    <div class="card">
        <h1>Pinakes Manual Upgrade</h1>
        <p class="subtitle">
            Versione installata: <span class="version-badge">v<?= h($currentVersion) ?></span>
        </p>

        <?php if ($error): ?>
            <div class="alert alert-error"><?= h($error) ?></div>
        <?php endif; ?>

        <?php if ($success): ?>
            <div class="alert alert-success"><?= h($success) ?></div>
        <?php endif; ?>

        <?php if (!$authenticated): ?>
            <!-- Login Form -->
            <form method="post">
                <label for="password">Password di accesso</label>
                <input type="password" name="password" id="password" placeholder="Inserisci la password" required autofocus>
                <button type="submit" class="login-btn">Accedi</button>
            </form>

        <?php elseif (empty($log)): ?>
            <!-- Upload Form -->
            <div class="alert alert-warning">
                <strong>Prima di procedere:</strong> assicurati di avere un backup del database e dei file.
            </div>

            <form method="post" enctype="multipart/form-data">
                <input type="hidden" name="csrf_token" value="<?= h($_SESSION['upgrade_csrf'] ?? '') ?>">
                <label for="zipfile">Pacchetto di aggiornamento (.zip)</label>
                <input type="file" name="zipfile" id="zipfile" accept=".zip" required>

                <label style="display: flex; gap: 0.5rem; align-items: flex-start; font-weight: normal; margin-bottom: 1rem;">
                    <input type="checkbox" name="assume_space_checked" value="1" style="width: auto; margin-top: 0.2rem;">
                    <span>Ho verificato a mano lo spazio libero. Selezionalo solo se l'upgrade si ferma con «spazio disponibile non verificabile»: su questo host PHP non riesce a misurarlo. Uno spazio esaurito ferma comunque l'upgrade.</span>
                </label>

                <ul class="checklist" style="margin-bottom: 1.5rem;">
                    <li>Backup automatico del database prima dell'upgrade</li>
                    <li>Preserva copertine, uploads, .env, plugin di terze parti e configurazioni</li>
                    <li>Esegue le migrazioni DB mancanti automaticamente</li>
                    <li>Le migrazioni sono idempotenti (sicure da rieseguire)</li>
                </ul>

                <button type="submit">Avvia Upgrade</button>
            </form>

        <?php endif; ?>
    </div>

    <?php if (!empty($log)): ?>
    <div class="card">
        <label>Log di upgrade</label>
        <div class="log"><?php
            foreach ($log as $line) {
                if (str_starts_with($line, '===')) {
                    echo '<span class="head">' . h($line) . '</span>' . "\n";
                } elseif (str_starts_with($line, '[OK]')) {
                    echo '<span class="ok">' . h($line) . '</span>' . "\n";
                } elseif (str_starts_with($line, '[ERROR]') || str_starts_with($line, '[FATAL]')) {
                    echo '<span class="err">' . h($line) . '</span>' . "\n";
                } elseif (str_starts_with($line, '[WARN]')) {
                    echo '<span class="warn">' . h($line) . '</span>' . "\n";
                } elseif (str_starts_with($line, '[INFO]') || str_starts_with($line, '[SKIP]')) {
                    echo '<span class="info">' . h($line) . '</span>' . "\n";
                } else {
                    echo h($line) . "\n";
                }
            }
        ?></div>
    </div>

    <?php if ($success): ?>
    <div class="card">
        <div class="alert alert-warning" style="margin-bottom:0;">
            <strong>Elimina questo file!</strong><br>
            Per sicurezza, elimina <code>scripts/manual-upgrade.php</code> dal server dopo l'aggiornamento.
        </div>
    </div>
    <?php endif; ?>
    <?php endif; ?>

    <footer>
        Pinakes Manual Upgrade Script
    </footer>

</div>
</body>
</html>
