<?php
declare(strict_types=1);

/**
 * Public catalogue — a query string an anonymous visitor controls must never
 * end in an HTTP 500, an unbounded dump or an unbounded cache.
 *
 * Every case below was reachable logged out:
 *
 *   A. /catalogo?sort[]=x — getFilters() handed the raw array to
 *      buildOrderBy(string), a TypeError under strict_types (500). The other
 *      raw filters (disponibilita, editore, anno_min, anno_max) had the same
 *      shape of problem.
 *   B. /api/home/latest?page=0 — OFFSET (page-1)*12 = -12, a SQL error (500).
 *   C. /<book>?reserve_success=1&reserve_date[]=x — htmlspecialchars() on an
 *      array in the book page, a TypeError (500).
 *   D. /api/home/genre?id=N — a count was cached under a key built from any
 *      integer, existing genre or not: one cache entry per number asked for.
 *   E. /api/search/editori?q=a — every matching publisher, with no LIMIT. An
 *      operator session (the staff book form resolves a scraped publisher by
 *      name through this route) keeps the full list; anyone else is capped.
 *
 * Every request goes through the real application (app/Routes/web.php with
 * its middlewares) in process; an uncaught exception is the 500 the error
 * middleware would answer with.
 *
 * Run: php tests/flows-d4-anonymous-query-params.unit.php
 */

require __DIR__ . '/helpers/flows-d4-harness.php';

use App\Support\QueryCache;

$db = D4::db();
$run = bin2hex(random_bytes(4));
$prefix = "zzd4q{$run}";
$publisherIds = [];
$genreKeys = [];

try {
    // -----------------------------------------------------------------------
    D4::section('A. Array-valued catalogue filters do not crash the catalogue');
    // -----------------------------------------------------------------------
    $catalog = \App\Support\RouteTranslator::route('catalog');
    $apiCatalog = \App\Support\RouteTranslator::route('api_catalog');
    foreach (['sort', 'disponibilita', 'editore', 'anno_min', 'anno_max', 'genere_id', 'autore_id'] as $param) {
        $r = D4::get($db, $catalog, [$param => ['x']]);
        D4::check($r['status'] === 200, "GET {$catalog}?{$param}[]=x answers 200", 'status ' . $r['status'] . ' ' . $r['error']);
    }
    $r = D4::get($db, $apiCatalog, ['sort' => ['x']]);
    D4::check($r['status'] === 200 && is_array(json_decode($r['body'], true)), "GET {$apiCatalog}?sort[]=x answers 200 JSON", 'status ' . $r['status'] . ' ' . $r['error']);
    $r = D4::get($db, $catalog, ['sort' => 'title_asc']);
    D4::check($r['status'] === 200, 'a plain sort still works', 'status ' . $r['status']);

    // -----------------------------------------------------------------------
    D4::section('B. A page below 1 is read as the first page');
    // -----------------------------------------------------------------------
    $apiHome = \App\Support\RouteTranslator::route('api_home');
    $first = D4::get($db, $apiHome . '/latest', ['page' => '1']);
    $firstJson = json_decode($first['body'], true);
    foreach (['0', '-3'] as $page) {
        $r = D4::get($db, $apiHome . '/latest', ['page' => $page]);
        $json = json_decode($r['body'], true);
        D4::check($r['status'] === 200 && is_array($json), "GET {$apiHome}/latest?page={$page} answers 200 JSON", 'status ' . $r['status'] . ' ' . $r['error']);
        D4::check(
            is_array($json) && is_array($firstJson)
            && ($json['pagination']['current_page'] ?? null) === 1
            && ($json['html'] ?? null) === ($firstJson['html'] ?? false),
            "page={$page} serves the same books as page 1 and says so"
        );
    }

    // -----------------------------------------------------------------------
    D4::section('C. reserve_date as an array does not crash the book page');
    // -----------------------------------------------------------------------
    $book = $db->query('SELECT l.id, l.titolo, (SELECT a.nome FROM libri_autori la JOIN autori a ON a.id = la.autore_id
                               WHERE la.libro_id = l.id ORDER BY la.ruolo = \'principale\' DESC LIMIT 1) AS autore_principale
                        FROM libri l WHERE l.deleted_at IS NULL AND ' . \App\Support\BookVisibility::catalogue($db, 'l') . ' ORDER BY l.id LIMIT 1')->fetch_assoc();
    if ($book === null) {
        D4::check(false, 'a catalogue book exists to open');
    } else {
        $bookPath = book_path($book);
        $plain = D4::get($db, $bookPath);
        D4::check($plain['status'] === 200, "the book page {$bookPath} opens", 'status ' . $plain['status']);
        // The view reads the superglobal, as it does under Apache.
        $_GET = ['reserve_success' => '1', 'reserve_date' => ['x']];
        $r = D4::get($db, $bookPath, $_GET);
        D4::check($r['status'] === 200, 'reserve_date[]=x answers 200', 'status ' . $r['status'] . ' ' . $r['error']);
        $_GET = ['reserve_success' => '1', 'reserve_date' => '2031-02-03'];
        $r = D4::get($db, $bookPath, $_GET);
        $_GET = [];
        D4::check($r['status'] === 200 && str_contains($r['body'], '2031-02-03'), 'a real reserve_date is still shown', 'status ' . $r['status']);
    }

    // -----------------------------------------------------------------------
    D4::section('D. A genre that does not exist leaves nothing in the cache');
    // -----------------------------------------------------------------------
    $maxGenre = (int) $db->query('SELECT COALESCE(MAX(id), 0) FROM generi')->fetch_row()[0];
    $ghost = $maxGenre + 900000 + random_int(1, 9999);
    $genreKeys[] = 'home_api_count_genre_' . $ghost;
    QueryCache::delete('home_api_count_genre_' . $ghost);
    $r = D4::request($db, 'GET', $apiHome . '/genre', ['id' => (string) $ghost]);
    D4::check($r->getStatusCode() < 500, 'the request for an unknown genre is answered', 'status ' . $r->getStatusCode());
    D4::check(QueryCache::get('home_api_count_genre_' . $ghost) === null, 'no cache entry was written for the unknown genre');

    $realGenre = $db->query('SELECT id FROM generi ORDER BY id LIMIT 1')->fetch_row();
    if ($realGenre !== null) {
        $gid = (int) $realGenre[0];
        $r = D4::request($db, 'GET', $apiHome . '/genre', ['id' => (string) $gid]);
        $json = json_decode((string) $r->getBody(), true);
        D4::check($r->getStatusCode() === 200 && isset($json['pagination']['total_books']), 'an existing genre still answers with its pagination');
    }

    // -----------------------------------------------------------------------
    D4::section('E. /api/search/editori is capped for anyone but an operator');
    // -----------------------------------------------------------------------
    $stmt = $db->prepare('INSERT INTO editori (nome) VALUES (?)');
    for ($i = 1; $i <= 60; $i++) {
        $name = sprintf('%s editore %02d', $prefix, $i);
        $stmt->bind_param('s', $name);
        $stmt->execute();
        $publisherIds[] = (int) $db->insert_id;
    }
    $stmt->close();

    $r = D4::get($db, '/api/search/editori', ['q' => $prefix]);
    $rows = json_decode($r['body'], true);
    D4::check($r['status'] === 200 && is_array($rows) && count($rows) > 0, 'anonymous search finds the publishers', 'status ' . $r['status']);
    D4::check(is_array($rows) && count($rows) <= 50, 'anonymous search returns at most 50 rows', 'rows ' . (is_array($rows) ? count($rows) : -1));
    D4::check(is_array($rows) && isset($rows[0]['id'], $rows[0]['label']), 'each row keeps its id and label');

    $r = D4::get($db, '/api/search/editori', ['q' => sprintf('%s editore 60', $prefix)]);
    $rows = json_decode($r['body'], true);
    D4::check(is_array($rows) && count($rows) === 1, 'a precise query still finds the one publisher past the cap');

    // An operator session — what the staff book form runs under — is not capped.
    $adminId = (int) ($db->query("SELECT id FROM utenti WHERE tipo_utente = 'admin' AND stato = 'attivo' ORDER BY id LIMIT 1")->fetch_row()[0] ?? 0);
    if ($adminId === 0) {
        D4::check(false, 'an active admin exists for the operator half');
    } else {
        $_SESSION = ['user' => ['id' => $adminId, 'tipo_utente' => 'admin', 'stato' => 'attivo']];
        \App\Support\SessionRoleRevalidator::reset();
        $r = D4::request($db, 'GET', '/api/search/editori', ['q' => $prefix]);
        $rows = json_decode((string) $r->getBody(), true);
        D4::check(is_array($rows) && count($rows) === 60, 'an operator session gets all 60 matches', 'rows ' . (is_array($rows) ? count($rows) : -1));
        $_SESSION = [];
        \App\Support\SessionRoleRevalidator::reset();
    }
} finally {
    $_SESSION = [];
    foreach ($genreKeys as $key) {
        QueryCache::delete($key);
    }
    if ($publisherIds !== []) {
        $db->query('DELETE FROM editori WHERE id IN (' . implode(',', $publisherIds) . ')');
    }
    $db->close();
}

D4::finish();
