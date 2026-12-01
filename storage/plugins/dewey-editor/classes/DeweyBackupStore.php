<?php
/**
 * Dewey Classification backup store
 *
 * Owns the dewey_<locale>_<Ymd_His>[_N].json files in the backup directory:
 * taking snapshots of the live data, rotating them, and restoring one.
 * Kept free of DB/session/I18n so the restore ordering can be unit tested.
 */

declare(strict_types=1);

class DeweyBackupStore
{
    public const RESTORE_OK = 'ok';
    public const RESTORE_INVALID_NAME = 'invalid_name';
    public const RESTORE_NOT_FOUND = 'not_found';
    public const RESTORE_UNREADABLE = 'unreadable';
    public const RESTORE_INVALID_CONTENT = 'invalid_content';
    public const RESTORE_WRITE_FAILED = 'write_failed';
    public const RESTORE_SNAPSHOT_FAILED = 'snapshot_failed';

    /** Upper bound for the same-second collision suffix (_2 .. _99). */
    private const MAX_SUFFIX = 99;

    private string $backupDir;
    private int $maxBackups;

    public function __construct(string $backupDir, int $maxBackups = 5)
    {
        $this->backupDir = rtrim($backupDir, '/');
        $this->maxBackups = max(1, $maxBackups);
    }

    public function directory(): string
    {
        return $this->backupDir;
    }

    /**
     * Copy the live data file to a new backup. Never overwrites an existing
     * backup: a name already taken in the same second gets a _2, _3 ... suffix.
     * A name is never reused within the same second: the suffix continues
     * after the highest one present, so a name freed by rotation cannot come
     * back and sort as older than the backups taken before it.
     * Does NOT rotate; callers decide when pruning is safe.
     *
     * @return string|null Path of the new backup, or null when nothing was written
     */
    public function snapshot(string $sourcePath, string $locale): ?string
    {
        if (!is_dir($this->backupDir)) {
            if (!@mkdir($this->backupDir, 0755, true) && !is_dir($this->backupDir)) {
                self::warn("Dewey Editor: impossibile creare directory backup: {$this->backupDir}");
                return null;
            }
        }

        if (!is_file($sourcePath)) {
            return null;
        }

        $base = $this->backupDir . '/dewey_' . $locale . '_' . date('Ymd_His');
        $backupPath = null;
        for ($n = $this->highestSuffix($base, $locale) + 1; $n <= self::MAX_SUFFIX; $n++) {
            $candidate = $n === 1 ? $base . '.json' : $base . '_' . $n . '.json';
            // 'x' mode fails when the file exists, so two concurrent snapshots
            // can never claim the same name.
            $handle = @fopen($candidate, 'x');
            if ($handle !== false) {
                fclose($handle);
                $backupPath = $candidate;
                break;
            }
        }
        if ($backupPath === null) {
            self::warn("Dewey Editor: nessun nome libero per il backup: {$base}.json");
            return null;
        }

        if (!@copy($sourcePath, $backupPath)) {
            @unlink($backupPath);
            self::warn("Dewey Editor: impossibile creare backup: {$backupPath}");
            return null;
        }

        return $backupPath;
    }

    /**
     * Keep only the newest $maxBackups backups of a locale.
     *
     * @param string|null $keepPath A backup that must survive this rotation
     *                              (e.g. the snapshot the caller just took);
     *                              it counts toward $maxBackups.
     */
    public function prune(string $locale, ?string $keepPath = null): void
    {
        $files = $this->listFiles($locale);
        if (count($files) <= $this->maxBackups) {
            return;
        }

        $limit = $this->maxBackups;
        if ($keepPath !== null && in_array($keepPath, $files, true)) {
            $files = array_values(array_filter($files, static fn(string $f): bool => $f !== $keepPath));
            $limit = max(0, $this->maxBackups - 1);
        }

        clearstatcache();
        $mtimes = [];
        foreach ($files as $file) {
            $mtimes[$file] = (int) @filemtime($file);
        }
        // Newest first; same mtime -> the name that sorts later (later
        // timestamp / higher suffix) is newer.
        usort($files, static function (string $a, string $b) use ($mtimes): int {
            return ($mtimes[$b] <=> $mtimes[$a]) ?: strnatcmp(basename($b), basename($a));
        });

        foreach (array_slice($files, $limit) as $file) {
            if (!@unlink($file)) {
                self::warn("Dewey Editor: impossibile eliminare vecchio backup: {$file}");
            }
        }
    }

    /**
     * Whether $filename is a backup name of $locale (no path components).
     */
    public function isBackupName(string $locale, string $filename): bool
    {
        return preg_match(
            '/^dewey_' . preg_quote($locale, '/') . '_\d{8}_\d{6}(?:_\d{1,2})?\.json$/',
            $filename
        ) === 1;
    }

    /**
     * Restore a backup into $targetPath.
     *
     * Order matters: the chosen backup is read and checked BEFORE the live
     * data is snapshotted, and rotation runs only after the write succeeded,
     * so the backup being restored can never be rotated away or overwritten
     * before it is read. When a live file exists, a failed snapshot of it
     * aborts the restore before anything is written, and the snapshot taken
     * here is excluded from the rotation that follows.
     *
     * @param mixed $filename Raw value from the request body
     * @return string One of the RESTORE_* constants
     */
    public function restore(string $locale, $filename, string $currentSourcePath, string $targetPath): string
    {
        if (!is_string($filename) || !$this->isBackupName($locale, $filename)) {
            return self::RESTORE_INVALID_NAME;
        }

        $backupPath = $this->backupDir . '/' . $filename;
        if (!is_file($backupPath)) {
            return self::RESTORE_NOT_FOUND;
        }

        $content = @file_get_contents($backupPath);
        if ($content === false) {
            return self::RESTORE_UNREADABLE;
        }

        // Structural check only: a backup is a copy of a file the app already
        // served, so older data must stay restorable even if it would not pass
        // today's DeweyValidator rules.
        $decoded = json_decode($content, true);
        if (!is_array($decoded)) {
            return self::RESTORE_INVALID_CONTENT;
        }

        // The current state must be recoverable before it is overwritten: a
        // failed snapshot of an existing file aborts the restore. With no
        // current file there is nothing to lose, so the restore proceeds.
        clearstatcache(true, $currentSourcePath);
        $snapshotPath = $this->snapshot($currentSourcePath, $locale);
        if ($snapshotPath === null && is_file($currentSourcePath)) {
            return self::RESTORE_SNAPSHOT_FAILED;
        }

        if (@file_put_contents($targetPath, $content, LOCK_EX) === false) {
            return self::RESTORE_WRITE_FAILED;
        }

        // The pre-restore snapshot is excluded from rotation. At worst this
        // removes the backup just restored, whose content is now the live
        // file, so no state is lost.
        $this->prune($locale, $snapshotPath);

        return self::RESTORE_OK;
    }

    /**
     * Highest same-second suffix already used for $base (unsuffixed = 1),
     * or 0 when no backup of that second exists.
     */
    private function highestSuffix(string $base, string $locale): int
    {
        $highest = 0;
        foreach (glob($base . '*.json') ?: [] as $file) {
            $name = basename($file);
            if (!$this->isBackupName($locale, $name)) {
                continue;
            }
            $n = preg_match('/_\d{6}_(\d{1,2})\.json$/', $name, $m) === 1 ? (int) $m[1] : 1;
            $highest = max($highest, $n);
        }
        return $highest;
    }

    /**
     * @return list<string>
     */
    private function listFiles(string $locale): array
    {
        $files = glob($this->backupDir . '/dewey_' . $locale . '_*.json') ?: [];
        return array_values(array_filter(
            $files,
            fn(string $f): bool => $this->isBackupName($locale, basename($f))
        ));
    }

    private static function warn(string $message): void
    {
        if (class_exists(\App\Support\SecureLogger::class)) {
            \App\Support\SecureLogger::warning($message);
        }
    }
}
