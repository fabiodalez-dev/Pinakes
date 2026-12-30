<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\SettingsRepository;
use mysqli;
use ZipArchive;

/**
 * Complete backup + restore: bundles the database dump together with the
 * uploaded files into a single ZIP, and restores both. Used by the admin
 * "Backup" UI and by the updater's pre-update hook.
 *
 * A backup ZIP (storage/backups/backup_<ts>.zip) contains:
 *   - database.sql   : full DROP/CREATE/INSERT dump (same format as the updater)
 *   - manifest.json  : {app, version, created_at, scope, tables, files, database_sha256}
 *   - files/public/uploads/...           (scope=full)
 *   - files/storage/uploads/plugins/...  (scope=full)
 *
 * .env is NEVER included and NEVER written by a restore.
 */
class BackupManager
{
    private mysqli $db;
    private string $rootPath;
    private string $backupPath;

    /** Upload trees included in a full backup, relative to the project root. */
    private const FILE_ROOTS = [
        'public/uploads',
        'storage/uploads/plugins',
        'storage/digital',
    ];

    /** Hard cap for an uploaded restore archive (2 GB). */
    public const MAX_UPLOAD_BYTES = 2 * 1024 * 1024 * 1024;

    /**
     * Automatic backups kept by the rotation. Ten covers several releases of
     * rollback history while bounding the directory: unbounded growth is what
     * filled a real installation's quota and broke its next update.
     */
    public const DEFAULT_RETENTION = 10;

    /**
     * The exact shape createBackup() generates: date, time and a six-hex
     * suffix. The rotation matches on THIS, not on the `backup_` prefix — an
     * administrator archive named `backup_migrazione.zip` carries the prefix
     * too, and deleting it would be exactly the loss the rotation must avoid.
     */
    private const GENERATED_NAME_PATTERN = '/^backup_\d{4}-\d{2}-\d{2}_\d{6}_[0-9a-f]{6}\.zip$/';

    /**
     * Where a backup came from. Only ORIGIN_AUTO — the copy taken automatically
     * before an update — is subject to rotation.
     *
     * A backup the operator ASKED for is not interchangeable with one the system
     * took on its own: it exists because someone decided, at that moment, that
     * this state was worth keeping, usually right before doing something risky.
     * Letting ten automatic pre-update copies evict it turns a deliberate
     * restore point into a rolling window, which is not what the button
     * promises. The same holds, more strongly, for the safety copy taken before
     * a restore: that one IS the undo.
     *
     * The origin is encoded in the FILENAME, not only in the manifest, because
     * the rotation has to decide from a glob — reading a manifest means opening
     * every archive. A non-auto name simply falls outside
     * GENERATED_NAME_PATTERN, so it is excluded by the rule that was already
     * there for hand-placed archives, with no second rule to keep in sync.
     */
    public const ORIGIN_AUTO = 'auto';
    public const ORIGIN_MANUAL = 'manual';
    public const ORIGIN_SAFETY = 'safety';
    public const ORIGIN_UPLOAD = 'upload';

    /**
     * The pre-0.7.x layout: a directory holding a single database.sql, written
     * by an updater that no longer exists. Nothing creates these any more, but
     * listBackups() still surfaces them as backups (contents: 'db'), so an
     * operator sees them in the same list — and until now nothing pruned them.
     * Same discipline as the pattern above: match the EXACT generated shape, so
     * a directory someone parked there by hand is never a rotation candidate.
     */
    private const LEGACY_DIR_PATTERN = '/^update_\d{4}-\d{2}-\d{2}_\d{6}$/';

    /**
     * Hard cap for the cumulative DECOMPRESSED size of a restore archive (4 GB).
     * Guards against a decompression-bomb ZIP whose compressed form passes
     * MAX_UPLOAD_BYTES but expands to exhaust disk during extraction.
     */
    private const MAX_RESTORE_DECOMPRESSED_BYTES = 4 * 1024 * 1024 * 1024;

    /**
     * @param string $rootPath project root; normalized to forward slashes and stripped of a trailing slash
     */
    public function __construct(mysqli $db, string $rootPath)
    {
        $this->db = $db;
        // Dumps and restores run long statements: never under the web
        // request's statement time limit.
        DbStatementTimeout::lift($db);
        $this->rootPath = rtrim(str_replace('\\', '/', $rootPath), '/');
        $this->backupPath = $this->rootPath . '/storage/backups';
    }

    /**
     * Why a write to this path failed, in words an operator can act on.
     *
     * A deliberate local mirror of Updater::describeWriteFailure(): this class
     * is used by the admin Backup UI as well as by the updater and must not
     * depend on it. The message strings are the SAME msgids, so the five locale
     * files already carry them.
     *
     * Cheapest and most specific first, and error_get_last() is captured before
     * any I/O of our own — it is process-global and the diagnosis would
     * otherwise overwrite the very error it explains. The probe writes a real
     * 1 MB file: a sparse hole consumes no quota, and the quota is what an
     * exhausted cPanel account runs out of while the filesystem still reports
     * gigabytes free.
     */
    private function describeWriteFailure(string $targetPath): string
    {
        $last = error_get_last();
        $dir = dirname($targetPath);

        if (is_file($targetPath) && !is_writable($targetPath)) {
            return __('il file di destinazione esiste e non è scrivibile');
        }
        if (!is_dir($dir)) {
            return __('la directory di destinazione non esiste');
        }
        if (!is_writable($dir)) {
            return __('la directory di destinazione non è scrivibile');
        }
        if ($this->outOfSpace($dir)) {
            return __('spazio su disco o quota dell\'account esauriti');
        }

        $message = $last === null ? '' : trim($last['message']);
        return $message !== '' ? $message : __('causa sconosciuta');
    }

    /** True when a real, bounded 1 MB write into $dir cannot be completed. */
    private function outOfSpace(string $dir): bool
    {
        $bytes = 1024 * 1024;
        $free = function_exists('disk_free_space') ? @disk_free_space($dir) : false;
        if (is_float($free) && $free < $bytes) {
            return true;
        }
        $probe = $dir . '/.backup_probe_' . bin2hex(random_bytes(4));
        $handle = @fopen($probe, 'wb');
        if ($handle === false) {
            // Could not create the probe at all: that is a permission problem,
            // not a space one, and the caller's stat checks already covered it.
            return false;
        }
        $ok = true;
        try {
            $written = @fwrite($handle, str_repeat('0', $bytes));
            if ($written === false || $written < $bytes) {
                $ok = false;
            }
            if ($ok && !@fflush($handle)) {
                $ok = false;
            }
        } catch (\Throwable) {
            $ok = false;
        } finally {
            @fclose($handle);
            // nosemgrep: php.lang.security.unlink-use.unlink-use -- own probe file, name generated here
            @unlink($probe);
        }
        return !$ok;
    }

    // ---------------------------------------------------------------------
    // Create
    // ---------------------------------------------------------------------

    /**
     * Build a backup filename carrying its origin.
     *
     * The automatic shape is left EXACTLY as it was, so every archive already on
     * disk keeps being recognised — and keeps being rotated. Anything else gets
     * an origin suffix, which puts it outside GENERATED_NAME_PATTERN and thus
     * outside the rotation, without a second exclusion rule to maintain.
     */
    private static function backupFileName(string $timestamp, string $origin): string
    {
        $suffix = bin2hex(random_bytes(3));
        if ($origin === self::ORIGIN_AUTO) {
            return 'backup_' . $timestamp . '_' . $suffix . '.zip';
        }
        return 'backup_' . $timestamp . '_' . $suffix . '_' . $origin . '.zip';
    }

    /**
     * Create a backup ZIP containing the database dump and, for scope 'full', the uploaded file
     * trees. Serializes the whole write-then-rotate sequence behind a lock so two concurrent
     * backups can't delete each other's freshly written archive.
     *
     * @param string $scope 'full' (DB + files) or 'db' (database only)
     * @param string $origin one of ORIGIN_AUTO/ORIGIN_MANUAL/ORIGIN_SAFETY
     * @return array{success: bool, name: string|null, path: string|null, size: int, error: string|null}
     */
    public function createBackup(string $scope = 'full', string $origin = self::ORIGIN_AUTO): array
    {
        $scope = $scope === 'db' ? 'db' : 'full';
        if (!in_array($origin, [self::ORIGIN_AUTO, self::ORIGIN_MANUAL, self::ORIGIN_SAFETY], true)) {
            return ['success' => false, 'name' => null, 'path' => null, 'size' => 0, 'error' => __('Origine backup non valida')];
        }
        $sqlTmp = null;

        try {
            if (!class_exists('ZipArchive')) {
                throw new \RuntimeException(__('Estensione ZipArchive non disponibile'));
            }
            if (!is_dir($this->backupPath) && !@mkdir($this->backupPath, 0755, true) && !is_dir($this->backupPath)) {
                throw new \RuntimeException(
                    __('Impossibile creare directory di backup')
                    . ' — ' . $this->describeWriteFailure($this->backupPath)
                );
            }

            // Serialize the whole write-then-rotate sequence. Two concurrent
            // backups (the manual route and the pre-update one) each exclude
            // only their OWN file from the rotation, so with a small retention
            // they could delete each other's archive and still report success
            // with a path that no longer exists.
            $lockHandle = $this->acquireBackupLock();

            // A random suffix avoids collisions when two backups land in the
            // same second (e.g. a manual backup + the pre-restore safety backup).
            $timestamp = date('Y-m-d_His');
            $name = self::backupFileName($timestamp, $origin);
            $zipPath = $this->backupPath . '/' . $name;

            // 1. Dump the database to a temp file.
            $sqlTmp = (string) tempnam(sys_get_temp_dir(), 'pk_dump_');
            $tableCount = $this->dumpDatabaseTo($sqlTmp);

            // 2. Open the ZIP.
            $zip = new ZipArchive();
            if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                // This is the FIRST writer of the whole update flow: on an
                // account whose quota is exhausted it is the most likely place
                // to fail, and "Backup fallito" alone says nothing about why.
                throw new \RuntimeException(
                    __('Impossibile creare il file di backup')
                    . ' — ' . $this->describeWriteFailure($zipPath)
                );
            }

            $zip->addFile($sqlTmp, 'database.sql');

            // 3. Add the uploaded files (full scope only).
            $fileCount = 0;
            if ($scope === 'full') {
                foreach (self::FILE_ROOTS as $rel) {
                    $src = $this->rootPath . '/' . $rel;
                    if (is_dir($src)) {
                        $fileCount += $this->addDirToZip($zip, $src, 'files/' . $rel);
                    }
                }
            }

            // 4. Manifest.
            $manifest = [
                'app' => 'Pinakes',
                'version' => $this->getCurrentVersion(),
                'created_at' => date('c'),
                'scope' => $scope,
                'origin' => $origin,
                'tables' => $tableCount,
                'files' => $fileCount,
                'database_sha256' => hash_file('sha256', $sqlTmp) ?: '',
            ];
            $zip->addFromString('manifest.json', (string) json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            if (!$zip->close()) {
                // ZipArchive flushes on close: a quota that ran out while the
                // entries were being written surfaces HERE, not at open().
                throw new \RuntimeException(
                    __('Errore nella scrittura del backup')
                    . ' — ' . $this->describeWriteFailure($zipPath)
                );
            }

            // nosemgrep: php.lang.security.unlink-use.unlink-use -- tempnam()-generated temp dump path, not user input
            @unlink($sqlTmp);
            $sqlTmp = null;

            $size = is_file($zipPath) ? (int) filesize($zipPath) : 0;

            // Rotate: a backup is written before every update, and nothing used
            // to remove the old ones. On a real installation that meant 73 files
            // and 300 MB accumulated in three months, until the disk filled and
            // the NEXT update failed while copying the app aside for rollback —
            // the backup meant to make updates safe was what broke them.
            // Best-effort: a rotation failure must never fail the backup itself.
            $this->pruneOldBackups($zipPath);
            $this->releaseBackupLock($lockHandle);

            return ['success' => true, 'name' => $name, 'path' => $zipPath, 'size' => $size, 'error' => null];
        } catch (\Throwable $e) {
            if (isset($lockHandle)) {
                $this->releaseBackupLock($lockHandle);
            }
            if ($sqlTmp !== null && is_file($sqlTmp)) {
                // nosemgrep: php.lang.security.unlink-use.unlink-use -- tempnam()-generated temp path, not user input
                @unlink($sqlTmp);
            }
            return ['success' => false, 'name' => null, 'path' => null, 'size' => 0, 'error' => $e->getMessage()];
        }
    }

    // ---------------------------------------------------------------------
    // List / delete / download
    // ---------------------------------------------------------------------

    /**
     * Exclusive lock covering write-then-rotate. Dedicated to backups, not the
     * update lock: a backup is legitimate while no update runs. Blocking on
     * purpose — a queued backup is correct, a lost one is not. Returns null if
     * the lock cannot be taken at all, in which case the backup still proceeds:
     * failing to lock must not mean failing to back up.
     *
     * @return resource|null
     */
    private function acquireBackupLock()
    {
        try {
            if (!is_dir($this->backupPath)) {
                return null;
            }
            $handle = @fopen($this->backupPath . '/.rotation.lock', 'c');
            if ($handle === false) {
                return null;
            }
            if (!flock($handle, LOCK_EX)) {
                fclose($handle);
                return null;
            }
            return $handle;
        } catch (\Throwable) {
            return null;
        }
    }

    /** @param resource|null $handle */
    private function releaseBackupLock($handle): void
    {
        if (!is_resource($handle)) {
            return;
        }
        try {
            flock($handle, LOCK_UN);
            fclose($handle);
        } catch (\Throwable) {
            // nothing useful to do; the OS releases the lock with the process
        }
    }

    /**
     * Keep only the most recent automatic backups, newest first.
     *
     * Only files matching the generated `backup_*.zip` name are considered, so
     * anything an administrator dropped in the directory by hand is left alone,
     * and the backup just written is never a candidate for deletion.
     *
     * The count comes from `backup.retention_count` (0 disables the rotation
     * entirely, for setups that archive elsewhere); the default keeps enough
     * history to roll back several releases without unbounded growth.
     */
    private function pruneOldBackups(string $justWritten): void
    {
        try {
            $keep = self::DEFAULT_RETENTION;
            try {
                $configured = (new SettingsRepository($this->db))->get('backup', 'retention_count', (string) self::DEFAULT_RETENTION);
                if (is_string($configured) && $configured !== '' && ctype_digit($configured)) {
                    $keep = (int) $configured;
                }
            } catch (\Throwable) {
                // settings unreachable: fall back to the default rather than skip
            }
            if ($keep <= 0) {
                return;
            }

            // One pool across BOTH formats, because listBackups() shows them as
            // one list sorted by date: rotating them separately would let the
            // operator watch a recent entry vanish while an older one survives.
            $entries = [];
            foreach (glob($this->backupPath . '/backup_*.zip') ?: [] as $file) {
                if (!is_file($file) || realpath($file) === realpath($justWritten)) {
                    continue;
                }
                if (preg_match(self::GENERATED_NAME_PATTERN, basename($file)) !== 1) {
                    continue; // hand-placed archive: never a rotation candidate
                }
                $entries[$file] = (int) filemtime($file);
            }
            foreach (glob($this->backupPath . '/update_*', GLOB_ONLYDIR) ?: [] as $dir) {
                // A symlink must never be a rotation candidate: deleteDirectory()
                // would unlink the link, but a link is not something this class
                // wrote and not ours to reclaim.
                if (is_link($dir) || !is_dir($dir)) {
                    continue;
                }
                if (preg_match(self::LEGACY_DIR_PATTERN, basename($dir)) !== 1) {
                    continue; // hand-placed directory: never a rotation candidate
                }
                // A generated legacy backup IS its database.sql — that is the
                // whole content of the format. A directory carrying the name but
                // not the dump is something else wearing our shape, and this
                // rotation deletes recursively: reclaiming only what we can show
                // we wrote is worth one directory listing per candidate. The dump
                // must be the ONLY entry — a note or a file an operator dropped
                // beside it would otherwise be deleted along with the backup.
                if (!self::isLegacyBackupDirectory($dir)) {
                    continue;
                }
                $entries[$dir] = (int) filemtime($dir);
            }
            arsort($entries);

            // Only a newly written automatic backup occupies a retention slot.
            $automatic = preg_match(self::GENERATED_NAME_PATTERN, basename($justWritten)) === 1;
            $slots = max(0, $keep - ($automatic ? 1 : 0));
            $stale = array_slice(array_keys($entries), $slots);
            $removed = 0;
            $removedLegacy = 0;
            foreach ($stale as $path) {
                if (is_dir($path)) {
                    if ($this->deleteDirectory($path)) {
                        $removed++;
                        $removedLegacy++;
                    }
                    continue;
                }
                // nosemgrep: php.lang.security.unlink-use.unlink-use -- glob-matched backup_*.zip under storage/backups, not user input
                if (@unlink($path)) {
                    $removed++;
                }
            }
            if ($removed > 0) {
                SecureLogger::info('BackupManager: rotated old backups', [
                    'removed' => $removed,
                    'legacy_dirs' => $removedLegacy,
                    'kept' => $keep,
                ]);
            }
        } catch (\Throwable $e) {
            SecureLogger::warning('BackupManager: backup rotation failed', ['error' => $e->getMessage()]);
        }
    }

    /** True only for a directory whose sole entry is a database.sql file. */
    private static function isLegacyBackupDirectory(string $dir): bool
    {
        $entries = @scandir($dir);
        if ($entries === false) {
            return false;
        }
        $entries = array_values(array_diff($entries, ['.', '..']));
        return $entries === ['database.sql'] && is_file($dir . '/database.sql');
    }

    /**
     * Extract the origin encoded in a generated backup filename's suffix. Falls back to
     * ORIGIN_AUTO for names without a recognized suffix, which is correct both for the
     * automatic shape and for archives written before origins existed.
     */
    private static function originFromName(string $name): string
    {
        if (preg_match('/^backup_\\d{4}-\\d{2}-\\d{2}_\\d{6}_[0-9a-f]{6}_([a-z]+)\\.zip$/', $name, $m) === 1) {
            return in_array($m[1], [self::ORIGIN_MANUAL, self::ORIGIN_SAFETY, self::ORIGIN_UPLOAD], true) ? $m[1] : self::ORIGIN_AUTO;
        }
        return self::ORIGIN_AUTO;
    }

    /** Human date label, with any origin suffix stripped out of it. */
    private static function backupDateLabel(string $name): string
    {
        $base = pathinfo($name, PATHINFO_FILENAME);
        $base = preg_replace('/_(?:' . self::ORIGIN_MANUAL . '|' . self::ORIGIN_SAFETY . '|' . self::ORIGIN_UPLOAD . ')$/', '', $base) ?? $base;
        return str_replace(['backup_', '_'], ['', ' '], $base);
    }

    /**
     * List every backup found in storage/backups: new ZIP archives (reading scope/origin from
     * their manifest, falling back to the filename) plus legacy update_* directories (DB-only,
     * pre-0.7.x layout), sorted newest first.
     *
     * @return array<int, array{name: string, path: string, size: int, date: string, contents: string, origin: string, created_at: int}>
     */
    public function listBackups(): array
    {
        $backups = [];
        if (!is_dir($this->backupPath)) {
            return $backups;
        }

        // New ZIP backups.
        foreach (glob($this->backupPath . '/backup_*.zip') ?: [] as $file) {
            $name = basename($file);
            $manifest = $this->readManifestFromZip($file);
            $backups[] = [
                'name' => $name,
                'path' => $file,
                'size' => (int) filesize($file),
                'date' => self::backupDateLabel($name),
                'contents' => (string) ($manifest['scope'] ?? 'full'),
                // The name wins for uploads, and only for them: an uploaded
                // archive carries the manifest of ANOTHER installation, which
                // would claim 'auto' and hand a restore point to the rotation.
                // Everywhere else the manifest is the source and the name the
                // fallback — archives written before origins existed carry
                // neither, and default to auto, which is what they were.
                'origin' => self::originFromName($name) === self::ORIGIN_UPLOAD
                    ? self::ORIGIN_UPLOAD
                    : (string) ($manifest['origin'] ?? self::originFromName($name)),
                'created_at' => (int) filemtime($file),
            ];
        }

        // Legacy directory backups (DB only).
        foreach (glob($this->backupPath . '/update_*', GLOB_ONLYDIR) ?: [] as $dir) {
            $name = basename($dir);
            $dbFile = $dir . '/database.sql';
            $backups[] = [
                'name' => $name,
                'path' => $dir,
                'size' => is_file($dbFile) ? (int) filesize($dbFile) : 0,
                'date' => str_replace(['update_', '_'], ['', ' '], $name),
                'contents' => 'db',
                'origin' => self::ORIGIN_AUTO,
                'created_at' => (int) filemtime($dir),
            ];
        }

        usort($backups, fn($a, $b) => $b['created_at'] <=> $a['created_at']);
        return $backups;
    }

    /**
     * @return array{success: bool, error: string|null}
     */
    public function deleteBackup(string $name): array
    {
        $target = $this->resolveBackup($name);
        if ($target === null) {
            return ['success' => false, 'error' => __('Backup non trovato')];
        }
        try {
            if (is_dir($target)) {
                $deleted = $this->deleteDirectory($target);
            } else {
                // nosemgrep: php.lang.security.unlink-use.unlink-use -- $target validated by resolveBackup() (no traversal, realpath under storage/backups)
                $deleted = @unlink($target);
            }
            if (!$deleted) {
                return ['success' => false, 'error' => __('Impossibile eliminare il backup. Verifica i permessi e riprova.')];
            }
            return ['success' => true, 'error' => null];
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * @return array{success: bool, path: string|null, filename: string|null, mime: string|null, error: string|null}
     */
    public function getDownloadPath(string $name): array
    {
        $target = $this->resolveBackup($name);
        if ($target === null) {
            return ['success' => false, 'path' => null, 'filename' => null, 'mime' => null, 'error' => __('File backup non trovato')];
        }
        if (is_dir($target)) {
            // Legacy backup: serve the raw database.sql.
            $sql = $target . '/database.sql';
            if (!is_file($sql)) {
                return ['success' => false, 'path' => null, 'filename' => null, 'mime' => null, 'error' => __('File backup non trovato')];
            }
            return ['success' => true, 'path' => $sql, 'filename' => $name . '.sql', 'mime' => 'application/sql', 'error' => null];
        }
        return ['success' => true, 'path' => $target, 'filename' => $name, 'mime' => 'application/zip', 'error' => null];
    }

    // ---------------------------------------------------------------------
    // Restore
    // ---------------------------------------------------------------------

    /**
     * Restore a stored backup (DB + files). Creates a safety backup first.
     *
     * @return array{success: bool, safety_backup: string|null, error: string|null, partial?: bool, restored_phase?: string}
     */
    public function restoreFromBackup(string $name): array
    {
        $target = $this->resolveBackup($name);
        if ($target === null || is_dir($target)) {
            // Legacy DB-only dirs are not restorable through this path.
            return ['success' => false, 'safety_backup' => null, 'error' => __('Backup non valido per il ripristino')];
        }
        return $this->restoreZip($target);
    }

    /**
     * Validate and restore an already-moved uploaded backup ZIP at $tmpPath.
     * The caller (controller) is responsible for moving the HTTP upload to
     * $tmpPath (e.g. Slim's UploadedFile::moveTo) before calling this.
     *
     * @return array{success: bool, safety_backup: string|null, error: string|null, partial?: bool, restored_phase?: string}
     */
    public function restoreFromUploadedZip(string $tmpPath, int $size): array
    {
        if ($tmpPath === '' || !is_file($tmpPath)) {
            return ['success' => false, 'safety_backup' => null, 'error' => __('Nessun file caricato')];
        }
        if ($size > self::MAX_UPLOAD_BYTES) {
            return ['success' => false, 'safety_backup' => null, 'error' => __('File di backup troppo grande')];
        }

        // Must be a readable ZIP carrying a manifest + database.sql.
        $probe = new ZipArchive();
        if ($probe->open($tmpPath) !== true || $probe->locateName('manifest.json') === false || $probe->locateName('database.sql') === false) {
            if ($probe->filename !== '') {
                $probe->close();
            }
            return ['success' => false, 'safety_backup' => null, 'error' => __('Archivio di backup non valido')];
        }
        $probe->close();

        // Move the upload into the backups dir so restoreZip works on a stable path.
        if (!is_dir($this->backupPath) && !@mkdir($this->backupPath, 0755, true) && !is_dir($this->backupPath)) {
            return ['success' => false, 'safety_backup' => null, 'error' => __('Impossibile creare directory di backup')];
        }
        // Same naming scheme as createBackup() so the uploaded archive is listed
        // and deletable like any other backup; the random suffix avoids the
        // same-second collision a plain timestamp would allow.
        $dest = $this->backupPath . '/' . self::backupFileName(date('Y-m-d_His'), self::ORIGIN_UPLOAD);
        if (!@rename($tmpPath, $dest) && !@copy($tmpPath, $dest)) {
            return ['success' => false, 'safety_backup' => null, 'error' => __('Impossibile salvare il file caricato')];
        }
        return $this->restoreZip($dest);
    }

    /**
     * True from the instant the import may have executed its first DROP TABLE
     * until it has finished.
     *
     * MySQL cannot roll back DDL, so between those two points the database is
     * neither the one the site was serving nor the one the archive describes.
     * Two things must follow from that and neither did: the outcome has to say
     * so, and the site must stay closed. An interrupted restore reported as an
     * ordinary failure invites the operator to retry into the wreckage, and the
     * maintenance flag was being lifted on the way out — including by the
     * fatal-error shutdown handler, which is exactly the case this describes.
     */
    private bool $databaseReplacementStarted = false;

    /**
     * Entry point for both restore paths (stored backup + uploaded ZIP).
     *
     * Mirrors Updater::performUpdate's protection: the import drops and
     * recreates every table, so (a) two restores — or a restore and an
     * update — must never interleave DDL (the SHARED storage/cache/update.lock
     * serializes them), and (b) concurrent user requests must get the
     * maintenance page instead of hitting half-dropped tables. The front
     * controller's maintenance allowlist (/admin/updates) keeps the restore
     * endpoints and the admin polling UI reachable while the flag is up.
     *
     * Note: the updater's own pre-update backup (Updater → createBackup) does
     * NOT go through here, so taking the shared lock cannot deadlock it.
     *
     * @return array{success: bool, safety_backup: string|null, error: string|null, partial?: bool, restored_phase?: string}
     */
    private function restoreZip(string $zipPath): array
    {
        $lockFile = $this->rootPath . '/storage/cache/update.lock';
        $lockDir = dirname($lockFile);
        if (!is_dir($lockDir)) {
            @mkdir($lockDir, 0755, true);
        }
        $lockHandle = @fopen($lockFile, 'c');
        if ($lockHandle === false) {
            return ['success' => false, 'safety_backup' => null, 'error' => __('Impossibile creare il file di lock per l\'aggiornamento')];
        }
        if (!flock($lockHandle, LOCK_EX | LOCK_NB)) {
            fclose($lockHandle);
            return ['success' => false, 'safety_backup' => null, 'error' => __('Un ripristino o aggiornamento è già in corso. Riprova tra poco.')];
        }
        ftruncate($lockHandle, 0);
        fwrite($lockHandle, (string) getmypid());
        fflush($lockHandle);

        // The import must not be aborted mid-DDL by PHP timeout or a client
        // disconnect (same rationale as Updater::performUpdate).
        set_time_limit(0);
        ignore_user_abort(true);

        $maintenanceFile = $this->rootPath . '/storage/.maintenance';
        // Safety net: a fatal error mid-restore must not leave the site locked
        // in maintenance (the front controller's 30-minute staleness fallback
        // remains the last resort). Mirrors Updater's shutdown handler.
        // NOT static, and conditional: the handler exists so a fatal error
        // BEFORE anything was touched cannot leave the site locked out. Once
        // the import may have started replacing tables the opposite is true —
        // lifting the flag then reopens the site on a half-replaced database,
        // which is the worst of the two outcomes and the one nobody chose.
        register_shutdown_function(function () use ($maintenanceFile): void {
            $error = error_get_last();
            if ($error === null || !in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
                return;
            }
            if ($this->databaseReplacementStarted) {
                SecureLogger::error(
                    '[BackupManager] Fatal error during the database replacement; maintenance mode is left ON '
                    . 'because the database is in an unknown state'
                );
                return;
            }
            if (file_exists($maintenanceFile)) {
                // nosemgrep: php.lang.security.unlink-use.unlink-use -- internal maintenance flag under storage/, not user input
                @unlink($maintenanceFile);
            }
        });

        // Quiesce the site for the WHOLE destructive window (safety backup
        // included) — written before any mutation, removed in finally on every
        // exit path (success, plain failure, and the dbImported/partial path).
        // Inside the try so a failure to arm the flag aborts cleanly: the
        // finally below still releases the flock, and the catch keeps the
        // array-return contract instead of leaking the exception. (#167 review)
        $outcome = null;
        try {
            $this->enterRestoreMaintenanceMode($maintenanceFile);
            $outcome = $this->doRestoreZip($zipPath);
            return $outcome;
        } catch (\Throwable $e) {
            $outcome = ['success' => false, 'safety_backup' => null, 'error' => $e->getMessage()];
            return $outcome;
        } finally {
            // Reopen the site only when the database is whole: either the
            // restore finished, or it failed without ever starting to replace
            // anything. An import that began and did not finish keeps the flag,
            // because what is behind it is not a library catalogue any more.
            $incomplete = ($outcome['restored_phase'] ?? '') === 'database_incomplete';
            if (!$incomplete && file_exists($maintenanceFile)) {
                // nosemgrep: php.lang.security.unlink-use.unlink-use -- internal maintenance flag under storage/, not user input
                @unlink($maintenanceFile);
            }
            if ($incomplete) {
                // Replace the "try again in a few minutes" text: it is not true
                // any more, and the operator reading the page has one specific
                // thing to do.
                @file_put_contents($maintenanceFile, json_encode([
                    'time' => time(),
                    'sticky' => true,
                    'message' => __('Ripristino interrotto: il database è incompleto. Ripristina il backup di sicurezza prima di riaprire il sito.'),
                ]), LOCK_EX);
                SecureLogger::error(
                    '[BackupManager] Restore left the database incomplete; maintenance mode stays ON until an '
                    . 'operator restores the safety backup: ' . (string) ($outcome['safety_backup'] ?? 'none')
                );
            }
            flock($lockHandle, LOCK_UN);
            fclose($lockHandle);
            // Keep the shared lock inode persistent. Unlinking after unlock can
            // delete a subsequent updater/restore request's lock path.
        }
    }

    /**
     * Write the maintenance flag enforced by the front controller (same JSON
     * shape as Updater::enableMaintenanceMode, which is private to Updater).
     */
    private function enterRestoreMaintenanceMode(string $maintenanceFile): void
    {
        $dir = dirname($maintenanceFile);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException(__('Impossibile attivare la modalità manutenzione per il ripristino'));
        }
        // Fail loud: if the flag can't be written the restore must NOT proceed,
        // otherwise visitors hit the site mid DROP/CREATE. (#167 review)
        // 'sticky' switches off the 30-minute staleness net in public/index.php.
        // That net exists for an update that died and left the flag behind, and
        // it is right for one — but a restore is the one operation where
        // reopening on a timer is the wrong answer: past the first DROP TABLE
        // the database may be half old and half new, and thirty minutes is a
        // plausible length for a large import, not evidence that it finished.
        // The flag is cleared by the finally below on every outcome except the
        // one where the database really was left incomplete.
        $written = @file_put_contents($maintenanceFile, json_encode([
            'time' => time(),
            'sticky' => true,
            'message' => __('Ripristino in corso. Riprova tra qualche minuto.'),
        ]), LOCK_EX);
        if ($written === false) {
            throw new \RuntimeException(__('Impossibile attivare la modalità manutenzione per il ripristino'));
        }
    }

    /**
     * @return array{success: bool, safety_backup: string|null, error: string|null, partial?: bool, restored_phase?: string}
     */
    private function doRestoreZip(string $zipPath): array
    {
        $sqlTmp = null;
        $stagingDir = null;
        $safetyName = null;
        $dbImported = false;
        // Per restore, not per object: a second restore through the same
        // instance would otherwise inherit the first one's verdict and report
        // an untouched database as half-replaced.
        $this->databaseReplacementStarted = false;
        try {
            // 1. Safety backup of the current state (always full) — the rollback
            //    path, since MySQL DDL can't run inside a transaction.
            $safety = $this->createBackup('full', self::ORIGIN_SAFETY);
            if (!$safety['success']) {
                throw new \RuntimeException(__('Impossibile creare il backup di sicurezza pre-ripristino') . ': ' . (string) $safety['error']);
            }
            $safetyName = $safety['name'];

            $zip = new ZipArchive();
            if ($zip->open($zipPath) !== true) {
                throw new \RuntimeException(__('Impossibile aprire l\'archivio di backup'));
            }

            try {
                // Validate the manifest before touching anything.
                $manifestRaw = $zip->getFromName('manifest.json');
                $manifest = $manifestRaw !== false ? json_decode($manifestRaw, true) : null;
                if (!is_array($manifest) || ($manifest['app'] ?? '') !== 'Pinakes') {
                    throw new \RuntimeException(__('Archivio di backup non valido'));
                }
                $expectedSha = is_string($manifest['database_sha256'] ?? null) ? $manifest['database_sha256'] : '';

                // Cumulative decompressed-size budget SHARED by database.sql
                // and every files/* entry (zip-bomb guard, enforced per chunk
                // inside copyStreamCapped — never reset between entries).
                $totalDecompressed = 0;

                // 2. Stream database.sql to a temp file (never the whole dump in
                //    memory) so we can hash-verify it before importing.
                $sqlTmp = (string) tempnam(sys_get_temp_dir(), 'pk_restore_');
                $this->streamEntryToFile($zip, 'database.sql', $sqlTmp, $totalDecompressed);

                // 3. Extract the uploaded files to STAGING first. This is the
                //    failure-prone step (decompression + I/O per file); doing it
                //    BEFORE the irreversible DB import shrinks the inconsistency
                //    window to the fast staging→live promotion at the end.
                $stagingDir = $this->makeStagingDir();
                $this->extractFilesSafely($zip, $stagingDir, $totalDecompressed);
            } finally {
                $zip->close();
            }

            // 4. Import the DB (hash-verified inside). importDatabase() raises
            //    $databaseReplacementStarted itself, once its own preconditions
            //    have passed and the first DROP TABLE is imminent — that is the
            //    only place that knows where "whole" ends.
            $this->importDatabase($sqlTmp, $expectedSha);
            // The live DB is now the restored one — any later failure is a
            // PARTIAL restore, not a no-op, and must be reported as such.
            $dbImported = true;
            // nosemgrep: php.lang.security.unlink-use.unlink-use -- tempnam()-generated temp dump path, not user input
            @unlink($sqlTmp);
            $sqlTmp = null;

            // 5. Promote staged files over the live upload roots (fast moves).
            $this->promoteStagedFiles($stagingDir);
            $this->removeDir($stagingDir);
            $stagingDir = null;

            return ['success' => true, 'safety_backup' => $safetyName, 'error' => null];
        } catch (\Throwable $e) {
            if ($sqlTmp !== null && is_file($sqlTmp)) {
                // nosemgrep: php.lang.security.unlink-use.unlink-use -- tempnam()-generated temp path, not user input
                @unlink($sqlTmp);
            }
            if ($stagingDir !== null && is_dir($stagingDir)) {
                $this->removeDir($stagingDir);
            }
            if ($dbImported) {
                // The DB was already replaced; only file promotion failed. Signal
                // a partial restore so the caller does NOT report a clean no-op
                // failure (which could prompt a destructive retry).
                return [
                    'success' => false,
                    'partial' => true,
                    'restored_phase' => 'database',
                    'safety_backup' => $safetyName,
                    'error' => $e->getMessage(),
                ];
            }
            if ($this->databaseReplacementStarted) {
                // The import started and did not finish: the database holds an
                // unknown mixture of both versions. This is a DIFFERENT outcome
                // from the one above — there the data is whole and only the
                // uploaded files are stale — and the operator has to be told
                // which, because only this one requires restoring the safety
                // backup before the site can serve anything.
                return [
                    'success' => false,
                    'partial' => true,
                    'restored_phase' => 'database_incomplete',
                    'safety_backup' => $safetyName,
                    // The operator reads this string, and what it has to convey
                    // is not the SQL error but what to do next. The site is
                    // closed and stays closed until someone acts.
                    'error' => __('Il ripristino si è interrotto mentre sostituiva il database, che ora è incompleto. Il sito resta in manutenzione: ripristina il backup di sicurezza prima di riaprirlo.')
                        . ' (' . $e->getMessage() . ')',
                ];
            }
            return ['success' => false, 'safety_backup' => $safetyName, 'error' => $e->getMessage()];
        }
    }

    /**
     * Stream a single ZIP entry to a file without loading it into memory.
     * Subject to the shared cumulative decompressed-size budget (zip-bomb
     * guard) and the fail-loud I/O contract of copyStreamCapped().
     */
    private function streamEntryToFile(ZipArchive $zip, string $entry, string $dest, int &$totalDecompressed): void
    {
        $in = $zip->getStream($entry);
        if ($in === false) {
            throw new \RuntimeException(__('Database mancante nel backup'));
        }
        $out = fopen($dest, 'w');
        if ($out === false) {
            fclose($in);
            throw new \RuntimeException(__('Impossibile aprire file di backup per scrittura'));
        }
        $this->copyStreamCapped($in, $out, $totalDecompressed, $entry, $dest);
        fclose($in);
        fclose($out);
    }

    /**
     * Chunked copy of a ZIP entry stream to a local file, replacing the old
     * unbounded/unchecked stream_copy_to_stream():
     *
     * - Zip-bomb guard: the SHARED cumulative $totalDecompressed budget is
     *   incremented per 1 MiB chunk and the copy aborts the moment it exceeds
     *   MAX_RESTORE_DECOMPRESSED_BYTES — bounding bytes-on-disk to the cap
     *   plus one chunk instead of one full (arbitrarily large) entry.
     * - Fail-loud I/O contract: fread() === false and a short/failed fwrite()
     *   (e.g. disk full) are hard failures — a truncated file must never be
     *   staged and later promoted over the live roots as a "successful"
     *   restore.
     *
     * On every failure path both handles are closed and the partial $target
     * is removed before throwing. Zero-byte entries terminate cleanly via
     * feof().
     *
     * @param resource $in                ZIP entry stream
     * @param resource $out               destination file handle
     * @param int      $totalDecompressed cumulative budget, shared across entries
     * @param string   $what              entry label for the error message
     * @param string   $target            destination path, unlinked on failure
     */
    private function copyStreamCapped($in, $out, int &$totalDecompressed, string $what, string $target): void
    {
        while (!feof($in)) {
            $chunk = fread($in, 1048576);
            if ($chunk === false) {
                fclose($in);
                fclose($out);
                // nosemgrep: php.lang.security.unlink-use.unlink-use -- partial staging/temp file created by this restore, not user input
                @unlink($target);
                throw new \RuntimeException(__('Errore durante il ripristino dei file') . ': ' . $what);
            }
            if ($chunk === '') {
                continue; // EOF: the feof() loop condition terminates next pass
            }
            $totalDecompressed += strlen($chunk);
            if ($totalDecompressed > self::MAX_RESTORE_DECOMPRESSED_BYTES) {
                fclose($in);
                fclose($out);
                // nosemgrep: php.lang.security.unlink-use.unlink-use -- partial staging/temp file created by this restore, not user input
                @unlink($target);
                throw new \RuntimeException(__('Archivio di backup non valido: dimensione decompressa eccessiva'));
            }
            if (fwrite($out, $chunk) !== strlen($chunk)) {
                fclose($in);
                fclose($out);
                // nosemgrep: php.lang.security.unlink-use.unlink-use -- partial staging/temp file created by this restore, not user input
                @unlink($target);
                throw new \RuntimeException(__('Errore durante il ripristino dei file') . ': ' . $what);
            }
        }
    }

    private function makeStagingDir(): string
    {
        $dir = sys_get_temp_dir() . '/pk_stage_' . bin2hex(random_bytes(6));
        if (!@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException(__('Impossibile creare directory di backup'));
        }
        return $dir;
    }

    /**
     * Move every staged upload file over its live counterpart. Merge-overwrite:
     * files present in the backup replace live ones; live files absent from the
     * backup are left untouched.
     */
    private function promoteStagedFiles(string $stagingDir): void
    {
        foreach (self::FILE_ROOTS as $rel) {
            $stageBase = $stagingDir . '/' . $rel;
            if (!is_dir($stageBase)) {
                continue;
            }
            $liveBase = $this->rootPath . '/' . $rel;
            if (!is_dir($liveBase) && !@mkdir($liveBase, 0755, true) && !is_dir($liveBase)) {
                throw new \RuntimeException(__('Errore durante il ripristino dei file') . ': ' . $rel);
            }
            /** @var \RecursiveIteratorIterator<\RecursiveDirectoryIterator> $it */
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($stageBase, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::SELF_FIRST
            );
            foreach ($it as $item) {
                $rl = $it->getSubPathName();
                $target = $liveBase . '/' . $rl;
                if ($item->isDir()) {
                    if (!is_dir($target) && !@mkdir($target, 0755, true) && !is_dir($target)) {
                        throw new \RuntimeException(__('Errore durante il ripristino dei file') . ': ' . $rl);
                    }
                    continue;
                }
                if (is_link($target)) {
                    // Writing over a symlink would escape the live root, but
                    // silently skipping leaves the file missing AFTER the DB
                    // was already imported, while doRestoreZip still reports
                    // success. Fail loud so this surfaces as a partial
                    // restore instead. (#167 review)
                    throw new \RuntimeException(__('Errore durante il ripristino dei file') . ': ' . __('la destinazione è un link simbolico') . ': ' . $target);
                }
                if (!@rename($item->getPathname(), $target) && !@copy($item->getPathname(), $target)) {
                    throw new \RuntimeException(__('Errore durante il ripristino dei file') . ': ' . $rl);
                }
                @chmod($target, 0644);
            }
        }
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        /** @var \RecursiveIteratorIterator<\RecursiveDirectoryIterator> $it */
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                // nosemgrep: php.lang.security.unlink-use.unlink-use -- staging temp dir under sys_get_temp_dir(), not user input
                @unlink($item->getPathname());
            }
        }
        @rmdir($dir);
    }

    // ---------------------------------------------------------------------
    // Internals
    // ---------------------------------------------------------------------

    /**
     * The columns of $table a restore may write, in declaration order.
     *
     * Generated columns are excluded: MySQL and MariaDB both reject an INSERT
     * that supplies a value for one ("The value specified for generated column
     * … is not allowed"), and the value is reproduced by the database from the
     * expression the dumped CREATE TABLE already carries, so nothing is lost.
     * GENERATION_EXPRESSION is the portable test — EXTRA also says
     * DEFAULT_GENERATED for an ordinary DEFAULT CURRENT_TIMESTAMP, which is not
     * a generated column and must keep being written.
     *
     * A probe that fails returns every column rather than none: the dump is
     * then exactly what it was before this method existed, which is wrong only
     * for a table that has a generated column — never silently empty.
     *
     * @return list<string>
     */
    private function insertableColumns(string $table): array
    {
        $columns = [];
        // Whether the catalogue ANSWERED, as opposed to returning nothing.
        // The two are not the same thing and the difference decides whether an
        // empty list is a fact or a failure — see the note below.
        $probed = false;
        try {
            $stmt = $this->db->prepare(
                'SELECT COLUMN_NAME FROM information_schema.COLUMNS
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?
                    AND (GENERATION_EXPRESSION IS NULL OR GENERATION_EXPRESSION = \'\')
                  ORDER BY ORDINAL_POSITION'
            );
            if ($stmt === false) {
                throw new \RuntimeException($this->db->error);
            }
            $stmt->bind_param('s', $table);
            $stmt->execute();
            $result = $stmt->get_result();
            $probed = true;
            while ($result instanceof \mysqli_result && ($row = $result->fetch_row())) {
                $columns[] = (string) $row[0];
            }
            $stmt->close();
        } catch (\Throwable $e) {
            SecureLogger::warning(
                "[BackupManager] Could not read the column list of {$table} from information_schema: "
                . $e->getMessage()
            );
            $probed = false;
            $columns = [];
        }

        if ($probed) {
            // Authoritative. An empty list here means the table really has no
            // column that can be written — every one of them is generated —
            // which dumpDatabaseTo() handles by emitting no INSERT at all.
            return $columns;
        }

        // information_schema was unreadable. SHOW COLUMNS answers from the open
        // connection and its Extra field names a generated column, so the same
        // distinction survives the fallback. "DEFAULT_GENERATED" is an ordinary
        // DEFAULT CURRENT_TIMESTAMP and must NOT be excluded — it contains the
        // word, which is exactly how this check gets written wrong.
        try {
            $describe = $this->db->query("SHOW COLUMNS FROM `{$table}`");
            if ($describe === false) {
                throw new \RuntimeException($this->db->error);
            }
            while ($describe instanceof \mysqli_result && ($row = $describe->fetch_assoc())) {
                $extra = strtoupper((string) ($row['Extra'] ?? ''));
                if (str_contains($extra, 'VIRTUAL GENERATED') || str_contains($extra, 'STORED GENERATED')) {
                    continue;
                }
                $columns[] = (string) $row['Field'];
            }
            if ($describe instanceof \mysqli_result) {
                $describe->free();
            }
        } catch (\Throwable $e) {
            // NOT an empty list. Returning one would make dumpDatabaseTo() skip
            // the table and write an archive that restores it empty, with no
            // error anywhere — a backup that looks complete and has lost a
            // table. A backup that cannot be trusted must not be produced.
            throw new \RuntimeException(
                sprintf(__('Errore nella lettura delle colonne della tabella %s'), $table) . ': ' . $e->getMessage()
            );
        }

        if ($columns === []) {
            throw new \RuntimeException(
                sprintf(__('Errore nella lettura delle colonne della tabella %s'), $table)
                . ': ' . __('nessuna colonna leggibile')
            );
        }

        return $columns;
    }

    /**
     * Dump every table to $filepath (DROP/CREATE/INSERT). Returns the table count.
     *
     * Binary columns are NOT supported by this dump path: every value is emitted
     * as a single-quoted, real_escape_string()-escaped text literal (no _binary
     * or hex literal), so any BLOB/BINARY bytes would be corrupted on a
     * backup/restore round-trip. The schema is text/numeric/datetime only —
     * adding a binary column requires changing this serialization first.
     */
    private function dumpDatabaseTo(string $filepath): int
    {
        $handle = fopen($filepath, 'w');
        if ($handle === false) {
            throw new \RuntimeException(__('Impossibile aprire file di backup per scrittura'));
        }

        // Consistent point-in-time snapshot (InnoDB): every table and trigger is
        // read from one transaction, so concurrent writes can't produce a dump
        // with inconsistent relations between loans, copies and users.
        $this->db->query('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $this->db->query('START TRANSACTION WITH CONSISTENT SNAPSHOT');
        $snapshotOpen = true;

        try {
            $tables = [];
            $result = $this->db->query('SHOW TABLES');
            if ($result === false) {
                throw new \RuntimeException(__('Errore nel recupero delle tabelle') . ': ' . $this->db->error);
            }
            while ($row = $result->fetch_row()) {
                $tables[] = (string) $row[0];
            }
            $result->free();

            fwrite($handle, "-- Pinakes Database Backup\n");
            fwrite($handle, '-- Generated: ' . date('Y-m-d H:i:s') . "\n");
            fwrite($handle, '-- Version: ' . $this->getCurrentVersion() . "\n");
            fwrite($handle, '-- Tables: ' . count($tables) . "\n\n");
            fwrite($handle, "SET FOREIGN_KEY_CHECKS=0;\n\n");

            foreach ($tables as $table) {
                if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $table)) {
                    continue;
                }
                $createResult = $this->db->query("SHOW CREATE TABLE `{$table}`");
                if ($createResult === false) {
                    throw new \RuntimeException(sprintf(__('Errore nel recupero struttura tabella %s'), $table) . ': ' . $this->db->error);
                }
                $createRow = $createResult->fetch_row();
                $createResult->free();

                fwrite($handle, "DROP TABLE IF EXISTS `{$table}`;\n");
                fwrite($handle, ((string) ($createRow[1] ?? '')) . ";\n\n");

                // Only the columns a restore is allowed to write. MySQL refuses
                // an INSERT that supplies a value for a generated column, and
                // `SELECT *` returns them like any other — so a table with one
                // produced a dump that could be created but never imported. The
                // database recomputes them from the definition the CREATE TABLE
                // above already carries. Naming the columns also frees the
                // restore from depending on their order.
                $columns = $this->insertableColumns($table);
                if ($columns === []) {
                    // A table made only of generated columns cannot be written
                    // to at all; there is nothing to restore and an INSERT with
                    // an empty column list is not valid SQL.
                    fwrite($handle, "\n");
                    continue;
                }
                $columnList = '`' . implode('`, `', $columns) . '`';

                $this->db->real_query("SELECT {$columnList} FROM `{$table}`");
                $dataResult = $this->db->use_result();
                if ($dataResult === false) {
                    throw new \RuntimeException(sprintf(__('Errore nel recupero dati tabella %s'), $table) . ': ' . $this->db->error);
                }
                while ($row = $dataResult->fetch_assoc()) {
                    // Schema invariant: no BLOB/BINARY columns — real_escape_string quoting is safe for all text/numeric/datetime types.
                    $values = array_map(function ($value): string {
                        return $value === null ? 'NULL' : "'" . $this->db->real_escape_string((string) $value) . "'";
                    }, $row);
                    fwrite($handle, "INSERT INTO `{$table}` ({$columnList}) VALUES (" . implode(', ', $values) . ");\n");
                }
                $dataResult->free();
                fwrite($handle, "\n");
            }

            // Triggers — emitted AFTER the tables (DROP TABLE drops their triggers)
            // so loan/expiry invariants survive a restore. DELIMITER markers let the
            // mysql CLI import recreate the multi-statement BEGIN..END body; the PHP
            // fallback parses the same markers.
            $this->dumpTriggers($handle);

            fwrite($handle, "SET FOREIGN_KEY_CHECKS=1;\n");
            $this->db->commit();
            $snapshotOpen = false;
            return count($tables);
        } finally {
            if ($snapshotOpen) {
                @$this->db->rollback();
            }
            if (is_resource($handle)) {
                fclose($handle);
            }
        }
    }

    /**
     * @param resource $handle
     */
    private function dumpTriggers($handle): void
    {
        $res = $this->db->query('SHOW TRIGGERS');
        if (!$res instanceof \mysqli_result) {
            return;
        }
        $names = [];
        while ($row = $res->fetch_assoc()) {
            $names[] = (string) ($row['Trigger'] ?? '');
        }
        $res->free();
        if ($names === []) {
            return;
        }

        fwrite($handle, "-- PINAKES_TRIGGERS\n");
        foreach ($names as $trg) {
            if (!preg_match('/^[a-zA-Z0-9_]+$/', $trg)) {
                continue;
            }
            $ct = $this->db->query("SHOW CREATE TRIGGER `{$trg}`");
            if (!$ct instanceof \mysqli_result) {
                continue;
            }
            $row = $ct->fetch_assoc();
            $ct->free();
            $stmt = (string) ($row['SQL Original Statement'] ?? '');
            if ($stmt === '') {
                continue;
            }
            // Strip the DEFINER clause so the trigger is recreated owned by the
            // user performing the restore. Keeping the original DEFINER would
            // require SUPER/SET_USER_ID when restoring onto a different DB user
            // (e.g. a server migration) and abort the whole import.
            $stmt = (string) preg_replace('/^CREATE\s+DEFINER\s*=\s*(?:`[^`]*`|\S+?)@(?:`[^`]*`|\S+?)\s+TRIGGER/i', 'CREATE TRIGGER', $stmt, 1);
            fwrite($handle, "DROP TRIGGER IF EXISTS `{$trg}`;\n");
            fwrite($handle, "DELIMITER \$\$\n");
            fwrite($handle, $stmt . "\$\$\n");
            fwrite($handle, "DELIMITER ;\n\n");
        }
    }

    /**
     * Import a database.sql dump. Verifies the dump's SHA-256 against the
     * manifest first (a corrupt dump must never be imported, since DDL +
     * multi-statement execution can leave the DB half-destroyed). Imports via
     * the mysql CLI (streams from disk — no whole-dump-in-memory — and honours
     * DELIMITER so triggers are recreated); falls back to a PHP importer when
     * exec() is unavailable.
     */
    private function importDatabase(string $sqlPath, string $expectedSha = ''): void
    {
        if (!is_file($sqlPath) || filesize($sqlPath) === 0) {
            throw new \RuntimeException(__('Dump del database vuoto o illeggibile'));
        }
        if ($expectedSha !== '') {
            $actual = hash_file('sha256', $sqlPath);
            if ($actual === false || !hash_equals($expectedSha, $actual)) {
                throw new \RuntimeException(__('Il backup è corrotto (checksum del database non valido)'));
            }
        }

        // Every check that can reject the dump has now passed. From here the
        // first DROP TABLE may land at any moment, so this — not a line earlier
        // — is where the database stops being whole. Setting it before the
        // checksum would report a corrupt archive, which touched nothing, as a
        // half-replaced database and keep the site closed for no reason.
        $this->databaseReplacementStarted = true;

        if (!$this->importViaCli($sqlPath)) {
            $this->importViaPhp($sqlPath);
        }
    }

    private function execEnabled(): bool
    {
        if (!function_exists('exec')) {
            return false;
        }
        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
        return !in_array('exec', $disabled, true);
    }

    /**
     * Import via the mysql CLI (`mysql … < dump`) — streams from disk (no
     * whole-dump-in-memory) and honours DELIMITER so triggers are recreated.
     * Returns false (so the caller falls back to the PHP importer) when exec()
     * is disabled, the mysql binary can't be located, or the CLI run fails for
     * any reason; the PHP fallback then re-imports cleanly because the dump is
     * fully idempotent: every table is preceded by DROP TABLE IF EXISTS (which
     * also cascades to owned triggers), and the triggers section additionally
     * emits DROP TRIGGER IF EXISTS before each CREATE TRIGGER — so a partial CLI
     * abort leaves no object the fallback cannot cleanly overwrite.
     */
    private function importViaCli(string $sqlPath): bool
    {
        if (!$this->execEnabled()) {
            return false;
        }
        $bin = $this->locateMysqlBinary();
        if ($bin === null) {
            return false;
        }
        $cfg = $this->dbConfig();
        $cnf = (string) tempnam(sys_get_temp_dir(), 'pk_cnf_');
        $lines = "[client]\nuser=\"" . $this->cnfEscape($cfg['user']) . "\"\npassword=\"" . $this->cnfEscape($cfg['pass']) . "\"\n";
        if ($cfg['socket'] !== '') {
            $lines .= "socket=\"" . $this->cnfEscape($cfg['socket']) . "\"\n";
        } else {
            $lines .= "host=\"" . $this->cnfEscape($cfg['host']) . "\"\nport=" . $cfg['port'] . "\n";
        }
        file_put_contents($cnf, $lines);
        @chmod($cnf, 0600);

        // --defaults-extra-file must stay the FIRST option (the client only
        // honours it in that position); the sandbox flag follows it.
        $sandbox = self::clientSandboxOption($this->mysqlHelpText($bin));
        $cmd = escapeshellarg($bin) . ' --defaults-extra-file=' . escapeshellarg($cnf)
            . ($sandbox !== '' ? ' ' . $sandbox : '')
            . ' --default-character-set=utf8mb4 ' . escapeshellarg($cfg['name'])
            . ' < ' . escapeshellarg($sqlPath) . ' 2>&1';
        $out = [];
        $code = 0;
        // nosemgrep: php.lang.security.exec-use.exec-use -- every interpolated value passes through escapeshellarg(); the .cnf holds the password so it never appears on the command line
        exec($cmd, $out, $code);
        if ($code !== 0) {
            // Surface the failure in the audit trail before falling back to the PHP
            // importer; stderr is merged into $out (2>&1). Do NOT log $cmd or $cnf
            // (would leak tempdir/sqlPath). Tail to -900 chars: SecureLogger
            // sanitizeString caps at 1000.
            SecureLogger::warning('[BackupManager] mysql CLI restore failed', [
                'exit_code' => $code,
                'stderr_tail' => mb_substr(trim(implode("\n", $out)), -900),
            ]);
        }
        // nosemgrep: php.lang.security.unlink-use.unlink-use -- tempnam()-generated temp .cnf, not user input
        @unlink($cnf);

        return $code === 0;
    }

    /**
     * The option that stops the mysql client from running its own commands
     * (`system`/`\!`, `tee`, `source`, …) while it reads a dump. A restored
     * archive may come from an upload, and the dump this class writes only ever
     * needs DELIMITER, which both modes still allow.
     *
     * MariaDB clients call it --sandbox; Oracle MySQL 8.4.3+/9.1+ clients can
     * switch off just the shell escape with --system-command=OFF. Older clients
     * know neither, and passing an unknown option would make every restore fail,
     * so the flag is only added when the client's own --help lists it.
     */
    public static function clientSandboxOption(string $helpText): string
    {
        if (preg_match('/^\s*--sandbox\b/m', $helpText) === 1) {
            return '--sandbox';
        }
        if (preg_match('/^\s*--system-command\b/m', $helpText) === 1) {
            return '--system-command=OFF';
        }
        return '';
    }

    private function mysqlHelpText(string $bin): string
    {
        $out = [];
        $code = 0;
        // nosemgrep: php.lang.security.exec-use.exec-use -- $bin is an absolute path from locateMysqlBinary(), escaped
        @exec(escapeshellarg($bin) . ' --no-defaults --help 2>/dev/null', $out, $code);
        return $code === 0 ? implode("\n", $out) : '';
    }

    /**
     * Escape a value for a double-quoted MySQL option-file (.cnf) entry: escape
     * the backslash FIRST, then the double-quote. Single quotes pass through
     * verbatim (option-file format does not treat them specially) — using
     * addslashes() here would wrongly escape single quotes and could double a
     * backslash inside a password, breaking authentication.
     */
    private function cnfEscape(string $v): string
    {
        return str_replace(['\\', '"'], ['\\\\', '\\"'], $v);
    }

    /**
     * Resolve an absolute path to the mysql client. PHP-FPM often runs with a
     * minimal PATH that omits the binary's directory, so checking known install
     * locations is more reliable than relying on exec('mysql') resolving.
     */
    private function locateMysqlBinary(): ?string
    {
        $candidates = [];
        $out = [];
        $code = 0;
        // nosemgrep: php.lang.security.exec-use.exec-use -- constant command, no external input
        @exec('command -v mysql 2>/dev/null', $out, $code);
        if ($code === 0 && isset($out[0]) && $out[0] !== '') {
            $candidates[] = $out[0];
        }
        $candidates = array_merge($candidates, [
            '/opt/homebrew/bin/mysql',
            '/usr/local/bin/mysql',
            '/usr/bin/mysql',
            '/usr/local/mysql/bin/mysql',
            '/bin/mysql',
        ]);
        foreach ($candidates as $bin) {
            if (is_file($bin) && is_executable($bin)) {
                return $bin;
            }
        }
        return null;
    }

    /**
     * Fallback importer (no exec): table/data statements via multi_query on a
     * dedicated connection, then each trigger as a single query() (DELIMITER is
     * a CLI construct mysqli can't use, but a whole trigger body is one query).
     */
    private function importViaPhp(string $sqlPath): void
    {
        // SIZE GUARD — before any DDL runs, so the existing DB is untouched when
        // we bail. The streaming reader below batches a few hundred lines at a
        // time, but the trigger block is still split out in memory and a runaway
        // batch could still pressure the heap; reject up front when the dump is
        // large relative to the PHP memory budget. '-1' (unlimited) skips it.
        $memLimitRaw = trim((string) ini_get('memory_limit'));
        if ($memLimitRaw !== '' && $memLimitRaw !== '-1') {
            $budget = $this->parseMemoryLimit($memLimitRaw);
            $fileSize = (int) (filesize($sqlPath) ?: 0);
            if ($budget > 0 && $fileSize > (int) ($budget * 0.6)) {
                throw new \RuntimeException(__('Backup troppo grande per l\'importazione PHP: installa il client mysql o aumenta memory_limit'));
            }
        }

        $handle = fopen($sqlPath, 'r');
        if ($handle === false) {
            throw new \RuntimeException(__('Dump del database vuoto o illeggibile'));
        }

        // openImportConnection() disarms mysqli's exception reporting, and
        // mysqli_report() is PROCESS-WIDE: left off, it outlives the import and
        // every later query in the request fails silently instead of throwing —
        // including the optional-column probes other components rely on. PHP
        // exposes no getter for the current mode, so the canonical one is
        // restored: MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT is both what
        // ConfigStore::connect() sets and PHP's own default since 8.1.
        try {
            $conn = $this->openImportConnection();
        } catch (\Throwable $e) {
            mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
            fclose($handle);
            throw $e;
        }
        try {
            $conn->autocommit(true);

            // STREAMING line-batch reader. Statements may span multiple physical
            // lines (e.g. CREATE TABLE from SHOW CREATE TABLE); each top-level
            // statement TERMINATES at a physical line ending in ';'. INSERT values
            // are single-line because real_escape_string escapes \n/\r. We therefore
            // flush a batch only at a ';'-terminated line, so a multi-line CREATE
            // TABLE is never split across multi_query() calls. Do NOT change
            // dumpDatabaseTo()'s ";\n" statement terminator without updating this
            // importer. The main phase stops at the '-- PINAKES_TRIGGERS' sentinel,
            // after which the trigger block is parsed the same way as before.
            $batch = '';
            $lineCount = 0;
            $triggersBlock = '';
            $inTriggers = false;

            while (($line = fgets($handle)) !== false) {
                if (!$inTriggers && rtrim($line, "\r\n") === '-- PINAKES_TRIGGERS') {
                    // Flush any pending main statements before switching to trigger
                    // accumulation; the sentinel itself is not part of either block.
                    if (trim($batch) !== '') {
                        $this->flushBatch($conn, $batch);
                    }
                    $batch = '';
                    $lineCount = 0;
                    $inTriggers = true;
                    continue;
                }
                if ($inTriggers) {
                    $triggersBlock .= $line;
                    continue;
                }
                $batch .= $line;
                $lineCount++;
                // Flush only when the threshold is reached AND the current line
                // completes a statement (';'-terminated) — never mid-statement.
                if ($lineCount >= 200 && substr(rtrim($line), -1) === ';') {
                    $this->flushBatch($conn, $batch);
                    $batch = '';
                    $lineCount = 0;
                }
            }
            // Final main-phase flush (when the dump has no trigger block).
            if (!$inTriggers && trim($batch) !== '') {
                $this->flushBatch($conn, $batch);
            }

            foreach ($this->parseTriggerStatements($triggersBlock) as $stmt) {
                if (!$conn->query($stmt)) {
                    throw new \RuntimeException(__('Errore durante il ripristino del database') . ': ' . $conn->error);
                }
            }
            // No explicit commit/rollback: autocommit is on (set above) so every
            // statement is already persisted. A transaction wouldn't help anyway —
            // the dump is DDL-heavy (DROP/CREATE TABLE implicitly commit in MySQL),
            // so it can't be made atomic at the connection level. Atomicity is
            // provided instead by the pre-restore safety backup + the idempotent
            // dump (DROP ... IF EXISTS), and a mid-import failure is surfaced as a
            // partial restore by doRestoreZip().
        } finally {
            $conn->close();
            if (is_resource($handle)) {
                fclose($handle);
            }
            // Re-arm reporting for the rest of the process, whatever happened.
            mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        }
    }

    /**
     * Execute one batch of SQL statements via multi_query() and fully drain its
     * result sets, mirroring the multi_query error handling used elsewhere: any
     * statement error (at submit time or while draining) aborts the restore.
     */
    private function flushBatch(mysqli $conn, string $batch): void
    {
        if (!$conn->multi_query($batch)) {
            throw new \RuntimeException(__('Errore durante il ripristino del database') . ': ' . $conn->error);
        }
        do {
            $res = $conn->store_result();
            if ($res instanceof \mysqli_result) {
                $res->free();
            }
            if (!$conn->more_results()) {
                break;
            }
        } while ($conn->next_result());
        if ($conn->errno !== 0) {
            throw new \RuntimeException(__('Errore durante il ripristino del database') . ': ' . $conn->error);
        }
    }

    /**
     * Convert a PHP memory_limit shorthand ('128M', '1G', '512K', or a plain
     * byte count) to bytes. Returns 0 when it cannot be parsed.
     */
    private function parseMemoryLimit(string $raw): int
    {
        $raw = trim($raw);
        if ($raw === '') {
            return 0;
        }
        if (!preg_match('/^(\d+)\s*([KMG])?$/i', $raw, $m)) {
            return 0;
        }
        $value = (int) $m[1];
        switch (strtoupper($m[2] ?? '')) {
            case 'G':
                $value *= 1024 * 1024 * 1024;
                break;
            case 'M':
                $value *= 1024 * 1024;
                break;
            case 'K':
                $value *= 1024;
                break;
        }
        return $value;
    }

    /**
     * Parse the DELIMITER-delimited trigger block into individual statements
     * (DROP TRIGGER … / CREATE TRIGGER … END) runnable via mysqli::query().
     *
     * @return array<int, string>
     */
    private function parseTriggerStatements(string $block): array
    {
        if (trim($block) === '') {
            return [];
        }
        $statements = [];
        $lines = explode("\n", $block);
        $count = count($lines);
        $i = 0;
        while ($i < $count) {
            $line = $lines[$i];
            $trimmed = trim($line);
            if ($trimmed === '' || stripos($trimmed, 'DELIMITER') === 0) {
                $i++;
                continue;
            }
            if (stripos($trimmed, 'DROP TRIGGER') === 0) {
                $statements[] = rtrim($trimmed, ';');
                $i++;
                continue;
            }
            // CREATE TRIGGER … accumulate until a line ending with the $$ marker.
            $stmt = '';
            while ($i < $count) {
                $l = $lines[$i];
                $i++;
                if (preg_match('/\$\$\s*$/', $l)) {
                    $stmt .= preg_replace('/\$\$\s*$/', '', $l);
                    break;
                }
                $stmt .= $l . "\n";
            }
            $stmt = trim($stmt);
            if ($stmt !== '') {
                $statements[] = $stmt;
            }
        }
        return $statements;
    }

    /**
     * @return array{host: string, user: string, pass: string, name: string, port: int, socket: string}
     */
    private function dbConfig(): array
    {
        return [
            'host' => (string) ($_ENV['DB_HOST'] ?? getenv('DB_HOST') ?: 'localhost'),
            'user' => (string) ($_ENV['DB_USER'] ?? getenv('DB_USER') ?: ''),
            'pass' => (string) ($_ENV['DB_PASS'] ?? getenv('DB_PASS') ?: ''),
            'name' => (string) ($_ENV['DB_NAME'] ?? getenv('DB_NAME') ?: ''),
            'port' => (int) ($_ENV['DB_PORT'] ?? getenv('DB_PORT') ?: 3306),
            'socket' => (string) ($_ENV['DB_SOCKET'] ?? getenv('DB_SOCKET') ?: ''),
        ];
    }

    /**
     * Open a fresh mysqli connection to the same database (from env config).
     *
     * Turns mysqli's exception reporting OFF process-wide so the connect attempt
     * (and the batched import that follows) can be handled by return value.
     * The ONLY caller, importViaPhp(), is responsible for re-arming it in a
     * finally — leaving it off would silence every query in the rest of the
     * request, which is how an optional-column probe elsewhere can come back
     * false and quietly drop a visibility filter.
     */
    private function openImportConnection(): mysqli
    {
        $host = (string) ($_ENV['DB_HOST'] ?? getenv('DB_HOST') ?: 'localhost');
        $user = (string) ($_ENV['DB_USER'] ?? getenv('DB_USER') ?: '');
        $pass = (string) ($_ENV['DB_PASS'] ?? getenv('DB_PASS') ?: '');
        $name = (string) ($_ENV['DB_NAME'] ?? getenv('DB_NAME') ?: '');
        $port = (int) ($_ENV['DB_PORT'] ?? getenv('DB_PORT') ?: 3306);
        $socket = (string) ($_ENV['DB_SOCKET'] ?? getenv('DB_SOCKET') ?: '');

        mysqli_report(MYSQLI_REPORT_OFF);
        // With a null host, mysqlnd falls back to ini mysqli.default_host and
        // only assumes a local socket connection when that is empty. Pass an
        // explicit 'localhost' so the provided $socket is always honoured;
        // '127.0.0.1' would force TCP and ignore the socket. (#167 review)
        $conn = $socket !== ''
            ? @mysqli_connect('localhost', $user, $pass, $name, 0, $socket)
            : @mysqli_connect($host, $user, $pass, $name, $port);
        if (!$conn instanceof mysqli) {
            throw new \RuntimeException(__('Errore durante il ripristino del database') . ': ' . __('connessione al database non riuscita'));
        }
        $conn->set_charset('utf8mb4');
        return $conn;
    }

    /**
     * Add a directory tree to the ZIP under $zipPrefix. Returns the file count.
     * Skips symlinks and path-traversal entries.
     */
    private function addDirToZip(ZipArchive $zip, string $source, string $zipPrefix): int
    {
        $source = rtrim(str_replace('\\', '/', $source), '/');
        $zipPrefix = rtrim($zipPrefix, '/');
        $count = 0;

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($source, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($iterator as $item) {
            if (!$item instanceof \SplFileInfo || $item->isLink()) {
                continue;
            }
            $path = str_replace('\\', '/', $item->getPathname());
            $relative = ltrim(str_replace($source, '', $path), '/');
            if ($relative === '' || str_contains($relative, '..') || str_contains($relative, "\0")) {
                continue;
            }
            $entry = $zipPrefix . '/' . $relative;
            if ($item->isDir()) {
                $zip->addEmptyDir($entry);
            } elseif ($item->isFile()) {
                $zip->addFile($path, $entry);
                $count++;
            }
        }
        return $count;
    }

    /**
     * Extract files/* entries back over the upload roots, rejecting zip-slip.
     * $totalDecompressed is the cumulative decompressed-size budget shared
     * with the database.sql entry (zip-bomb guard, enforced per chunk).
     */
    private function extractFilesSafely(ZipArchive $zip, string $destRoot, int &$totalDecompressed): void
    {
        // Fail loud: a root that can't be staged would make !$inAllowedRoot
        // below silently discard EVERY entry under it — and with both roots
        // missing the restore would skip all files yet still report success.
        // mkdir/realpath failing on a fresh temp staging dir is a real I/O
        // fault, so abort the restore instead. (#167 review)
        $allowed = [];
        foreach (self::FILE_ROOTS as $rel) {
            $base = $destRoot . '/' . $rel;
            if (!is_dir($base) && !@mkdir($base, 0755, true) && !is_dir($base)) {
                throw new \RuntimeException(__('Errore durante il ripristino dei file') . ': ' . $rel);
            }
            $real = realpath($base);
            if ($real === false) {
                throw new \RuntimeException(__('Errore durante il ripristino dei file') . ': ' . $rel);
            }
            $allowed[] = str_replace('\\', '/', $real);
        }

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if ($name === '' || !str_starts_with($name, 'files/') || str_ends_with($name, '/')) {
                continue;
            }
            $relative = substr($name, strlen('files/')); // e.g. public/uploads/copertine/x.jpg
            if (str_contains($relative, '..') || str_contains($relative, "\0") || str_starts_with($relative, '/')) {
                continue;
            }
            $target = $destRoot . '/' . $relative;
            // Never follow a pre-existing symlink at the target: fopen('w') would
            // write through it to an arbitrary path outside the allowed roots.
            if (is_link($target)) {
                continue;
            }
            $parent = dirname($target);
            // Real I/O failures (mkdir/realpath/getStream/fopen, and the
            // chunked copy itself — fread/fwrite — inside copyStreamCapped)
            // must FAIL the restore, not be silently skipped — otherwise a
            // partial filesystem restore would still report success. Security
            // skips (out-of-root, symlink) intentionally `continue`.
            if (!is_dir($parent) && !@mkdir($parent, 0755, true) && !is_dir($parent)) {
                throw new \RuntimeException(__('Errore durante il ripristino dei file') . ': ' . $relative);
            }
            $realParent = realpath($parent);
            if ($realParent === false) {
                throw new \RuntimeException(__('Errore durante il ripristino dei file') . ': ' . $relative);
            }
            $realParent = str_replace('\\', '/', $realParent);
            // The resolved parent must live inside one of the allowed upload roots.
            $inAllowedRoot = false;
            foreach ($allowed as $root) {
                if ($realParent === $root || str_starts_with($realParent, $root . '/')) {
                    $inAllowedRoot = true;
                    break;
                }
            }
            if (!$inAllowedRoot) {
                continue; // security: entry resolves outside the allowed roots
            }
            $stream = $zip->getStream($name);
            if ($stream === false) {
                throw new \RuntimeException(__('Errore durante il ripristino dei file') . ': ' . $relative);
            }
            $out = fopen($target, 'w');
            if ($out === false) {
                fclose($stream);
                throw new \RuntimeException(__('Errore durante il ripristino dei file') . ': ' . $relative);
            }
            // Chunked copy: enforces the cumulative decompressed-size budget
            // per chunk (zip-bomb guard) and throws on fread/fwrite failure
            // (closing both handles and unlinking the partial target itself).
            $this->copyStreamCapped($stream, $out, $totalDecompressed, $relative, $target);
            fclose($stream);
            fclose($out);
            @chmod($target, 0644);
        }
    }

    /**
     * Resolve a backup name to an existing path under storage/backups, or null.
     * Rejects traversal and prefix-collision.
     */
    private function resolveBackup(string $name): ?string
    {
        // '.' resolves to the backups directory itself (deleting it would wipe
        // every restore point), so only a plain entry name below it is accepted.
        if ($name === '' || $name === '.' || basename($name) !== $name
            || preg_match('/[\/\\\\]|\.\./', $name)) {
            return null;
        }
        $path = $this->backupPath . '/' . $name;
        $real = realpath($path);
        $realBase = realpath($this->backupPath);
        if ($real === false || $realBase === false) {
            return null;
        }
        $real = str_replace('\\', '/', $real);
        $realBase = str_replace('\\', '/', $realBase);
        if (!str_starts_with($real, $realBase . '/')) {
            return null;
        }
        return $path;
    }

    /**
     * @return array<string, mixed>
     */
    private function readManifestFromZip(string $zipPath): array
    {
        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) {
            return [];
        }
        $raw = $zip->getFromName('manifest.json');
        $zip->close();
        if ($raw === false) {
            return [];
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Recursively delete a directory, treating any symlink (the root or a child) as a leaf to
     * unlink rather than a target to descend into.
     *
     * @return bool false if the directory could not be listed or the final rmdir() failed;
     *              true if the directory was already gone
     */
    private function deleteDirectory(string $dir): bool
    {
        // A symlinked root must not be followed either — unlink the link
        // itself, never recurse into its target (symmetric with the per-child
        // is_link guard below; is_dir() returns true through a dir symlink). (#167 review)
        if (is_link($dir)) {
            // nosemgrep: php.lang.security.unlink-use.unlink-use -- removes the symlink, not its target
            return @unlink($dir);
        }
        if (!is_dir($dir)) {
            return true; // already gone: the postcondition holds
        }
        $files = @scandir($dir);
        if ($files === false) {
            return false;
        }
        foreach (array_diff($files, ['.', '..']) as $file) {
            $path = $dir . '/' . $file;
            // is_dir() is true for a symlink that points at a directory, so
            // recursing on it would descend THROUGH the link and unlink files
            // outside storage/backups. Treat any symlink as a leaf: unlink()
            // removes the link itself, never its target. (#167 review)
            if (is_dir($path) && !is_link($path)) {
                $this->deleteDirectory($path);
            } else {
                // nosemgrep: php.lang.security.unlink-use.unlink-use -- recursive delete within an already-validated backup directory
                @unlink($path);
            }
        }
        // The return value is what the rotation counts on. Re-checking the path
        // afterwards would be the obvious alternative, but static analysis has
        // already narrowed it to "a directory" and cannot see a filesystem side
        // effect, so the helper reports its own outcome instead.
        return @rmdir($dir);
    }

    private function getCurrentVersion(): string
    {
        $versionFile = $this->rootPath . '/version.json';
        if (is_file($versionFile)) {
            $data = json_decode((string) file_get_contents($versionFile), true);
            if (is_array($data) && isset($data['version'])) {
                return (string) $data['version'];
            }
        }
        return '0.0.0';
    }
}
