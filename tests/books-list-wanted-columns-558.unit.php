<?php
declare(strict_types=1);

/**
 * #558: the admin books list tells wanted titles from the books the library
 * holds, and lets the user choose its columns, Copies and Series included.
 *
 * A. LibriApiController::orderByClause() sorts by column NAME. A column the
 *    user hides leaves the table, so a position no longer says which column it
 *    is; a request without names keeps the old positions; nothing from the
 *    request reaches the SQL as text.
 * B. The real /api/libri list against the database: the status filter finds
 *    reserved and unavailable books (its old "Riservato" value matched no
 *    stored status), the list sorts by copies and by series, and every row
 *    carries the fields the new columns show.
 * C. Where the desiderata plugin made its column: the wanted filter keeps
 *    only wanted titles, or only the books the library holds.
 *
 * Run: php tests/books-list-wanted-columns-558.unit.php
 */
require __DIR__ . '/helpers/exact-search-501.php';

use App\Controllers\LibriApiController;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

$order = static fn (array $q): string => LibriApiController::orderByClause($q);

// ── A. sorting by name ────────────────────────────────────────────────────
Exact501::same('l.titolo ASC', $order([]), 'no sort request sorts by title');
Exact501::same('l.anno_pubblicazione DESC', $order(['order' => [['name' => 'year', 'dir' => 'desc']]]), 'order[0][name] picks the column, any case of DESC');
Exact501::same(
    'l.copie_disponibili ASC, l.copie_totali ASC',
    $order(['order' => [['column' => '8', 'dir' => 'asc']], 'columns' => [8 => ['name' => 'copies']]]),
    'a position is read through the name the page sent for it'
);
Exact501::same(
    'g.nome ASC',
    $order(['order' => [['column' => '5', 'dir' => 'asc']]]),
    'a request without names keeps the old positions (5 = genre)'
);
Exact501::same(
    's.codice DESC, m.numero_livello DESC, COALESCE(l.posizione_progressiva, p.ordine) DESC',
    $order(['order' => [['column' => '6', 'dir' => 'DESC']]]),
    'the position sorts by shelf, level and place in the same direction'
);
Exact501::same(
    "(l.collana IS NULL OR l.collana = '') ASC, l.collana DESC, CAST(l.numero_serie AS UNSIGNED) DESC, l.numero_serie DESC",
    $order(['order' => [['name' => 'series', 'dir' => 'desc']]]),
    'the series sorts books without one last, and its numbers as numbers'
);
Exact501::same(
    'g.nome ASC',
    $order(['order' => [['column' => '5', 'dir' => 'asc', 'name' => '']], 'columns' => [5 => ['name' => '']]]),
    'an EMPTY name, as DataTables sends for an unnamed column, falls back to the position'
);
Exact501::same('l.titolo ASC', $order(['order' => [['name' => 'l.titolo; DROP TABLE libri', 'dir' => 'asc']]]), 'an unknown name sorts by title: no request text reaches the SQL');
Exact501::same('l.anno_pubblicazione ASC', $order(['order' => [['name' => 'year', 'dir' => 'desc, l.id']]]), 'a direction other than ASC/DESC is ASC, and none of it reaches the SQL');
Exact501::same('l.titolo ASC', $order(['order' => 'x', 'columns' => 'y']), 'a malformed request sorts by title');

// ── B. the real list ──────────────────────────────────────────────────────
$db = Exact501::db();
$_SESSION['user'] = ['tipo_utente' => 'admin'];
$t = Exact501::token();
$hasWanted = \App\Support\BookVisibility::hasDesiderata($db);
$ids = [];
Exact501::onCleanup(static function () use ($db, &$ids): void {
    if ($ids) {
        // CI-SOFT-DELETE-EXEMPT: fixture cleanup removes its own rows, soft-deleted ones included.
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
// The series is stored as an entity-encoded form submission leaves it: the list hands it back decoded.
$reserved = $book(['titolo' => "$t reserved", 'copie_totali' => 3, 'copie_disponibili' => 2, 'stato' => 'prenotato', 'collana' => "$t series &amp; co", 'numero_serie' => '10']);
$second = $book(['titolo' => "$t second in series", 'copie_totali' => 1, 'copie_disponibili' => 1, 'stato' => 'disponibile', 'collana' => "$t series &amp; co", 'numero_serie' => '2']);
\App\Support\SearchIndexBuilder::rebuildMany($db, $ids);

/** @return list<array<string, mixed>> */
$list = static function (array $params) use ($db, $t): array {
    $request = (new ServerRequestFactory())->createServerRequest('GET', '/api/libri')
        ->withQueryParams($params + ['search_text' => $t, 'length' => 50]);
    $response = (new LibriApiController())->list($request, new Response(), $db);
    Exact501::same(200, $response->getStatusCode(), '/api/libri answers 200 for ' . json_encode(array_diff_key($params, ['search_text' => 1])));
    return json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR)['data'];
};
$idsOf = static function (array $rows): array {
    $found = array_map(static fn (array $r): int => (int) $r['id'], $rows);
    sort($found);
    return $found;
};
$sorted = static function (array $list): array {
    sort($list);
    return $list;
};

$all = $list([]);
Exact501::same($sorted([$wanted, $heldNone, $reserved, $second]), $idsOf($all), 'the search finds the four seeded books');
$row = array_values(array_filter($all, static fn (array $r): bool => (int) $r['id'] === $reserved))[0];
Exact501::same(['3', '2', "$t series & co", '10'], [(string) $row['copie_totali'], (string) $row['copie_disponibili'], $row['collana'], $row['numero_serie']], 'a row carries what the Copies and Series columns show, the series decoded');

Exact501::same([$reserved], $idsOf($list(['stato_filter' => 'prenotato'])), 'the status filter finds a reserved book by its stored value');
Exact501::same($sorted([$wanted, $heldNone]), $idsOf($list(['stato_filter' => 'non_disponibile'])), 'the status filter finds the unavailable books');

$byCopies = array_map(static fn (array $r): int => (int) $r['id'], $list(['order' => [['name' => 'copies', 'dir' => 'asc']]]));
Exact501::same([$reserved], array_slice($byCopies, -1), 'sorted by copies, the book with two available comes last');
Exact501::same($sorted([$wanted, $heldNone]), $sorted(array_slice($byCopies, 0, 2)), 'sorted by copies, the books without copies come first');

$bySeries = array_map(static fn (array $r): int => (int) $r['id'], $list(['order' => [['name' => 'series', 'dir' => 'asc']]]));
Exact501::same([$second, $reserved], array_slice($bySeries, 0, 2), 'sorted by series: number 2 before number 10, books without a series after');

// ── C. the wanted filter ──────────────────────────────────────────────────
if ($hasWanted) {
    Exact501::same([$wanted], $idsOf($list(['desiderata_filter' => 'wanted'])), 'the wanted filter keeps only the wanted title');
    Exact501::same($sorted([$heldNone, $reserved, $second]), $idsOf($list(['desiderata_filter' => 'catalogue'])), 'the catalogue filter keeps the books the library holds, copies or not');
    Exact501::same($sorted([$wanted, $heldNone, $reserved, $second]), $idsOf($list(['desiderata_filter' => "wanted' OR 1=1 --"])), 'an unknown value filters nothing');
    $wantedRow = array_values(array_filter($all, static fn (array $r): bool => (int) $r['id'] === $wanted))[0];
    Exact501::same('1', (string) $wantedRow['is_desiderata'], 'a wanted row carries the flag the badge reads');
    Exact501::finish(10 + 12 + 7);
} else {
    // No column: no book is wanted. "Only wanted" must not fall back to the
    // whole catalogue, where a bulk action would pick up held books.
    Exact501::same([], $idsOf($list(['desiderata_filter' => 'wanted'])), 'without the column, the wanted filter lists no book');
    Exact501::same($sorted([$wanted, $heldNone, $reserved, $second]), $idsOf($list(['desiderata_filter' => 'catalogue'])), 'without the column, the catalogue filter lists every book');
    // A and B run 24 checks without the column (the old 10 + 12 was never exercised).
    Exact501::finish(24 + 2);
}
