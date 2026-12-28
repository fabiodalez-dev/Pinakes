<?php
declare(strict_types=1);

/**
 * What a review of the 0.9.10 features found, against the real classes and the
 * configured database:
 *   1. merging publishers dropped the public description and logo;
 *   2. merging series dropped the decisions on missing volumes;
 *   3. an old journal tab overwrote a newer private note;
 *   4. the book page listed a series twice when only its spelling differed in
 *      case, and lost the volume numbers after a bulk assignment;
 *   5. the page of a publisher ignored its profile when a namesake came first;
 *   6. a directory page past the end answered 200;
 *   7. the desk did not find an ISBN with hyphens or in its other form;
 *   8. cover sync without a cursor retried the same five books for ever.
 *
 * Run: php tests/review-0.9.10-data-and-pages.unit.php
 */

use App\Controllers\FrontendController;
use App\Controllers\LibriController;
use App\Models\PublisherRepository;
use App\Models\SeriesRepository;
use App\Services\LibraryDesk;
use App\Services\ReaderJournal;
use App\Support\PublisherProfile;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as SlimResponse;

$x = require __DIR__ . '/helpers/shared-isbn-427.php';
$t = $x->t;
$db = $t->db;
$name = 'ZZ_R0910_' . $t->run;
$like = $db->real_escape_string($name) . '%';
$_SESSION = [];
$readers = [];
$savedCursor = $t->scalar("SELECT setting_value FROM system_settings WHERE category = 'cover_sync' AND setting_key = 'cursor'");
$t->onCleanup(static function () use ($db, $like, &$readers, $savedCursor): void {
    $db->query("DELETE FROM libri WHERE titolo LIKE '{$like}'");
    $db->query("DELETE FROM editori WHERE nome LIKE '{$like}'");
    $db->query("DELETE FROM collane WHERE nome LIKE '{$like}'");
    foreach ($readers as $id) {
        $db->query("DELETE FROM utenti WHERE id = {$id}");
    }
    $db->query("DELETE FROM system_settings WHERE category = 'cover_sync' AND setting_key = 'cursor'");
    if ($savedCursor !== null) {
        $db->query("INSERT INTO system_settings (category, setting_key, setting_value) VALUES ('cover_sync', 'cursor', '" . (int) $savedCursor . "')");
    }
});
$requests = new ServerRequestFactory();
$insert = static function (string $table, array $row) use ($db): int {
    $columns = implode(', ', array_map(static fn (string $c): string => "`{$c}`", array_keys($row)));
    $db->prepare("INSERT INTO `{$table}` ({$columns}) VALUES (" . implode(', ', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));
    return (int) $db->insert_id;
};
$publisher = static fn (string $label): int => $insert('editori', ['nome' => "{$name} {$label}"]);

$t->section('1. merging publishers keeps the public profile');
[$primary, $duplicate, $second] = [$publisher('A'), $publisher('B'), $publisher('C')];
PublisherProfile::save($db, $duplicate, 'About B', 'bG9nbw==');
PublisherProfile::save($db, $second, 'About C', 'b3RoZXI=');
(new PublisherRepository($db))->mergePublishers([$primary, $duplicate, $second], $primary);
$t->check(PublisherProfile::read($db, $primary) === ['public_description' => 'About B', 'logo_png' => 'bG9nbw=='], 'a primary without a profile inherits the first one', json_encode(PublisherProfile::read($db, $primary)));
[$primary, $duplicate] = [$publisher('D'), $publisher('E')];
PublisherProfile::save($db, $primary, 'About D', null);
PublisherProfile::save($db, $duplicate, 'About E', 'bG9nbw==');
(new PublisherRepository($db))->mergePublishers([$primary, $duplicate], $primary);
$t->check(PublisherProfile::read($db, $primary) === ['public_description' => 'About D', 'logo_png' => 'bG9nbw=='], 'its own text stays, only what is empty is filled', json_encode(PublisherProfile::read($db, $primary)));

$t->section('2. merging series keeps the decisions');
$series = new SeriesRepository($db);
$from = $insert('collane', ['nome' => "{$name} From"]);
$to = $insert('collane', ['nome' => "{$name} To"]);
$decision = static fn (int $collana, string $work, string $what): int => $insert('series_reviews', ['collana_id' => $collana, 'series_key' => 'OL1L', 'work_key' => $work, 'title' => 'T', 'position_label' => '1', 'decision' => $what]);
$decision($from, 'OL1W', 'missing');
$decision($from, 'OL2W', 'ignore');
$decision($to, 'OL2W', 'other');
$series->mergeSeries("{$name} From", "{$name} To");
$kept = array_column($db->query("SELECT work_key, decision FROM series_reviews WHERE collana_id = {$to} ORDER BY work_key")->fetch_all(MYSQLI_ASSOC), 'decision', 'work_key');
$t->check($kept === ['OL1W' => 'missing', 'OL2W' => 'other'], 'they move to the target, whose own decision wins', json_encode($kept));

$t->section('3. an old journal tab');
$readers[] = $reader = $insert('utenti', ['nome' => 'J', 'cognome' => 'R', 'email' => "{$name}@example.test", 'password' => 'x', 'codice_tessera' => substr($name, -18), 'stato' => 'attivo']);
$book = $x->book('Journal');
$journal = new ReaderJournal($db, $reader);
$entry = ['book' => $book, 'session' => 1, 'state' => 'reading', 'unit' => 'minutes', 'progress' => '10', 'note' => 'first'];
$revision = static fn (): string => method_exists(ReaderJournal::class, 'revision') ? ReaderJournal::revision($journal->entries($book)[0]) : '';
$empty = $revision();
$t->check($journal->save($entry + ['revision' => $empty]), 'the first note of a book is saved');
$loaded = $revision();
$t->check($journal->save(['note' => 'a long note', 'revision' => $loaded] + $entry), 'the page that is up to date saves');
$t->check(!$journal->save(['progress' => '12', 'revision' => $loaded] + $entry) && $journal->entries($book)[0]['note'] === 'a long note', 'the page left open does not overwrite the newer note', (string) $journal->entries($book)[0]['note']);
$t->check(!$journal->save(['progress' => '12', 'revision' => $empty] + $entry), 'nor does one opened before the first note');
$t->check($journal->save(['note' => 'a long note', 'revision' => $loaded] + $entry), 'sending the same form twice is not a conflict');

$_SESSION = ['user' => ['id' => $reader]];
$dashboard = new App\Controllers\UserDashboardController();
$posted = ['note' => 'typed in the old tab', 'revision' => $empty] + $entry;
$dashboard->saveReading($requests->createServerRequest('POST', '/x')->withParsedBody($posted), new SlimResponse(), $db);
$kept = $_SESSION['journal_unsaved'] ?? [];
$t->check(($kept['note'] ?? '') === 'typed in the old tab' && ($kept['conflict'] ?? false) === true, 'the refused text is kept for the next page');
$html = (string) $dashboard->index($requests->createServerRequest('GET', '/x')->withQueryParams(['reading' => (string) $book]), new SlimResponse(), $db)->getBody();
$t->check(str_contains($html, 'typed in the old tab') && str_contains($html, 'a long note') && !isset($_SESSION['journal_unsaved']), 'the page shows both, once');
$_SESSION = [];

$t->section('4. series on the book page');
$collana = $insert('collane', ['nome' => "{$name} Oscar"]);
$volume = static function (string $label, string $spelling, ?string $own, ?string $link) use ($x, $insert, $collana): int {
    $id = $x->book($label, ['collana' => $spelling, 'numero_serie' => $own]);
    $insert('libri_collane', ['libro_id' => $id, 'collana_id' => $collana, 'numero_serie' => $link, 'is_principale' => 1]);
    return $id;
};
$here = $volume('Here', "{$name} Oscar", '1', '1');
$other = $volume('Lower', mb_strtolower("{$name} Oscar"), '3', null);
$page = static function (int $id) use ($requests, $db): string {
    // The first answer is the redirect to the canonical address.
    $show = static fn (string $uri) => (new FrontendController())->bookDetailSEO($requests->createServerRequest('GET', $uri), new SlimResponse(), $db, $id);
    $response = $show('/x');
    return (string) ($response->getStatusCode() === 301 ? $show($response->getHeaderLine('Location')) : $response)->getBody();
};
$groups = method_exists($series, 'volumesBySeries') ? $series->volumesBySeries($here, "{$name} Oscar") : null;
$t->check($groups !== null && array_keys($groups) === ["{$name} Oscar"] && count($groups["{$name} Oscar"]) === 1, 'one list per series, whatever the case of the name on the book', json_encode($groups));
$t->check(($groups["{$name} Oscar"][0]['numero_serie'] ?? null) === '3', 'the number on the book is shown when the link has none');
$html = $page($here);
$t->check(substr_count($html, 'class="book-series-title"') === 1 && str_contains($html, '<span class="book-series-number">3</span>'), 'the page shows one list, with the number');

$t->section('5. publishers with the same name');
$plain = $publisher('Same');
$rich = $publisher('Same');
PublisherProfile::save($db, $rich, 'About the second one', null);
$publisherPage = static fn (int $id): string => (string) (new FrontendController())->publisherArchiveById($requests->createServerRequest('GET', '/x'), new SlimResponse(), $db, $id)->getBody();
$t->check(str_contains($publisherPage($rich), 'About the second one'), 'the page of the one asked for shows its profile');
$t->check(str_contains($publisherPage($plain), 'About the second one'), 'a page that gathers namesakes shows the profile there is');
PublisherProfile::save($db, $plain, 'About the first one', null);
$t->check(str_contains($publisherPage($rich), 'About the second one') && str_contains($publisherPage($plain), 'About the first one'), 'each one shows its own when both have it');

$t->section('6. directory pages');
$directory = static fn (string $page): int => (new FrontendController())->catalog($requests->createServerRequest('GET', '/x')->withQueryParams(['browse' => 'authors', 'page' => $page]), new SlimResponse(), $db)->getStatusCode();
$t->check($directory('99999') === 404, 'a page past the end is not found');
$t->check($directory('1') === 200, 'the first page always answers');

$t->section('7. the desk finds an ISBN as people type it');
$isbn13 = $x->isbn13(77);
$isbn10 = App\Support\IsbnFormatter::isbn13ToIsbn10($isbn13);
$found = $x->book('Desk', ['isbn13' => $isbn13]);
$desk = new LibraryDesk($db);
$search = static fn (string $code): array => array_map('intval', array_column($desk->rows('search', 1, $code), 'id'));
$t->check($search($isbn13) === [$found], 'compact');
$t->check($search(substr($isbn13, 0, 3) . '-' . substr($isbn13, 3, 2) . '-' . substr($isbn13, 5)) === [$found], 'with hyphens');
$t->check($isbn10 !== null && $search($isbn10) === [$found], 'as ISBN-10, when the record has the 13');

$t->section('8. cover sync without a cursor');
$last = (int) $t->scalar('SELECT COALESCE(MAX(id), 0) FROM libri WHERE deleted_at IS NULL');
$covers = [];
foreach (range(1, 7) as $i) {
    $covers[] = $x->book("Cover {$i}", ['isbn13' => $x->isbn13(80 + $i)]);
}
$asked = [];
$sync = static function (array $query) use ($requests, $db, &$asked): array {
    $asked = [];
    $response = (new LibriController())->syncCovers($requests->createServerRequest('POST', '/x')->withQueryParams($query), new SlimResponse(), $db, static function (string $isbn) use (&$asked): string {
        $asked[] = $isbn;
        return '';
    });
    return json_decode((string) $response->getBody(), true);
};
$db->query("INSERT INTO system_settings (category, setting_key, setting_value) VALUES ('cover_sync', 'cursor', '{$last}') ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
$codes = array_map(static fn (int $i): string => $x->isbn13(80 + $i), range(1, 7));
$first = $sync([]);
$t->check($asked === array_slice($codes, 0, 5) && $first['next_after'] === $covers[4], 'the first call tries five books', json_encode([$first, count($asked)]));
$sync([]);
$t->check($asked === array_slice($codes, 5), 'the next one goes on from there', json_encode(count($asked)));
$t->check((int) $t->scalar("SELECT setting_value FROM system_settings WHERE category = 'cover_sync' AND setting_key = 'cursor'") === 0, 'at the end it starts again from the first book');
$sync(['after' => (string) $covers[5]]);
$t->check($asked === [$codes[6]] && (int) $t->scalar("SELECT setting_value FROM system_settings WHERE category = 'cover_sync' AND setting_key = 'cursor'") === 0, 'a client that sends its own cursor does not move the stored one');

$t->section('9. requests sent one after the other');
$web = (string) file_get_contents($t->root . '/app/Routes/web.php');
foreach (['/admin/books/sync-covers', '/admin/books/bulk-enrich/start'] as $route) {
    $at = (int) strpos($web, "'{$route}'");
    $t->check($at > 0 && preg_match('/RateLimitMiddleware\((\d+), (\d+)\)/', substr($web, $at, 900), $limit) === 1 && $limit[1] / $limit[2] >= 1 / 10, "{$route} admits a batch every ten seconds", implode('/', array_slice($limit ?? [], 1)));
}
$plugin = (string) file_get_contents($t->root . '/storage/plugins/mobile-api/MobileApiPlugin.php');
$t->check(preg_match("/\[(\d+), (\d+), 'staff_cover_sync'\]/", $plugin, $limit) === 1 && $limit[1] / $limit[2] >= 1 / 10, 'so does the mobile cover sync');
$view = (string) file_get_contents($t->root . '/app/Views/admin/bulk-enrich.php');
$t->check(preg_match('/response\.status === 429.*?Retry-After.*?continue;.*?response\.json\(\)/s', $view) === 1, 'a pass over the catalogue waits at the limit instead of stopping');

$t->section('10. desk access and diagnostics');
$request = $requests->createServerRequest('GET', '/admin/desk')->withQueryParams(['queue' => 'system']);
$controller = new App\Controllers\DashboardController();
$_SESSION['user'] = ['id' => $reader, 'tipo_utente' => 'standard'];
$t->check($controller->desk($request, new SlimResponse(), $db)->getStatusCode() === 403, 'a reader cannot open the desk');
$_SESSION['user']['tipo_utente'] = 'staff';
$t->check($controller->desk($request, new SlimResponse(), $db)->getStatusCode() === 404, 'staff cannot open administrator diagnostics');
$checks = $desk->diagnostics();
$t->check(str_contains(implode(' ', array_column($checks, 1)), PHP_VERSION) && in_array('/admin/plugins', array_column($checks, 2), true), 'diagnostics report runtime version and link to plugins');

$t->section('11. private reader item and curated search');
$_SESSION['user'] = ['id' => $reader, 'tipo_utente' => 'standard'];
$add = $requests->createServerRequest('POST', '/api/user/reader-items')->withParsedBody(['kind' => 'list', 'label' => $name, 'book' => $book]);
$return = $dashboard->saveReaderItem($add, new SlimResponse(), $db);
$t->check($return->getStatusCode() === 303 && str_ends_with($return->getHeaderLine('Location'), '#reader-items')
    && $return->getHeaderLine('Cache-Control') === 'private, no-store' && !$_SESSION['reader_item_error']
    && count((new App\Services\ReaderItems($db, $reader))->entries()) === 1, 'reader item persists before private redirect');
$t->check((new ReaderJournal($db, 0))->clubPositions($book) === [], 'anonymous visitors receive no reading positions');
$paths = new App\Controllers\CuratedPathsController();
$title = $x->row($book)['titolo'];
$matches = $paths->manage($request->withQueryParams(['q' => $title]), new SlimResponse(), $db);
$t->check(in_array("book:$book", array_column(json_decode((string) $matches->getBody(), true), 'ref'), true)
    && $matches->getHeaderLine('Cache-Control') === 'private, no-store', 'path editor returns a typed reference for a matching title');
$t->check($paths->manage($add->withParsedBody([]), new SlimResponse(), $db)->getStatusCode() === 422, 'invalid path is refused');
$_SESSION = [];

$t->section('12. resume an interrupted enrichment without calling a remote catalogue');
$detail = ['book_id' => $book, 'status' => 'enriched', 'fields_updated' => ['pages']];
$db->prepare("INSERT INTO enrichment_progress (utente_id, target, libro_id, result) VALUES (?, 'pages', ?, ?)")
    ->execute([$reader, $book, json_encode($detail)]);
$enricher = new App\Services\BulkEnrichmentService($db, null, static function (): never {
    throw new RuntimeException('Unexpected provider request');
}, 'pages');
$progress = $enricher::checkpoints($db, $reader);
$replay = $enricher->enrichBatch(1, null, 0, $reader);
$t->check((int) ($progress['pages'] ?? 0) === 1 && $enricher::checkpoints($db, 0) === [], 'only the operator sees the checkpoint');
$t->check($replay['details'] === [$detail] && $replay['more'] && $replay['enriched'] === 1, 'replay preserves the CSV row and totals');

$t->section('13. publisher logo and catalogue input');
$editors = new App\Controllers\EditorsController();
$typed = (new ReflectionMethod($editors, 'typedFields'))->invoke($editors, ['nome' => $name]);
$submit = new ReflectionMethod($editors, 'publisherSubmission');
foreach ([false, true] as $remove) {
    $data = ['public_description' => 'text'] + ($remove ? ['remove_logo' => '1'] : []);
    [, $error, $logo] = $submit->invoke($editors, $request, $data, $typed);
    $t->check($error === null && $logo === ($remove ? '' : null), $remove ? 'explicit removal clears logo' : 'missing upload preserves logo');
}
$t->check(App\Support\DbcCatalogue::lookup('9780306406157', "invalid\nkey", 1) === null, 'invalid DBC token refused before HTTP');
$t->check(array_keys(App\Services\CatalogDirectory::labels()) === ['authors', 'publishers', 'series'], 'public directory sections');

$t->section('14. series decisions and request prefilling');
$index = App\Services\SeriesIndex::class;
$t->check($index::lookup(str_repeat('x', 101), []) === null, 'oversized series name rejected before remote lookup');
$gapTitle = $name . ' Missing';
$groups = ['OL1L' => [['work' => '/works/OL3W', 'book' => null, 'position' => '3', 'title' => $gapTitle]]];
$edit = ['provider' => 'OL1L', 'work' => '/works/OL3W', 'decision' => 'missing'];
$reviews = $index::review($db, $to, $groups, $edit);
$gap = (int) ($reviews['OL1L']['/works/OL3W']['id'] ?? 0);
$t->check($gap > 0, 'a missing work is recorded against the selected series');
$db->query('CREATE TEMPORARY TABLE plugins (name VARCHAR(50), is_active INT)');
try {
    $db->query("INSERT INTO plugins VALUES ('desiderata', 0)");
    $t->check(!$index::canRequest($db) && !$index::proposal($db, $gap), 'disabled requests cannot prefill a book');
    $db->query('UPDATE plugins SET is_active = 1');
    $proposal = $index::proposal($db, $gap);
    $t->check($index::canRequest($db) && ($proposal['titolo'] ?? '') === $gapTitle
        && $proposal['numero_serie'] === '3' && $proposal['is_desiderata'] === 1, 'only a missing work prefills a request');
    $index::review($db, $to, $groups, ['decision' => 'clear'] + $edit);
    $t->check(!$index::proposal($db, $gap), 'clearing a decision invalidates a previous suggestion');
} finally {
    $db->query('DROP TEMPORARY TABLE plugins');
}

$t->finish();
