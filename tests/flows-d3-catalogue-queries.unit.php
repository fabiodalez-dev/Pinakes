<?php
declare(strict_types=1);

/**
 * D3-A5, D3-A2, D3-M1, D3-M2, D3-M3, D3-M4 — catalogue, placement, genres, series.
 *
 * A5. CollocationRepository::getScaffali() did not select `lettera`, so the
 *     placement suggestion threw a TypeError (HTTP 500 from the book form) for
 *     every genre under Prosa / Poesia / Teatro that had no shelved book yet.
 *     createMensola() also kept a dead "generate N positions" branch whose
 *     INSERT can never succeed (posizioni.genere_id is NOT NULL): a posted
 *     `genera_posizioni` created the shelf and then reported a failure.
 * A2. Archiving a book left libri.posizione_id pointing at its position.
 * M1. Seven `UPDATE libri` of LibriController had no `deleted_at IS NULL`.
 * M2. /api/libri/publisher dropped books without authors (INNER JOIN);
 *     `?limit=-1` was a SQL error (500) on three public genre endpoints.
 * M3. Opening /admin/series/detail?nome=X created the series X for any X (a
 *     write on GET); a merge redirected to a URL nobody reads. A series that
 *     lives only in libri.collana still gets its row when opened, as before.
 * M4. Merging a sub-genre into its own parent left books with
 *     genere_id = sottogenere_id.
 *
 * Everything runs against the real classes and the slot database.
 * M1 calls three private writers through reflection: they are reached only
 * after the caller has loaded the live book, so the unguarded UPDATE matters
 * in a race with an archive — there is no public path that reproduces it.
 *
 * Run: php tests/flows-d3-catalogue-queries.unit.php
 */

use App\Controllers\CollaneController;
use App\Controllers\CollocazioneController;
use App\Controllers\GeneriApiController;
use App\Controllers\LibriApiController;
use App\Controllers\LibriController;
use App\Models\CollocationRepository;
use App\Models\GenereRepository;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as SlimResponse;

$t = require __DIR__ . '/helpers/flows-review-d3.php';
$db = $t->db;
$prefix = 'ZZ_D3CAT_' . $t->run;
$like = $db->real_escape_string($prefix) . '%';
$code = strtoupper(substr($t->run, 0, 6));
/** @var list<int> $rootGenres genre roots this run created */
$rootGenres = [];
$t->onCleanup(static function () use ($db, $like, $code, &$rootGenres): void {
    $db->query("DELETE FROM log_modifiche WHERE tabella = 'libri' AND record_id IN (SELECT id FROM (SELECT id FROM libri WHERE titolo LIKE '{$like}') x)");
    $db->query("DELETE FROM libri WHERE titolo LIKE '{$like}'");
    $db->query("DELETE FROM scaffali WHERE codice LIKE 'Z{$code}%'");
    $db->query("DELETE FROM generi WHERE nome LIKE '{$like}'");
    foreach ($rootGenres as $id) {
        $db->query("DELETE FROM generi WHERE id = {$id}");
    }
    $db->query("DELETE FROM editori WHERE nome LIKE '{$like}'");
    $db->query("DELETE FROM collane WHERE nome LIKE '{$like}'");
});
$_SESSION = ['user' => ['id' => 1, 'tipo_utente' => 'admin', 'stato' => 'attivo']];
$factory = new ServerRequestFactory();

$seq = 0;
$mkBook = static function (string $label, array $cols = []) use ($db, $prefix, &$seq): int {
    $title = "{$prefix} {$label} " . (++$seq);
    $set = '';
    foreach ($cols as $col => $value) {
        $set .= ", `{$col}` = " . ($value === null ? 'NULL' : (is_int($value) ? (string) $value : "'" . $db->real_escape_string((string) $value) . "'"));
    }
    $db->query("INSERT INTO libri SET titolo = '" . $db->real_escape_string($title) . "', copie_totali = 1, copie_disponibili = 1, created_at = NOW(), updated_at = NOW(){$set}");
    return (int) $db->insert_id;
};
$mkGenre = static function (string $label, ?int $parent) use ($db, $prefix, &$seq): int {
    $name = substr("{$prefix} {$label} " . (++$seq), 0, 100);
    $stmt = $db->prepare('INSERT INTO generi (nome, parent_id) VALUES (?, ?)');
    $stmt->bind_param('si', $name, $parent);
    $stmt->execute();
    $stmt->close();
    return (int) $db->insert_id;
};
$rootGenre = static function (string $name) use ($db, $t, &$rootGenres): int {
    $existing = $t->scalar("SELECT id FROM generi WHERE nome = '{$name}' AND parent_id IS NULL LIMIT 1");
    if ($existing !== null) {
        return (int) $existing;
    }
    $db->query("INSERT INTO generi (nome, parent_id) VALUES ('{$name}', NULL)");
    $rootGenres[] = (int) $db->insert_id;
    return (int) $db->insert_id;
};
$mkScaffale = static function (string $letter, int $order) use ($db, $code): int {
    $codice = "Z{$code}{$letter}";
    $stmt = $db->prepare('INSERT INTO scaffali (codice, nome, lettera, ordine) VALUES (?, ?, ?, ?)');
    $stmt->bind_param('sssi', $codice, $codice, $letter, $order);
    $stmt->execute();
    $stmt->close();
    return (int) $db->insert_id;
};
// The row of a book, archived or not: these tests read tombstones on purpose.
$bookRow = static function (int $id) use ($db): array {
    return $db->query("SELECT * FROM libri WHERE id = {$id}")->fetch_assoc() ?? [];
};
/** @return array{status:int, json:mixed, threw:?string} */
$call = static function (callable $fn): array {
    try {
        $response = $fn();
        return ['status' => $response->getStatusCode(), 'json' => json_decode((string) $response->getBody(), true), 'threw' => null, 'location' => $response->getHeaderLine('Location')];
    } catch (Throwable $e) {
        return ['status' => 0, 'json' => null, 'threw' => get_class($e) . ': ' . $e->getMessage(), 'location' => ''];
    }
};

// ── A5 placement suggestion ──────────────────────────────────────────────────
$t->section('A5 placement suggestion for a genre under Prosa / Teatro');
// Ordered before every real bookcase, so the suggestion is deterministic.
$shelfB = $mkScaffale('B', -2000000000);
$shelfT = $mkScaffale('T', -1999999999);
$prosaChild = $mkGenre('ProsaChild', $rootGenre('Prosa'));
$teatroChild = $mkGenre('TeatroChild', $rootGenre('Teatro'));
$controller = new CollocazioneController();
$r = $call(static fn () => $controller->suggest(
    $factory->createServerRequest('GET', '/api/collocazione/suggerisci')->withQueryParams(['genere_id' => $prosaChild]),
    new SlimResponse(),
    $db
));
$t->check($r['threw'] === null && $r['status'] === 200, 'the endpoint answers instead of throwing', (string) $r['threw']);
$t->check((int) ($r['json']['scaffale_id'] ?? 0) === $shelfB, 'Prosa goes to the first bookcase lettered A–I', json_encode($r['json']));
$r = $call(static fn () => $controller->suggest(
    $factory->createServerRequest('GET', '/api/collocazione/suggerisci')->withQueryParams(['genere_id' => $teatroChild]),
    new SlimResponse(),
    $db
));
$t->check((int) ($r['json']['scaffale_id'] ?? 0) === $shelfT, 'Teatro skips it for the first bookcase lettered S–Z', $r['threw'] ?? json_encode($r['json']));
$letters = array_column((new CollocationRepository($db))->getScaffali(), 'lettera', 'id');
$t->check(($letters[$shelfB] ?? null) === 'B', 'getScaffali() returns each bookcase letter');

$t->section('A5 creating a shelf with the retired "generate positions" field');
unset($_SESSION['error_message'], $_SESSION['success_message']);
$r = $call(static fn () => $controller->createMensola(
    $factory->createServerRequest('POST', '/admin/placement/shelves')->withParsedBody(['scaffale_id' => $shelfB, 'numero_livello' => 1, 'genera_posizioni' => 3]),
    new SlimResponse(),
    $db
));
$shelves = (int) $t->scalar("SELECT COUNT(*) FROM mensole WHERE scaffale_id = {$shelfB}");
$t->check($shelves === 1, 'the shelf is created');
$t->check(!isset($_SESSION['error_message']) && isset($_SESSION['success_message']), 'and reported as created, not as a failure', (string) ($_SESSION['error_message'] ?? ''));

// ── A2 posizione_id on archive ───────────────────────────────────────────────
$t->section('A2 archiving a book frees its position');
$mensola = (int) $t->scalar("SELECT id FROM mensole WHERE scaffale_id = {$shelfB} LIMIT 1");
$db->query("INSERT INTO posizioni (scaffale_id, mensola_id, genere_id, ordine) VALUES ({$shelfB}, {$mensola}, {$prosaChild}, 1)");
$posizione = (int) $db->insert_id;
$single = $mkBook('PlacedSingle', ['posizione_id' => $posizione, 'scaffale_id' => $shelfB, 'mensola_id' => $mensola]);
$bulk = $mkBook('PlacedBulk', ['posizione_id' => $posizione, 'scaffale_id' => $shelfB, 'mensola_id' => $mensola]);
(new LibriController())->delete($factory->createServerRequest('POST', "/admin/books/delete/{$single}"), new SlimResponse(), $db, $single);
$row = $bookRow($single);
$t->check($row['deleted_at'] !== null && $row['posizione_id'] === null, 'single delete clears posizione_id', var_export($row['posizione_id'], true));
(new LibriApiController())->bulkDelete($factory->createServerRequest('POST', '/api/libri/bulk-delete')->withParsedBody(['ids' => [$bulk]]), new SlimResponse(), $db);
$row = $bookRow($bulk);
$t->check($row['deleted_at'] !== null && $row['posizione_id'] === null, 'bulk delete clears posizione_id', var_export($row['posizione_id'], true));

// ── #598 suggestion on a shelf with a free position ──────────────────────────
// The shelf level was read with a statement left open, so the next query on the
// connection was refused as soon as the shelf had a free row in `posizioni`.
$t->section('#598 placement suggestion when the shelf has a free position');
$r = $call(static fn () => $controller->suggest(
    $factory->createServerRequest('GET', '/api/collocazione/suggerisci')->withQueryParams(['genere_id' => $prosaChild]),
    new SlimResponse(),
    $db
));
$t->check($r['threw'] === null && $r['status'] === 200, 'the endpoint answers instead of throwing', (string) $r['threw']);
$t->check(
    ($r['json']['scaffale_id'] ?? null) === $shelfB && ($r['json']['mensola_id'] ?? null) === $mensola && ($r['json']['posizione_id'] ?? null) === $posizione,
    'it suggests the free position of the shelf',
    json_encode($r['json'])
);
$t->check(($r['json']['collocazione'] ?? null) === "Z{$code}B-1-01", 'and names bookcase, level and position', json_encode($r['json']));

// ── #600 suggested number = number the form fills in ─────────────────────────
// The text took its number from `posizioni.ordine`, the field from the next
// free number on the shelf: one click could show 01 and fill in 6.
$t->section('#600 the suggestion and the position field show the same number');
$suggest = static fn (array $query): array => $call(static fn () => $controller->suggest(
    $factory->createServerRequest('GET', '/api/collocazione/suggerisci')->withQueryParams($query),
    new SlimResponse(),
    $db
));
$next = static fn (array $query): array => $call(static fn () => $controller->nextPosition(
    $factory->createServerRequest('GET', '/api/collocazione/next')->withQueryParams($query),
    new SlimResponse(),
    $db
));
$placed = $mkBook('PlacedAtFive', ['scaffale_id' => $shelfB, 'mensola_id' => $mensola, 'posizione_progressiva' => 5]);
$s = $suggest(['genere_id' => $prosaChild]);
$n = $next(['scaffale_id' => $shelfB, 'mensola_id' => $mensola]);
$t->check(($n['json']['next_position'] ?? null) === 6, 'the field gets the number after the highest one', $n['threw'] ?? json_encode($n['json']));
$t->check(($s['json']['collocazione'] ?? null) === "Z{$code}B-1-06" && $s['json']['collocazione'] === $n['json']['collocazione'], 'a new book: the suggestion names the same number', $s['threw'] ?? json_encode($s['json']));
$s = $suggest(['genere_id' => $prosaChild, 'book_id' => $placed]);
$n = $next(['scaffale_id' => $shelfB, 'mensola_id' => $mensola, 'book_id' => $placed]);
$t->check(($n['json']['next_position'] ?? null) === 5 && ($s['json']['collocazione'] ?? null) === "Z{$code}B-1-05", 'a book already on that shelf keeps its number in both', json_encode([$s['json'], $n['json']]));
// The same number on two books of one shelf: neither endpoint may offer it again.
$mkBook('AlsoAtFive', ['scaffale_id' => $shelfB, 'mensola_id' => $mensola, 'posizione_progressiva' => 5]);
$s = $suggest(['genere_id' => $prosaChild, 'book_id' => $placed]);
$n = $next(['scaffale_id' => $shelfB, 'mensola_id' => $mensola, 'book_id' => $placed]);
$t->check(($n['json']['next_position'] ?? null) === 6 && ($s['json']['collocazione'] ?? null) === "Z{$code}B-1-06", 'a number another book also has is replaced by the next free one in both', json_encode([$s['json'], $n['json']]));
// Another operator takes the number right after it was computed.
$racing = new class ($db) extends CollocationRepository {
    /** @var (callable(int): void)|null */
    public $afterFirstCount = null;

    public function computeNextProgressiva(int $scaffaleId, int $mensolaId, ?int $excludeBookId = null): int
    {
        $position = parent::computeNextProgressiva($scaffaleId, $mensolaId, $excludeBookId);
        $hook = $this->afterFirstCount;
        $this->afterFirstCount = null;
        if ($hook !== null) {
            $hook($position);
        }
        return $position;
    }
};
$taken = 0;
$racing->afterFirstCount = static function (int $position) use ($mkBook, $shelfB, $mensola, &$taken): void {
    $taken = $position;
    $mkBook('TakenMeanwhile', ['scaffale_id' => $shelfB, 'mensola_id' => $mensola, 'posizione_progressiva' => $position]);
};
$position = $racing->progressivaForBook($shelfB, $mensola);
$t->check($taken === 6 && $position === 7, 'a number taken while it was being computed is not offered', "taken {$taken}, offered {$position}");
$s = $suggest(['genere_id' => $teatroChild]);
$t->check(($s['json']['scaffale_id'] ?? null) === $shelfT && ($s['json']['collocazione'] ?? null) === "Z{$code}T", 'a bookcase without shelves is still suggested by its code', $s['threw'] ?? json_encode($s['json']));

// ── M1 unguarded UPDATE libri ────────────────────────────────────────────────
$t->section('M1 cover / LibraryThing writers leave an archived book alone');
$libri = new LibriController();
$invoke = static function (string $method, array $args) use ($libri): void {
    $m = new ReflectionMethod($libri, $method);
    $m->setAccessible(true);
    $m->invokeArgs($libri, $args);
};
$archived = $mkBook('ArchivedCover', ['copertina_url' => '/uploads/copertine/original.jpg', 'deleted_at' => date('Y-m-d H:i:s')]);
$invoke('handleCoverUrl', [$db, $archived, '/uploads/copertine/zz-new-local.jpg']);
$t->check($bookRow($archived)['copertina_url'] === '/uploads/copertine/original.jpg', 'a local cover path is not written on an archived book', (string) $bookRow($archived)['copertina_url']);
$invoke('handleCoverUrl', [$db, $archived, 'https://library.example/uploads/copertine/zz-new-absolute.jpg']);
$t->check($bookRow($archived)['copertina_url'] === '/uploads/copertine/original.jpg', 'nor an absolute URL of our own uploads', (string) $bookRow($archived)['copertina_url']);
$liveCover = $mkBook('LiveCover', ['copertina_url' => '/uploads/copertine/original.jpg']);
$invoke('handleCoverUrl', [$db, $liveCover, '/uploads/copertine/zz-new-local.jpg']);
$t->check($bookRow($liveCover)['copertina_url'] === '/uploads/copertine/zz-new-local.jpg', 'a live book still gets its cover');
if (array_key_exists('lt_fields_visibility', $bookRow($archived))) {
    $ltFields = array_keys(\App\Support\LibraryThingInstaller::getLibraryThingFields());
    $invoke('saveLtVisibility', [$db, $archived, [$ltFields[0] => '1']]);
    $t->check($bookRow($archived)['lt_fields_visibility'] === null, 'LibraryThing visibility is not written on an archived book', (string) $bookRow($archived)['lt_fields_visibility']);
    $invoke('saveLtVisibility', [$db, $liveCover, [$ltFields[0] => '1']]);
    $t->check($bookRow($liveCover)['lt_fields_visibility'] !== null, 'a live book still gets it');
} else {
    echo "  --   LibraryThing columns not installed in this database: visibility check not applicable\n";
}

// ── M2 API ───────────────────────────────────────────────────────────────────
$t->section('M2 books of a publisher, and limit=-1');
$db->query("INSERT INTO editori (nome) VALUES ('" . $db->real_escape_string("{$prefix} Pub") . "')");
$publisher = (int) $db->insert_id;
$genre = $mkGenre('ApiGenre', null);
$noAuthor = $mkBook('NoAuthor', ['editore_id' => $publisher, 'genere_id' => $genre]);
$api = new LibriApiController();
$r = $call(static fn () => $api->getByPublisher($factory->createServerRequest('GET', "/api/libri/publisher/{$publisher}"), new SlimResponse(), $db, $publisher));
$ids = is_array($r['json']) ? array_map('intval', array_column($r['json'], 'id')) : [];
$t->check(in_array($noAuthor, $ids, true), 'a book without authors is listed under its publisher', $r['threw'] ?? json_encode($ids));
$t->check(count($ids) === count(array_unique($ids)), 'each book is listed once');
$r = $call(static fn () => $api->byGenre($factory->createServerRequest('GET', '/api/libri/genre/1')->withQueryParams(['genre_id' => $genre, 'limit' => '-1']), new SlimResponse(), $db));
$t->check($r['threw'] === null && $r['status'] === 200, 'books by genre: limit=-1 is answered', (string) $r['threw']);
$genres = new GeneriApiController();
$r = $call(static fn () => $genres->search($factory->createServerRequest('GET', '/api/generi/search')->withQueryParams(['q' => $prefix, 'limit' => '-1']), new SlimResponse(), $db));
$t->check($r['threw'] === null && $r['status'] === 200 && is_array($r['json']) && count($r['json']) >= 1, 'genre search: limit=-1 is answered, with results', (string) $r['threw']);
$r = $call(static fn () => $genres->listGeneri($factory->createServerRequest('GET', '/api/generi')->withQueryParams(['limit' => '-1']), new SlimResponse(), $db));
$t->check($r['threw'] === null && $r['status'] === 200, 'genre list: limit=-1 is answered', (string) $r['threw']);
$r = $call(static fn () => $genres->listGeneri($factory->createServerRequest('GET', '/api/generi')->withQueryParams(['limit' => '100000']), new SlimResponse(), $db));
$t->check($r['threw'] === null && is_array($r['json']) && count($r['json']) <= 100, 'genre list: the upper bound still holds');

// ── M3 series ────────────────────────────────────────────────────────────────
$t->section('M3 series: no write on GET, merge lands on the target');
$series = new CollaneController();
$phantom = "{$prefix} Phantom";
$r = $call(static fn () => $series->show($factory->createServerRequest('GET', '/admin/series/detail')->withQueryParams(['nome' => $phantom]), new SlimResponse(), $db));
$t->check($r['threw'] === null, 'opening an unknown series does not fail', (string) $r['threw']);
$t->check((int) $t->scalar("SELECT COUNT(*) FROM collane WHERE nome = '" . $db->real_escape_string($phantom) . "'") === 0, 'and does not create it');
$legacy = "{$prefix} Legacy";
$mkBook('InLegacySeries', ['collana' => $legacy]);
$r = $call(static fn () => $series->show($factory->createServerRequest('GET', '/admin/series/detail')->withQueryParams(['nome' => $legacy]), new SlimResponse(), $db));
$t->check($r['threw'] === null && (int) $t->scalar("SELECT COUNT(*) FROM collane WHERE nome = '" . $db->real_escape_string($legacy) . "'") === 1, 'a series that exists only on its books still gets its row when opened (unchanged)', (string) $r['threw']);
$source = "{$prefix} Source";
$target = "{$prefix} Target";
$db->query("INSERT INTO collane (nome) VALUES ('" . $db->real_escape_string($source) . "'), ('" . $db->real_escape_string($target) . "')");
$r = $call(static fn () => $series->merge($factory->createServerRequest('POST', '/admin/series/merge')->withParsedBody(['source' => $source, 'target' => $target]), new SlimResponse(), $db));
$t->check(str_contains($r['location'], '/admin/series/detail?nome=' . urlencode($target)), 'the merge redirects to the target series page', $r['threw'] ?? $r['location']);
$r = $call(static fn () => $series->show($factory->createServerRequest('GET', '/admin/series/detail')->withQueryParams(['nome' => $target]), new SlimResponse(), $db));
$t->check($r['threw'] === null && $r['status'] === 200, 'an existing series page still opens', (string) $r['threw']);

// ── M4 genre merge ───────────────────────────────────────────────────────────
$t->section('M4 merging a sub-genre into its parent');
$parent = $mkGenre('Parent', null);
$child = $mkGenre('Child', $parent);
$sibling = $mkGenre('Sibling', $parent);
$inChild = $mkBook('InChild', ['genere_id' => $parent, 'sottogenere_id' => $child]);
$inSibling = $mkBook('InSibling', ['genere_id' => $parent, 'sottogenere_id' => $sibling]);
(new GenereRepository($db))->merge($child, $parent);
$row = $bookRow($inChild);
$t->check((int) $row['genere_id'] === $parent, 'the book keeps its genre');
$t->check($row['sottogenere_id'] === null, 'its sub-genre is cleared, not set equal to the genre', var_export($row['sottogenere_id'], true));
$t->check((int) $bookRow($inSibling)['sottogenere_id'] === $sibling, 'a book of another sub-genre is untouched');

$t->finish();
