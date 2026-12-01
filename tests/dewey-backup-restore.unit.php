<?php
declare(strict_types=1);

/**
 * Unit tests — dewey-editor backup restore and rotation (DeweyBackupStore).
 *
 * Restoring a backup used to snapshot the live data and rotate BEFORE reading
 * the chosen file: with 5 backups, restoring the oldest one deleted it first,
 * so the restore failed and the restore point was gone. Backup names had
 * one-second resolution, so a snapshot in the same second overwrote a backup.
 * These tests drive the real store on a temporary directory (no database).
 *
 * Run:
 *   php tests/dewey-backup-restore.unit.php
 * Exits 0 on success, non-zero on any failure.
 */

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../storage/plugins/dewey-editor/classes/DeweyBackupStore.php';

$failed = 0;
$passed = 0;
$check = static function (bool $cond, string $label) use (&$failed, &$passed): void {
    if ($cond) {
        ++$passed;
        echo "  OK  $label\n";
    } else {
        ++$failed;
        echo "  FAIL $label\n";
    }
};

$root = sys_get_temp_dir() . '/dewey-backup-test-' . bin2hex(random_bytes(6));
$rrmdir = static function (string $dir) use (&$rrmdir): void {
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $path = $dir . '/' . $entry;
        is_dir($path) ? $rrmdir($path) : @unlink($path);
    }
    @rmdir($dir);
};

/** Fresh case directory: backups/ and a live data file. */
$setup = static function (string $name) use ($root): array {
    $dir = $root . '/' . $name;
    mkdir($dir . '/backups', 0755, true);
    $live = $dir . '/dewey_completo_it_IT.json';
    file_put_contents($live, json_encode(['live' => 'L']));
    return [$dir . '/backups', $live];
};

/** @return array<string,string> basename => content */
$listing = static function (string $backupDir): array {
    $out = [];
    foreach (glob($backupDir . '/*.json') ?: [] as $f) {
        $out[basename($f)] = (string) file_get_contents($f);
    }
    ksort($out);
    return $out;
};

$locale = 'it_IT';
$liveJson = json_encode(['live' => 'L']);

try {
    echo "1. Restore the oldest of 5 backups:\n";
    [$bdir, $live] = $setup('oldest');
    $store = new DeweyBackupStore($bdir, 5);
    $now = time();
    $names = [];
    for ($i = 1; $i <= 5; $i++) {
        $name = sprintf('dewey_%s_2026010%d_120000.json', $locale, $i);
        file_put_contents("$bdir/$name", json_encode(['backup' => "B$i"]));
        touch("$bdir/$name", $now - 1000 + $i * 10); // B1 oldest
        $names[$i] = $name;
    }
    clearstatcache();
    $result = $store->restore($locale, $names[1], $live, $live);
    $check($result === DeweyBackupStore::RESTORE_OK, "restore of the oldest returns ok (got $result)");
    $check(file_get_contents($live) === json_encode(['backup' => 'B1']), 'live file now holds B1');
    $after = $listing($bdir);
    $check(in_array($liveJson, $after, true), 'a backup holds the pre-restore live data');
    for ($i = 2; $i <= 5; $i++) {
        $check(isset($after[$names[$i]]), "B$i is still present");
    }
    $check(count($after) <= 5, 'at most 5 backups remain (' . count($after) . ')');

    echo "2. Restore of a backup written in the same second:\n";
    [$bdir, $live] = $setup('samesecond');
    $store = new DeweyBackupStore($bdir, 5);
    $ok = false;
    for ($attempt = 0; $attempt < 3 && !$ok; $attempt++) {
        array_map('unlink', glob("$bdir/*.json") ?: []);
        file_put_contents($live, $liveJson);
        $stamp = date('Ymd_His');
        $name = "dewey_{$locale}_{$stamp}.json";
        file_put_contents("$bdir/$name", json_encode(['backup' => 'X']));
        $result = $store->restore($locale, $name, $live, $live);
        if (date('Ymd_His') !== $stamp) {
            continue; // second rolled over, not a same-second case
        }
        $ok = true;
        $check($result === DeweyBackupStore::RESTORE_OK, "restore returns ok (got $result)");
        $check(file_get_contents($live) === json_encode(['backup' => 'X']), 'live file holds X, not the old live data');
        $after = $listing($bdir);
        $holdsLive = array_keys(array_filter($after, static fn(string $c): bool => $c === $liveJson));
        $check($holdsLive !== [] && !in_array($name, $holdsLive, true), 'a different backup holds the pre-restore data');
    }
    $check($ok, 'same-second case exercised');

    echo "3. Two snapshots in the same second:\n";
    [$bdir, $live] = $setup('twosnap');
    $store = new DeweyBackupStore($bdir, 5);
    $p1 = $store->snapshot($live, $locale);
    file_put_contents($live, json_encode(['live' => 'L2']));
    $p2 = $store->snapshot($live, $locale);
    $check($p1 !== null && $p2 !== null && $p1 !== $p2, 'two distinct backup paths');
    $check($p1 !== null && file_get_contents($p1) === $liveJson, 'first snapshot content intact');
    $check($p2 !== null && file_get_contents($p2) === json_encode(['live' => 'L2']), 'second snapshot content intact');
    $check($p2 !== null && $store->isBackupName($locale, basename($p2)), 'suffixed name is restorable');

    echo "4. Corrupt backup:\n";
    [$bdir, $live] = $setup('corrupt');
    $store = new DeweyBackupStore($bdir, 5);
    $name = "dewey_{$locale}_20260101_120000.json";
    file_put_contents("$bdir/$name", 'not json');
    $before = $listing($bdir);
    $result = $store->restore($locale, $name, $live, $live);
    $check($result === DeweyBackupStore::RESTORE_INVALID_CONTENT, "returns invalid_content (got $result)");
    $check(file_get_contents($live) === $liveJson, 'live file unchanged');
    $check($listing($bdir) === $before, 'no backup created or deleted');

    echo "5. Unknown and invalid names:\n";
    $before = $listing($bdir);
    $check($store->restore($locale, "dewey_{$locale}_20990101_000000.json", $live, $live) === DeweyBackupStore::RESTORE_NOT_FOUND, 'missing file -> not_found');
    foreach (["../dewey_{$locale}_20260101_120000.json", "dewey_en_US_20260101_120000.json", '', 'x.json'] as $bad) {
        $check($store->restore($locale, $bad, $live, $live) === DeweyBackupStore::RESTORE_INVALID_NAME, "'$bad' -> invalid_name");
    }
    $check($store->restore($locale, ['a'], $live, $live) === DeweyBackupStore::RESTORE_INVALID_NAME, 'non-string filename -> invalid_name');
    $check($store->restore($locale, null, $live, $live) === DeweyBackupStore::RESTORE_INVALID_NAME, 'null filename -> invalid_name');
    $check($listing($bdir) === $before, 'backup directory unchanged');
    $check(file_get_contents($live) === $liveJson, 'live file unchanged');

    echo "6. Write failure keeps the chosen backup:\n";
    [$bdir, $live] = $setup('writefail');
    $store = new DeweyBackupStore($bdir, 5);
    $name = "dewey_{$locale}_20260101_120000.json";
    $content = json_encode(['backup' => 'W']);
    file_put_contents("$bdir/$name", $content);
    $result = $store->restore($locale, $name, $live, $root . '/does-not-exist/target.json');
    $check($result === DeweyBackupStore::RESTORE_WRITE_FAILED, "returns write_failed (got $result)");
    $check(is_file("$bdir/$name") && file_get_contents("$bdir/$name") === $content, 'chosen backup still exists with its content');

    echo "7. Rotation on normal saves keeps the 5 newest:\n";
    [$bdir, $live] = $setup('rotation');
    $store = new DeweyBackupStore($bdir, 5);
    $base = time() - 5000;
    for ($i = 1; $i <= 7; $i++) {
        file_put_contents($live, json_encode(['save' => $i]));
        $p = $store->snapshot($live, $locale);
        if ($p !== null) {
            touch($p, $base + $i * 10);
            clearstatcache();
        }
        $store->prune($locale);
    }
    $after = $listing($bdir);
    $check(count($after) === 5, 'exactly 5 backups remain (' . count($after) . ')');
    // Names freed by rotation can be reused within the same second, so the
    // check is on content, not on file names.
    $check(!in_array(json_encode(['save' => 1]), $after, true) && !in_array(json_encode(['save' => 2]), $after, true), 'the two oldest were rotated out');
    $kept = array_values($after);
    sort($kept);
    $expected = array_map(static fn(int $i): string => (string) json_encode(['save' => $i]), [3, 4, 5, 6, 7]);
    sort($expected);
    $check($kept === $expected, 'the 5 newest saves are kept');

    echo "8. Backup name compatibility:\n";
    $check($store->isBackupName('it_IT', 'dewey_it_IT_20260101_120000.json'), 'legacy name accepted');
    $check($store->isBackupName('it_IT', 'dewey_it_IT_20260101_120000_2.json'), 'suffixed name accepted');
    $check(!$store->isBackupName('it_IT', 'dewey_en_US_20260101_120000.json'), 'other locale rejected');
    $check(!$store->isBackupName('it_IT', 'dewey_it_IT_20260101_120000_123.json'), '3-digit suffix rejected');
} finally {
    $rrmdir($root);
}

echo "\nPassed: $passed, Failed: $failed\n";
exit($failed === 0 ? 0 : 1);
