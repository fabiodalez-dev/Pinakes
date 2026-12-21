<?php
declare(strict_types=1);

/**
 * Mobile API 1.13.0: GET /staff/books takes the web book list's status and
 * wanted filters (Pinakes 0.9.8) and sends the stored status on every row.
 *
 * A. status keeps the titles in that stored state; wanted keeps the wanted
 *    titles, catalogue the held ones. Without the is_desiderata column,
 *    wanted lists nothing and catalogue filters nothing, as on the web.
 * B. An unknown value, or an array, is 422 validation_error naming the field:
 *    a typo must not answer with the whole catalogue.
 * C. The public catalogue (/catalog/search) ignores both keys and its rows
 *    carry no status, as before.
 * D. /health advertises the filters, and the OpenAPI document lists them.
 *
 * Run: php tests/mobile-api-staff-book-filters.unit.php
 */
require __DIR__ . '/helpers/exact-search-501.php';

$plugin = dirname(__DIR__) . '/storage/plugins/mobile-api/src';
require_once $plugin . '/Support/ResponseEnvelope.php';
require_once $plugin . '/Support/Input.php';
require_once $plugin . '/Support/CursorCodec.php';
require_once $plugin . '/Controllers/CatalogController.php';

use App\Plugins\MobileApi\Controllers\CatalogController;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

$db = Exact501::db();
$t = Exact501::token();
$hasWanted = \App\Support\BookVisibility::hasDesiderata($db);
$ids = [];
Exact501::onCleanup(static function () use ($db, &$ids): void {
    if ($ids) {
        // CI-SOFT-DELETE-EXEMPT: fixture cleanup removes its own rows.
        $db->query('DELETE FROM libri WHERE id IN (' . implode(',', array_map('intval', $ids)) . ')');
    }
});

/** @param array<string, string|int|null> $cols */
$book = static function (array $cols) use ($db, &$ids): int {
    $names = array_keys($cols);
    $id = Exact501::exec($db, 'INSERT INTO libri (' . implode(',', $names) . ') VALUES (' . implode(',', array_fill(0, count($names), '?')) . ')', array_values($cols));
    $ids[] = $id;
    return $id;
};
$wantedCol = $hasWanted ? ['is_desiderata' => 1] : [];
$wanted = $book(['titolo' => "$t wanted", 'copie_totali' => 0, 'copie_disponibili' => 0, 'stato' => 'non_disponibile'] + $wantedCol);
$heldNone = $book(['titolo' => "$t held without copies", 'copie_totali' => 0, 'copie_disponibili' => 0, 'stato' => 'non_disponibile']);
$reserved = $book(['titolo' => "$t reserved", 'copie_totali' => 2, 'copie_disponibili' => 1, 'stato' => 'prenotato']);
$free = $book(['titolo' => "$t free", 'copie_totali' => 1, 'copie_disponibili' => 1, 'stato' => 'disponibile']);
\App\Support\SearchIndexBuilder::rebuildMany($db, $ids);

/** @return array{0: int, 1: array<string, mixed>} */
$call = static function (array $params, bool $operator = true) use ($db, $t): array {
    $request = (new ServerRequestFactory())->createServerRequest('GET', $operator ? '/api/v1/staff/books' : '/api/v1/catalog/search')
        ->withQueryParams($params + ['q' => $t, 'limit' => 50]);
    $response = (new CatalogController($db, $operator))->search($request, new Response());
    return [$response->getStatusCode(), json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR)];
};
$idsOf = static function (array $body): array {
    $found = array_map(static fn (array $r): int => (int) $r['id'], $body['data'] ?? []);
    sort($found);
    return $found;
};
$sorted = static function (array $list): array {
    sort($list);
    return $list;
};
$everyStaff = $sorted([$wanted, $heldNone, $reserved, $free]);

// ── A. the filters ────────────────────────────────────────────────────────
[$code, $body] = $call([]);
Exact501::same(200, $code, 'the staff list answers 200 without filters');
Exact501::same($everyStaff, $idsOf($body), 'the staff list finds the four seeded titles, the wanted one included');
$statusById = [];
foreach ($body['data'] as $row) {
    $statusById[(int) $row['id']] = $row['status'] ?? 'missing';
}
ksort($statusById);
$expectedStatus = [$wanted => 'non_disponibile', $heldNone => 'non_disponibile', $reserved => 'prenotato', $free => 'disponibile'];
ksort($expectedStatus);
Exact501::same($expectedStatus, $statusById, 'every staff row carries its stored status');

[$code, $body] = $call(['status' => 'prenotato']);
Exact501::same([200, [$reserved]], [$code, $idsOf($body)], 'status=prenotato keeps the reserved title');
[$code, $body] = $call(['status' => 'non_disponibile']);
Exact501::same([200, $sorted([$wanted, $heldNone])], [$code, $idsOf($body)], 'status=non_disponibile keeps the unavailable titles');
[$code, $body] = $call(['status' => '']);
Exact501::same([200, $everyStaff], [$code, $idsOf($body)], 'an empty status filters nothing');

if ($hasWanted) {
    [$code, $body] = $call(['wanted' => 'wanted']);
    Exact501::same([200, [$wanted]], [$code, $idsOf($body)], 'wanted=wanted keeps only the wanted title');
    [$code, $body] = $call(['wanted' => 'catalogue']);
    Exact501::same([200, $sorted([$heldNone, $reserved, $free])], [$code, $idsOf($body)], 'wanted=catalogue keeps the held titles, copies or not');
    [$code, $body] = $call(['wanted' => 'catalogue', 'status' => 'non_disponibile']);
    Exact501::same([200, [$heldNone]], [$code, $idsOf($body)], 'the two filters combine');
} else {
    [$code, $body] = $call(['wanted' => 'wanted']);
    Exact501::same([200, []], [$code, $idsOf($body)], 'without the column, wanted=wanted lists no title');
    [$code, $body] = $call(['wanted' => 'catalogue']);
    Exact501::same([200, $everyStaff], [$code, $idsOf($body)], 'without the column, wanted=catalogue filters nothing');
    [$code, $body] = $call(['wanted' => 'catalogue', 'status' => 'non_disponibile']);
    Exact501::same([200, $sorted([$wanted, $heldNone])], [$code, $idsOf($body)], 'the two filters combine');
}

// ── B. unknown values ─────────────────────────────────────────────────────
foreach ([
    ['status' => 'Riservato'],
    ['status' => "prenotato' OR 1=1 --"],
    ['wanted' => 'only'],
    ['status' => ['prenotato']],
] as $bad) {
    [$code, $body] = $call($bad);
    $field = (string) array_key_first($bad);
    Exact501::same(
        [422, 'validation_error', $field],
        [$code, $body['error']['code'] ?? null, $body['error']['meta']['field'] ?? $body['meta']['field'] ?? null],
        'an unknown ' . $field . ' value is refused with its field: ' . json_encode($bad)
    );
}

// ── C. the public catalogue is unchanged ─────────────────────────────────
[$baseCode, $baseBody] = $call([], false);
[$code, $body] = $call(['status' => 'Riservato', 'wanted' => 'only'], false);
Exact501::same([200, 200], [$baseCode, $code], 'the public catalogue ignores status and wanted, whatever their value');
$publicIds = $idsOf($baseBody);
Exact501::same(
    [true, true, $publicIds],
    [in_array($free, $publicIds, true), in_array($reserved, $publicIds, true), $idsOf($body)],
    'the public catalogue lists the same held books with the two keys as without them'
);
$publicRows = $body['data'] ?? [];
Exact501::same(
    [],
    array_values(array_filter($publicRows, static fn (array $r): bool => array_key_exists('status', $r))),
    'no public row carries the stored status'
);
Exact501::same(false, in_array($wanted, $publicIds, true) && $hasWanted, 'the public catalogue still hides the wanted title');

// ── D. discovery ──────────────────────────────────────────────────────────
// Ask the controllers, as the app does: a flag left only in a comment, or
// StaffOpenApi no longer merged into the document, must fail here.
require_once dirname($plugin) . '/MobileApiPlugin.php';
$healthRes = (new \App\Plugins\MobileApi\Controllers\HealthController($db))
    ->index((new ServerRequestFactory())->createServerRequest('GET', '/api/v1/health'), new Response());
$healthBody = json_decode((string) $healthRes->getBody(), true, 512, JSON_THROW_ON_ERROR);
Exact501::same(
    [200, true],
    [$healthRes->getStatusCode(), $healthBody['data']['features']['staff_book_filters'] ?? null],
    '/health advertises staff_book_filters'
);
$docRes = (new \App\Plugins\MobileApi\Controllers\OpenApiController(null))
    ->document((new ServerRequestFactory())->createServerRequest('GET', 'https://library.example.org/api/v1/openapi.json'), new Response());
$openApi = json_decode((string) $docRes->getBody(), true, 512, JSON_THROW_ON_ERROR);
$bookParams = array_map(
    static fn (array $p): string => (string) ($p['name'] ?? ''),
    $openApi['paths']['/staff/books']['get']['parameters'] ?? []
);
Exact501::same(
    [200, true, true, true],
    [
        $docRes->getStatusCode(),
        in_array('status', $bookParams, true),
        in_array('wanted', $bookParams, true),
        str_contains(json_encode($openApi, JSON_THROW_ON_ERROR), '"staff_book_filters"'),
    ],
    'the OpenAPI document served lists both parameters and the health flag'
);
$manifest = json_decode((string) file_get_contents(dirname($plugin) . '/plugin.json'), true, 512, JSON_THROW_ON_ERROR);
Exact501::same(true, version_compare((string) $manifest['version'], '1.13.0', '>='), 'the plugin says Mobile API 1.13.0 or later');

Exact501::finish(20);
