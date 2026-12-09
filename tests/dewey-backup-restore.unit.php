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
    // The mtimes are forced here, so the check is on content, not on file
    // names.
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

    echo "9. Seven restores in the same second keep every pre-restore snapshot:\n";
    $ok = false;
    for ($attempt = 0; $attempt < 3 && !$ok; $attempt++) {
        $rrmdir($root . '/seven');
        [$bdir, $live] = $setup('seven');
        $store = new DeweyBackupStore($bdir, 5);
        $seed = "dewey_{$locale}_20260101_120000.json";
        file_put_contents("$bdir/$seed", json_encode(['live' => 'L0']));
        touch("$bdir/$seed", time() - 5000);
        clearstatcache();
        $stamp = date('Ymd_His');
        $results = [];
        for ($i = 1; $i <= 7; $i++) {
            $marker = (string) json_encode(['live' => "L$i"]);
            file_put_contents($live, $marker);
            $prev = (string) json_encode(['live' => 'L' . ($i - 1)]);
            $name = array_search($prev, $listing($bdir), true);
            $result = $name === false ? 'missing L' . ($i - 1) : $store->restore($locale, $name, $live, $live);
            $results[$i] = [$result, in_array($marker, $listing($bdir), true)];
        }
        if (date('Ymd_His') !== $stamp) {
            continue; // second rolled over, not a same-second case
        }
        $ok = true;
        foreach ($results as $i => [$result, $kept]) {
            $check($result === DeweyBackupStore::RESTORE_OK, "restore $i returns ok (got $result)");
            $check($kept, "pre-restore state L$i is kept as a backup");
        }
        $check(count($listing($bdir)) <= 5, 'at most 5 backups remain (' . count($listing($bdir)) . ')');
    }
    $check($ok, 'same-second case exercised');

    echo "10. Rotation never removes the snapshot taken by the same restore:\n";
    [$bdir, $live] = $setup('keepsnap');
    $store = new DeweyBackupStore($bdir, 5);
    $future = time() + 1000;
    $names = [];
    for ($i = 1; $i <= 5; $i++) {
        $name = sprintf('dewey_%s_2026010%d_120000.json', $locale, $i);
        file_put_contents("$bdir/$name", json_encode(['backup' => "F$i"]));
        touch("$bdir/$name", $future + $i * 10); // all newer than the snapshot
        $names[$i] = $name;
    }
    clearstatcache();
    $result = $store->restore($locale, $names[3], $live, $live);
    $check($result === DeweyBackupStore::RESTORE_OK, "restore returns ok (got $result)");
    $after = $listing($bdir);
    $check(in_array($liveJson, $after, true), 'the pre-restore snapshot survives rotation');
    $check(count($after) === 5, 'exactly 5 backups remain (' . count($after) . ')');

    echo "11. Same-second snapshots never reuse a freed name:\n";
    $ok = false;
    for ($attempt = 0; $attempt < 3 && !$ok; $attempt++) {
        $rrmdir($root . '/noreuse');
        [$bdir, $live] = $setup('noreuse');
        $store = new DeweyBackupStore($bdir, 5);
        $stamp = date('Ymd_His');
        for ($i = 1; $i <= 7; $i++) {
            file_put_contents($live, json_encode(['save' => $i]));
            $p = $store->snapshot($live, $locale);
            $store->prune($locale, $p);
        }
        if (date('Ymd_His') !== $stamp) {
            continue;
        }
        $ok = true;
        $kept = array_values($listing($bdir));
        sort($kept);
        $expected = array_map(static fn(int $i): string => (string) json_encode(['save' => $i]), [3, 4, 5, 6, 7]);
        sort($expected);
        $check($kept === $expected, 'the 5 newest snapshots are kept');
    }
    $check($ok, 'same-second case exercised');

    echo "12. A failed pre-restore snapshot aborts the restore:\n";
    [$bdir, $live] = $setup('snapfail');
    $store = new class ($bdir, 5) extends DeweyBackupStore {
        public function snapshot(string $sourcePath, string $locale): ?string
        {
            return null;
        }
    };
    $name = "dewey_{$locale}_20260101_120000.json";
    file_put_contents("$bdir/$name", json_encode(['backup' => 'S']));
    $before = $listing($bdir);
    $result = $store->restore($locale, $name, $live, $live);
    $check($result === DeweyBackupStore::RESTORE_SNAPSHOT_FAILED, "returns snapshot_failed (got $result)");
    $check(file_get_contents($live) === $liveJson, 'live file not overwritten');
    $check($listing($bdir) === $before, 'no backup created or deleted');

    echo "13. Read-only backup directory aborts the restore:\n";
    if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
        echo "  SKIP (running as root)\n";
    } else {
        [$bdir, $live] = $setup('readonly');
        $store = new DeweyBackupStore($bdir, 5);
        $name = "dewey_{$locale}_20260101_120000.json";
        file_put_contents("$bdir/$name", json_encode(['backup' => 'R']));
        $before = $listing($bdir);
        chmod($bdir, 0555);
        clearstatcache();
        try {
            $result = $store->restore($locale, $name, $live, $live);
        } finally {
            chmod($bdir, 0755);
            clearstatcache();
        }
        $check($result === DeweyBackupStore::RESTORE_SNAPSHOT_FAILED, "returns snapshot_failed (got $result)");
        $check(file_get_contents($live) === $liveJson, 'live file not overwritten');
        $check($listing($bdir) === $before, 'no backup created or deleted');
    }

    echo "14. No current file still restores:\n";
    [$bdir, $live] = $setup('nocurrent');
    $store = new DeweyBackupStore($bdir, 5);
    $name = "dewey_{$locale}_20260101_120000.json";
    $content = json_encode(['backup' => 'N']);
    file_put_contents("$bdir/$name", $content);
    $before = $listing($bdir);
    $target = dirname($live) . '/dewey_completo_xx.json';
    $result = $store->restore($locale, $name, $target, $target);
    $check($result === DeweyBackupStore::RESTORE_OK, "returns ok (got $result)");
    $check(is_file($target) && file_get_contents($target) === $content, 'target holds the backup content');
    $check($listing($bdir) === $before, 'no extra backup created');
} finally {
    $rrmdir($root);
}

echo "\nPassed: $passed, Failed: $failed\n";
exit($failed === 0 ? 0 : 1);
