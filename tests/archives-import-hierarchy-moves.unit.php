<?php
declare(strict_types=1);

/**
 * Archives: the tree in the file is reached from the tree on record whatever
 * the order of the records; only a loop in the file itself is refused.
 *
 * Run: php tests/archives-import-hierarchy-moves.unit.php
 */

/** @var ArchivesRoundtrip $t */
$t = require __DIR__ . '/helpers/archives-roundtrip.php';

$put = static fn(string $child, ?int $parent) => $t->db->query(
    'UPDATE archival_units SET parent_id = ' . ($parent ?? 'NULL') . " WHERE reference_code = '{$t->tag}{$child}'"
);
$parentOf = static fn(string $suffix): int => (int) ($t->row($suffix)['parent_id'] ?? 0);

// In the file: R > A > B. On record: R > B > A.
$r = $t->unit('-R');
$a = $t->unit('-A', ['level' => 'series', 'parent_id' => $r]);
$b = $t->unit('-B', ['level' => 'series', 'parent_id' => $a]);
// The export has its own order: the records are put in the one asked for.
$export = static function (string ...$order) use ($t, $a, $b): string {
    preg_match_all('#<record.*?</record>#s', $t->export([$a, $b]), $m);
    $records = [];
    foreach ($m[0] as $record) {
        $records[str_contains($record, "<controlfield tag=\"001\">{$t->tag}-A<") ? 'A' : 'B'] = $record;
    }
    return ArchivesRoundtrip::collection($records[$order[0]] . $records[$order[1]]);
};
foreach (['B first' => ['B', 'A'], 'A first' => ['A', 'B']] as $label => $order) {
    $put('-B', $a);
    $put('-A', $r);
    $xml = $export(...$order);
    $put('-B', null);
    $put('-A', $b);
    $put('-B', $r);
    $page = $t->import($xml);
    $t->same($a, $parentOf('-B'), "{$label}: B is moved under A");
    $t->same($r, $parentOf('-A'), "{$label}: A is moved under R");
    $t->check(!str_contains($page, 'discendenti'), "{$label}: nothing is reported");
}

// A whole branch turned around, more levels than the passes allowed.
$ids = [];
foreach (range(1, 30) as $n) {
    $ids[$n] = $t->unit("-L{$n}", ['level' => 'file', 'parent_id' => $ids[$n - 1] ?? null]);
}
$children = [];
foreach (range(1, 29) as $n) {
    $children[] = [$ids[$n], "{$t->tag}-L{$n}", ['PINAKES', "{$t->tag}-L" . ($n + 1)]];
}
$children[] = [$ids[30], "{$t->tag}-L30", ['PINAKES', "{$t->tag}-R"]];
$t->same([], $t->call('linkImportedParents', $children), 'a branch of 30 levels is turned around');
$t->same($ids[2], $parentOf('-L1'), 'its top is now at the bottom');

// A loop in the file: one link is made, the one that closes it is reported.
$put('-B', $a);
$put('-A', $r);
$loop = str_replace("{$t->tag}-R", "{$t->tag}-B", $export('B', 'A'));
$put('-B', null);
$put('-A', null);
$page = $t->import($loop);
$t->check(($parentOf('-A') === $b) !== ($parentOf('-B') === $a), 'a loop in the file is not closed');
$t->same(1, substr_count($page, 'discendenti'), 'and is reported once');
$t->finish();
