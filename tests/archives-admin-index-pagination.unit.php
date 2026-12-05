<?php
declare(strict_types=1);

/**
 * Archives admin list (/admin/archives): every live unit is reachable.
 *
 * The list used to stop at 500 rows with no pager, so in a large fonds the
 * files and items past row 500 (the order is level first) were unreachable
 * and the result banner under-reported the matches. This suite seeds 1206
 * live units and walks the pages the admin can click through.
 *
 * The archive tables are TEMPORARY tables with their real names: for this
 * connection they shadow the real ones, so the suite sees only its own rows,
 * needs no activated plugin and leaves no trace.
 *
 * Run: php tests/archives-admin-index-pagination.unit.php
 */

require __DIR__ . '/helpers/exact-search-501.php';
require_once dirname(__DIR__) . '/app/helpers.php';
require_once dirname(__DIR__) . '/storage/plugins/archives/ArchivesPlugin.php';

$ok = [Exact501::class, 'check'];
$same = [Exact501::class, 'same'];
$db = Exact501::db();

$db->query("CREATE TEMPORARY TABLE archival_units (
    id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    parent_id BIGINT UNSIGNED NULL,
    reference_code VARCHAR(64) NOT NULL DEFAULT '',
    level ENUM('fonds','series','file','item') NOT NULL DEFAULT 'fonds',
    constructed_title VARCHAR(500) NOT NULL DEFAULT '',
    formal_title VARCHAR(500) NULL,
    scope_content TEXT NULL,
    archival_history TEXT NULL,
    date_start INT NULL,
    date_end INT NULL,
    extent TEXT NULL,
    language_codes VARCHAR(64) NULL,
    published TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NULL,
    deleted_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$db->query('CREATE TEMPORARY TABLE authority_records (
    id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    authorised_form VARCHAR(500) NOT NULL,
    deleted_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
$db->query('CREATE TEMPORARY TABLE archival_unit_authority (
    archival_unit_id BIGINT UNSIGNED NOT NULL,
    authority_id BIGINT UNSIGNED NOT NULL
) ENGINE=InnoDB');

// 1 fonds, 5 series, 1200 items (40 of them titled "Lettera"), 1 deleted item.
$values = ["(1, NULL, 'F-1', 'fonds', 'Fondo grande', NULL)"];
for ($s = 0; $s < 5; $s++) {
    $id = 2 + $s;
    $values[] = sprintf("(%d, 1, 'S-%d', 'series', 'Serie %d', NULL)", $id, $s, $s);
}
$itemIds = [];
$letterIds = [];
for ($i = 0; $i < 1200; $i++) {
    $id = 100 + $i;
    $itemIds[] = $id;
    $title = $i % 30 === 0 ? 'Lettera ' . $i : 'Documento ' . $i;
    if ($i % 30 === 0) {
        $letterIds[] = $id;
    }
    $values[] = sprintf("(%d, %d, 'I-%05d', 'item', '%s', NULL)", $id, 2 + ($i % 5), $i, $title);
}
$values[] = "(5000, 2, 'I-DELETED', 'item', 'Lettera eliminata', '2026-01-01 00:00:00')";
foreach (array_chunk($values, 400) as $chunk) {
    $db->query('INSERT INTO archival_units (id, parent_id, reference_code, level, constructed_title, deleted_at) VALUES ' . implode(',', $chunk));
}
$liveIds = array_merge([1, 2, 3, 4, 5, 6], $itemIds);
sort($liveIds);

$plugin = new \App\Plugins\Archives\ArchivesPlugin($db, new \App\Support\HookManager($db));
$pageMethod = new \ReflectionMethod($plugin, 'adminIndexPage');
$fetch = static fn(string $q, string $level, int $page): array => $pageMethod->invoke($plugin, $q, $level, $page);
$ids = static fn(array $rows): array => array_map(static fn(array $r): int => (int) $r['id'], $rows);

/**
 * Walk every page like an admin clicking "Next".
 *
 * @return array{ids: list<int>, sizes: list<int>, first: array<string,mixed>}
 */
$walk = static function (string $q, string $level) use ($fetch, $ids): array {
    $first = $fetch($q, $level, 1);
    $all = [];
    $sizes = [];
    for ($p = 1; $p <= $first['pages']; $p++) {
        $res = $fetch($q, $level, $p);
        $sizes[] = count($res['rows']);
        array_push($all, ...$ids($res['rows']));
    }
    return ['ids' => $all, 'sizes' => $sizes, 'first' => $first];
};
$sorted = static function (array $list): array {
    sort($list);
    return $list;
};

// ── Browse mode ─────────────────────────────────────────────────────────────
$browse = $walk('', '');
$same(1206, $browse['first']['total'], 'browse: total counts every live unit, not min(n, 500)');
$same(3, $browse['first']['pages'], 'browse: 1206 units over 3 pages');
$same([500, 500, 206], $browse['sizes'], 'browse: pages hold 500, 500, 206 units');
$same(count($browse['ids']), count(array_unique($browse['ids'])), 'browse: no unit appears on two pages');
$same($liveIds, $sorted($browse['ids']), 'browse: every live unit is reachable on some page');
$ok(!in_array(5000, $browse['ids'], true), 'browse: the soft-deleted unit is on no page');
$same([1, 2, 3, 4, 5, 6], array_slice($ids($browse['first']['rows']), 0, 6), 'browse: page 1 starts with the fonds, then its series');
$clamped = $fetch('', '', 99);
$same(3, $clamped['page'], 'browse: a page past the end clamps to the last page');
$same(206, count($clamped['rows']), 'browse: the clamped page shows the last units');
$same(1, $fetch('', '', 0)['page'], 'browse: page 0 resolves to page 1');

// ── Filters ─────────────────────────────────────────────────────────────────
$items = $walk('', 'item');
$same(1200, $items['first']['total'], 'level=item: total is every item');
$same(3, $items['first']['pages'], 'level=item: 3 pages');
$same($itemIds, $sorted($items['ids']), 'level=item: the union of the pages is exactly the items');
$letters = $walk('Lettera', '');
$same(40, $letters['first']['total'], 'q=Lettera: total is the real match count');
$same($letterIds, $sorted($letters['ids']), 'q=Lettera: every match listed, deleted match left out');

// ── indexAction: page parameter parsing (the handler renders the full admin
// layout, which needs a session, so its parsing is pinned at source level) ──
$src = (string) file_get_contents(dirname(__DIR__) . '/storage/plugins/archives/ArchivesPlugin.php');
$ok(
    preg_match('/function indexAction\(.*?ctype_digit\(\$rawPage\).*?adminIndexPage\(\$q, \$level, \$page\)/s', $src) === 1,
    'indexAction reads page with ctype_digit and passes it to adminIndexPage'
);

// ── The view: range text and pager links ────────────────────────────────────
$renderView = static function (array $vars): string {
    extract($vars, EXTR_SKIP);
    ob_start();
    require dirname(__DIR__) . '/storage/plugins/archives/views/index.php';
    return (string) ob_get_clean();
};
$page2 = $fetch('', 'item', 2);
$html = $renderView([
    'rows' => $page2['rows'], 'q' => '', 'level' => 'item',
    'total' => $page2['total'], 'page' => $page2['page'], 'pages' => $page2['pages'], 'perPage' => $page2['perPage'],
]);
$ok(str_contains($html, '501–1000') && str_contains($html, '1200'), 'view: page 2 shows the range 501–1000 of 1200');
$ok(preg_match('/href="[^"]*\/admin\/archives\?level=item" rel="prev"/', $html) === 1, 'view: previous link keeps level=item and drops page= for page 1');
$ok(preg_match('/href="[^"]*\/admin\/archives\?level=item&amp;page=3" rel="next"/', $html) === 1, 'view: next link goes to page=3 with level=item (escaped)');
$ok(preg_match('/1200 risultati/', $html) === 1, 'view: the filtered banner reports the real total');

$q = $fetch('Lettera', '', 1);
$html = $renderView([
    'rows' => $q['rows'], 'q' => 'Lettera', 'level' => '',
    'total' => $q['total'], 'page' => $q['page'], 'pages' => $q['pages'], 'perPage' => $q['perPage'],
]);
$ok(!str_contains($html, 'archive-pager') && !str_contains($html, 'rel="next"'), 'view: a single page renders no pager');
$ok(str_contains($html, '1–40') && str_contains($html, '40'), 'view: single page shows the range 1–40 of 40');

Exact501::finish(22);
