<?php
declare(strict_types=1);

/**
 * Some shared hosts disable disk_free_space(). In PHP 8 the call then throws,
 * whatever the `@`: the admin updates page died in the Updater constructor.
 * Runs itself again with the function disabled, against the real classes:
 *   - the Updater is built and lists its requirements;
 *   - free space that cannot be read is unknown, not zero: it does not block
 *     an update the install-time probe can still judge;
 *   - the diagnosis of a failed backup answers;
 *   - the upgrade script measures by writing.
 *
 * Run: php tests/updater-without-disk-free-space.unit.php
 */

if (function_exists('disk_free_space')) {
    passthru(escapeshellarg(PHP_BINARY) . ' -d disable_functions=disk_free_space ' . escapeshellarg(__FILE__), $code);
    exit($code);
}

use App\Support\BackupManager;
use App\Support\Updater;

$t = require __DIR__ . '/helpers/flows-review-d3.php';
require_once $t->root . '/app/helpers.php';

$attempt = static function (callable $call): mixed {
    try {
        return $call();
    } catch (Throwable $e) {
        return $e;
    }
};
$describe = static fn (mixed $value): string => $value instanceof Throwable ? $value->getMessage() : (string) json_encode($value);

$updater = $attempt(static fn (): Updater => new Updater($t->db));
$t->check($updater instanceof Updater, 'the updater is built', $describe($updater));
$listed = $updater instanceof Updater ? $attempt(static fn (): array => $updater->checkRequirements()) : null;
$row = is_array($listed) ? (array_values(array_filter($listed['requirements'], static fn (array $r): bool => $r['name'] === __('Spazio libero')))[0] ?? null) : null;
$t->check($row !== null && $row['met'] === true && $row['current'] === __('Non disponibile'), 'unknown space is shown as such and does not block', $describe($row ?? $listed));
$gate = $updater instanceof Updater ? $attempt(static fn (): mixed => (new ReflectionMethod(Updater::class, 'runWriteProbe'))->invoke($updater, 1024)) : null;
$t->check($gate !== null && !$gate instanceof Throwable, 'the write probe still answers', $describe($gate));
$backup = $attempt(static fn (): bool => (new ReflectionMethod(BackupManager::class, 'outOfSpace'))->invoke(new BackupManager($t->db, $t->root), sys_get_temp_dir()));
$t->check($backup === false, 'so does the check behind a failed backup', $describe($backup));
$unguarded = [];
foreach (['app/Support/Updater.php', 'app/Support/BackupManager.php', 'app/Services/LibraryDesk.php', 'scripts/manual-upgrade.php'] as $file) {
    foreach (file($t->root . '/' . $file) ?: [] as $number => $line) {
        if (preg_match('/=.*\bdisk_free_space\(/', $line) === 1 && !str_contains($line, "function_exists('disk_free_space')")) {
            $unguarded[] = $file . ':' . ($number + 1);
        }
    }
}
$t->check($unguarded === [], 'no call without a guard', implode(', ', $unguarded));
$t->finish();
