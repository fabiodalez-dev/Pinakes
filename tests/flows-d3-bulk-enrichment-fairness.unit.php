<?php
declare(strict_types=1);

/**
 * D3-A7 — bulk enrichment: starvation, hot-linked covers, duplicate authors.
 *
 * 1. findPending() always returned the lowest ids that still lacked a cover or
 *    a description. Books the sources do not know (or that have no description
 *    anywhere) never leave that set, so once twenty of them sat at the front
 *    every batch — cron, admin button, Mobile API — processed the same twenty
 *    for ever and no other book was ever enriched.
 *    Now the batches walk the catalogue: a persisted cursor (system_settings,
 *    bulk_enrich/cursor) makes each batch continue after the last book the
 *    previous one tried, wrapping at the end.
 * 2. The scraped cover URL was stored as it came: a hot link to a third
 *    party, while every other path downloads the file (CSV import, book form).
 * 3. findOrCreateAuthor() matched the raw name only, so "Levi, Primo" was
 *    created next to an existing "Primo Levi".
 *
 * The service runs against a disposable database built from schema.sql (a
 * batch picks books from the whole catalogue: on the shared database it would
 * rewrite other people's fixtures), with the E2E scraper stub the application
 * already ships (no network). The cover downloader is injected; the author
 * resolver is private and has no public path that works without a network
 * scrape, so it is called through reflection.
 *
 * 4. A cover downloaded for a save that then rolls back stayed in uploads as
 *    an orphan file; and a book missing only cover and authors lost the
 *    scraped authors when the cover download failed (nothing left to UPDATE,
 *    early return). The scraper is injected for this section.
 *
 * The same disposable database serves a D3-M6 check (section 0): the three
 * long-running JSON endpoints release the PHP session lock.
 *
 * Run: php tests/flows-d3-bulk-enrichment-fairness.unit.php
 */

use App\Services\BulkEnrichmentService;

// Buffered: section 0 opens PHP sessions, which the CLI refuses once output
// has been written. Flushed at exit.
ob_start();

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/helpers/hardening-sandbox-db.php';

$passed = 0;
$failed = 0;
$check = static function (bool $ok, string $label, string $detail = '') use (&$passed, &$failed): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $label . ($ok || $detail === '' ? '' : "  [{$detail}]") . PHP_EOL;
    $ok ? $passed++ : $failed++;
};

$sandbox = hardeningSandboxDb('d3enrich');
if ($sandbox === null) {
    fwrite(STDERR, "FAIL: no database configured — this suite is mandatory\n");
    exit(1);
}
$db = $sandbox['db'];
set_exception_handler(static function (Throwable $e) use ($sandbox): void {
    $sandbox['drop']();
    fwrite(STDERR, 'FAIL: uncaught ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . PHP_EOL);
    exit(1);
});

// The stub the E2E suite uses: 9999999999999 is "unknown to every source",
// any other ISBN gets a title, a cover URL and a description.
$_ENV['PINAKES_E2E_SCRAPER_STUB'] = '1';
putenv('PINAKES_E2E_SCRAPER_STUB=1');

// ── 0. long requests release the session lock (D3-M6) ───────────────────────
// PHP holds the session file locked for the whole request: while a ten-minute
// cover sync or an enrichment batch runs, every other tab of the same operator
// waits. The three long JSON endpoints now release it when their route says
// they are the top-level request. Run first, on the still empty catalogue, so
// neither endpoint has a book to work on.
echo PHP_EOL . '0. long requests release the session lock' . PHP_EOL;
ini_set('session.use_cookies', '0');
ini_set('session.cache_limiter', '');
ini_set('session.save_path', sys_get_temp_dir());
$factory = new Slim\Psr7\Factory\ServerRequestFactory();
$longRequests = [
    'bulk enrichment batch' => static fn ($request) => (new App\Controllers\BulkEnrichController())->start($request, new Slim\Psr7\Response(), $db),
    'cover sync' => static fn ($request) => (new App\Controllers\LibriController())->syncCovers($request, new Slim\Psr7\Response(), $db),
    'single cover fetch' => static fn ($request) => (new App\Controllers\LibriController())->fetchCover($request, new Slim\Psr7\Response(), $db, 999999),
];
foreach ($longRequests as $label => $call) {
    session_start();
    $_SESSION['user'] = ['id' => 1, 'tipo_utente' => 'admin', 'stato' => 'attivo'];
    $call($factory->createServerRequest('POST', '/x'));
    $check(session_status() === PHP_SESSION_ACTIVE, "{$label}: called in process (Mobile API), the caller's session stays open");
    $call($factory->createServerRequest('POST', '/x')->withAttribute('session.release_lock', true));
    $check(session_status() !== PHP_SESSION_ACTIVE, "{$label}: as the top-level request, the session lock is released");
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
}
$_SESSION = [];

$other = hardeningSandboxConnect($sandbox['name']);
$lock = App\Services\BulkEnrichmentService::lockName($other);
try {
    $acquired = $other->query("SELECT GET_LOCK('{$lock}', 0)")->fetch_row()[0];
    $check((int) $acquired === 1, 'a concurrent worker acquired the batch lock');
    $request = $factory->createServerRequest('POST', '/x');
    $busy = $longRequests['bulk enrichment batch']($request);
    $payload = json_decode((string) $busy->getBody(), true);
    $check($busy->getStatusCode() === 409 && ($payload['success'] ?? null) === false && !empty($payload['error']),
        'the operator gets a conflict while another worker is running');
} finally {
    // A client disconnect can return before the server processes QUIT.
    // Wait for the same explicit release that the production worker uses.
    $released = $other->query("SELECT RELEASE_LOCK('{$lock}')")->fetch_row()[0];
    $other->close();
}
$check((int) $released === 1, 'the worker released the batch lock before retry');
$check($longRequests['bulk enrichment batch']($request)->getStatusCode() === 200, 'the operator can retry after the worker finishes');

// The endpoints above arm their own set_time_limit(); it must not cut this
// script short. Sessions are done: stop buffering the output.
set_time_limit(0);
ob_end_flush();

$mkBook = static function (string $title, array $cols) use ($db): int {
    $set = '';
    foreach ($cols as $col => $value) {
        $set .= ", `{$col}` = '" . $db->real_escape_string((string) $value) . "'";
    }
    $db->query("INSERT INTO libri SET titolo = '" . $db->real_escape_string($title) . "', copie_totali = 1, copie_disponibili = 1, created_at = NOW(), updated_at = NOW(){$set}");
    return (int) $db->insert_id;
};
$book = static fn (int $id): array => $db->query("SELECT * FROM libri WHERE id = {$id} AND deleted_at IS NULL")->fetch_assoc() ?? [];
/** @return list<int> the ids one batch tried, in order */
$batchIds = static function (BulkEnrichmentService $service, int $limit): array {
    $summary = $service->enrichBatch($limit);
    return array_map(static fn (array $d): int => (int) $d['book_id'], $summary['details']);
};

// ── 1. fairness ──────────────────────────────────────────────────────────────
echo PHP_EOL . '1. batches walk the catalogue instead of retrying its first books' . PHP_EOL;
$unknown1 = $mkBook('Unknown to the sources (isbn13)', ['isbn13' => '9999999999999']);
$unknown2 = $mkBook('Unknown to the sources (ean)', ['ean' => '9999999999999']);
$known = $mkBook('Known to the sources', ['isbn13' => '9780000000019']);
$localCover = '/uploads/copertine/d3-enrich-local.jpg';
$service = new BulkEnrichmentService($db, static fn (string $url): string => $localCover);

$tried = [];
for ($i = 0; $i < 3; $i++) {
    $tried = array_merge($tried, $batchIds($service, 1));
}
$check($tried === [$unknown1, $unknown2, $known], 'three batches of one try three different books', json_encode($tried));
$check((string) ($book($known)['descrizione'] ?? '') !== '', 'the book behind two unknown ones gets enriched');
$check($batchIds($service, 1) === [$unknown1], 'after the last book the walk starts again from the first', '');
$check($batchIds(new BulkEnrichmentService($db), 1) === [$unknown2], 'the position survives between requests (a new service instance continues)');
$later = $mkBook('Added later', ['isbn13' => '9780000000026']);
$ids = $batchIds($service, 20);
$check($ids === [$later, $unknown1, $unknown2], 'a batch larger than what is left wraps around without repeating a book', json_encode($ids));
$check(count($service->findPending(20)) === 2, 'findPending() still reports every pending book');

// ── 2. cover ─────────────────────────────────────────────────────────────────
echo PHP_EOL . '2. the cover is stored as a local file' . PHP_EOL;
$check(($book($known)['copertina_url'] ?? null) === $localCover, 'the downloaded file path is stored, not the remote URL', (string) ($book($known)['copertina_url'] ?? 'NULL'));
$noDownload = $mkBook('Cover host down', ['isbn13' => '9780000000033']);
$failing = new BulkEnrichmentService($db, static function (string $url): string {
    throw new RuntimeException('host unreachable');
});
$result = $failing->enrichBook($noDownload);
$row = $book($noDownload);
$check(($row['copertina_url'] ?? null) === null || $row['copertina_url'] === '', 'a failed download leaves the cover empty (never the remote URL)', (string) ($row['copertina_url'] ?? ''));
$check($result['status'] === 'enriched' && (string) ($row['descrizione'] ?? '') !== '', 'the rest of the enrichment still lands', json_encode($result));
$existing = $mkBook('Has a cover', ['isbn13' => '9780000000040', 'copertina_url' => '/uploads/copertine/mine.jpg']);
$service->enrichBook($existing);
$check(($book($existing)['copertina_url'] ?? '') === '/uploads/copertine/mine.jpg', 'an existing cover is never replaced');

// ── 3. authors ───────────────────────────────────────────────────────────────
echo PHP_EOL . '3. scraped authors resolve to the existing author' . PHP_EOL;
$db->query("INSERT INTO autori (nome) VALUES ('Primo Levi')");
$levi = (int) $db->insert_id;
$resolve = new ReflectionMethod($service, 'findOrCreateAuthor');
$resolve->setAccessible(true);
$check($resolve->invoke($service, 'Levi, Primo') === $levi, '"Levi, Primo" is the existing "Primo Levi"');
$check((int) $db->query('SELECT COUNT(*) FROM autori')->fetch_row()[0] === 1, 'no second author row is created');
$new = $resolve->invoke($service, 'Calvino, Italo');
$check(is_int($new) && $new !== $levi && $resolve->invoke($service, 'Italo Calvino') === $new, 'an unknown author is created once, whatever the spelling');

// ── 4. a failed save leaves no file behind; authors land on their own ───────
echo PHP_EOL . '4. failed saves and books where only the authors are missing' . PHP_EOL;
$coversDir = dirname(__DIR__) . '/public/uploads/copertine';
$madeFiles = [];
// A downloader that really writes a file, as CoverController::downloadFromUrl() does.
$writingDownloader = static function (string $url) use ($coversDir, &$madeFiles): string {
    if (!is_dir($coversDir)) {
        mkdir($coversDir, 0755, true);
    }
    $name = 'd3-enrich-' . bin2hex(random_bytes(6)) . '.jpg';
    file_put_contents($coversDir . '/' . $name, 'jpeg bytes');
    $madeFiles[] = $coversDir . '/' . $name;
    return '/uploads/copertine/' . $name;
};
$scraperFor = static fn (array $data): Closure => static fn (string $isbn): array => $data;
try {
    // (a) The UPDATE fails after the cover was downloaded: the transaction is
    // rolled back, and the file nobody points at must go with it.
    $db->query("CREATE TRIGGER d3_enrich_boom BEFORE UPDATE ON libri FOR EACH ROW BEGIN IF NEW.lingua = 'boom' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'forced failure'; END IF; END");
    $doomed = $mkBook('Update fails', ['isbn13' => '9780000000057']);
    $service = new BulkEnrichmentService($db, $writingDownloader, $scraperFor(['title' => 'T', 'image' => 'https://example.test/a.jpg', 'description' => 'D', 'language' => 'boom']));
    $before = count($madeFiles);
    $result = $service->enrichBook($doomed);
    $file = $madeFiles[$before] ?? null;
    $check($result['status'] === 'error' && (string) ($book($doomed)['copertina_url'] ?? '') === '', 'the failed save stores nothing', json_encode($result));
    $check($file !== null && !is_file($file), 'and the cover file it downloaded is removed (no orphan in uploads)', (string) $file);
    $db->query('DROP TRIGGER d3_enrich_boom');
    // Control: the same download kept when the save commits.
    $fine = $mkBook('Update works', ['isbn13' => '9780000000064']);
    $service = new BulkEnrichmentService($db, $writingDownloader, $scraperFor(['title' => 'T', 'image' => 'https://example.test/b.jpg', 'description' => 'D']));
    $result = $service->enrichBook($fine);
    $stored = (string) ($book($fine)['copertina_url'] ?? '');
    $check($result['status'] === 'enriched' && $stored !== '' && is_file($coversDir . '/' . basename($stored)), 'a committed save keeps its file', $stored);

    // (b) Cover and authors missing, everything else present; the cover host
    // fails. No book column can be written, but the scraped authors can.
    $authorless = $mkBook('Only authors missing', ['isbn13' => '9780000000071', 'descrizione' => 'Already described']);
    $service = new BulkEnrichmentService($db, static function (string $url): string {
        throw new RuntimeException('host unreachable');
    }, $scraperFor(['title' => 'T', 'image' => 'https://example.test/c.jpg', 'authors' => ['Natalia Ginzburg']]));
    $result = $service->enrichBook($authorless);
    $names = array_column($db->query("SELECT a.nome FROM libri_autori la JOIN autori a ON a.id = la.autore_id WHERE la.libro_id = {$authorless}")->fetch_all(MYSQLI_ASSOC), 'nome');
    $check($names === ['Natalia Ginzburg'], 'the scraped author is saved although no book field changed', json_encode($names));
    $check($result['status'] === 'enriched', 'and the book is reported as enriched, not skipped', json_encode($result));

    // (c) The number in the series arrives with the series, never without it.
    $answer = ['title' => 'T', 'description' => 'D', 'series' => 'Oscar', 'numero_serie' => '12'];
    $number = static fn (int $id): array => [
        (string) ($book($id)['numero_serie'] ?? ''),
        (string) ($db->query("SELECT numero_serie FROM libri_collane WHERE libro_id = {$id}")->fetch_row()[0] ?? ''),
    ];
    $service = new BulkEnrichmentService($db, null, $scraperFor($answer));
    $seriesless = $mkBook('No series yet', ['isbn13' => '9780000000088']);
    $service->enrichBook($seriesless);
    $check($number($seriesless) === ['12', '12'], 'the series number is saved with the series', json_encode($number($seriesless)));
    $numbered = $mkBook('Number typed by hand', ['isbn13' => '9780000000095', 'numero_serie' => '7']);
    $service->enrichBook($numbered);
    $check($number($numbered) === ['7', '7'], 'a number already there is not replaced', json_encode($number($numbered)));
    $other = $mkBook('Another series', ['isbn13' => '9780000000101', 'collana' => 'Mine']);
    $service->enrichBook($other);
    $check((string) ($book($other)['numero_serie'] ?? '') === '', 'nor is one added to a series of one\'s own');

    $complete = $mkBook('Missing pages only', ['isbn13' => '9780000000156', 'copertina_url' => '/mine.jpg', 'descrizione' => 'Mine']);
    $pages = new BulkEnrichmentService($db, null, $scraperFor(['title' => 'T', 'pages' => 256, 'description' => 'D', 'series' => 'Foreign']), 'pages');
    $count = $pages->pendingCounts()['pages'];
    $check(in_array($complete, array_column($pages->findPending(100), 'id')), 'page queue includes books with artwork and description');
    $pages->enrichBook($complete);
    $check($pages->pendingCounts()['pages'] === $count - 1, 'page count updates');
    $row = $book($complete);
    $check(empty($row['collana']) && $row['descrizione'] === 'Mine', 'a targeted batch only fills its selected field');
    $check($pages->enrichBook($complete)['status'] === 'skipped', 'a second pass skips populated pages');

    // (d) The sources take seconds to answer, and a cataloguer may save the
    // book meanwhile: what they typed stays, the rest is still filled in.
    $typedMeanwhile = static function (string $title, string $isbn, string $set, array $extra = []) use ($db, $mkBook, $answer, $writingDownloader): array {
        $id = $mkBook($title, ['isbn13' => $isbn]);
        $service = new BulkEnrichmentService($db, $writingDownloader, static function (string $code) use ($db, $id, $set, $answer, $extra): array {
            $db->query("UPDATE libri SET {$set} WHERE id = {$id} AND deleted_at IS NULL");
            return $extra + $answer;
        });
        return [$id, $service->enrichBook($id)];
    };
    [$changed, $outcome] = $typedMeanwhile('Changed edition', '9780000000163', "isbn13 = '9780000000170'");
    $check($outcome['status'] === 'skipped' && empty($book($changed)['descrizione']), 'discard an answer for a previous identifier');
    [$raced] = $typedMeanwhile('Number typed meanwhile', '9780000000118', "numero_serie = '7'");
    $check($number($raced) === ['7', '7'], 'a number typed while the sources answered is kept', json_encode($number($raced)));
    $check((string) ($book($raced)['descrizione'] ?? '') === 'D', 'and the empty fields are still filled');
    [$raced] = $typedMeanwhile('Series typed meanwhile', '9780000000125', "collana = 'Mine'");
    $row = $book($raced);
    $check([$row['collana'], (string) $row['numero_serie']] === ['Mine', ''], 'a series typed meanwhile is kept, without the number of the other one', json_encode([$row['collana'], $row['numero_serie']]));
    $before = count($madeFiles);
    [$raced, $result] = $typedMeanwhile('Everything typed meanwhile', '9780000000132', "copertina_url = '/uploads/copertine/mine.jpg', descrizione = 'Mine', collana = 'Mine'", ['image' => 'https://example.test/d.jpg']);
    $row = $book($raced);
    $check([$row['copertina_url'], $row['descrizione']] === ['/uploads/copertine/mine.jpg', 'Mine'], 'so are a cover and a description', json_encode([$row['copertina_url'], $row['descrizione']]));
    $check(isset($madeFiles[$before]) && !is_file($madeFiles[$before]), 'the cover downloaded for nothing is removed');
    $check($result['status'] === 'skipped' && $result['fields_updated'] === [], 'and the book is not reported as enriched', json_encode($result));
} finally {
    $db->query('DROP TRIGGER IF EXISTS d3_enrich_boom');
    foreach ($madeFiles as $f) {
        @unlink($f);
    }
}

// The synchronous cover API must advance past failed lookups, and a
// librarian's change between lookup and write must win.
$last = (int) $db->query('SELECT MAX(id) FROM libri WHERE deleted_at IS NULL')->fetch_row()[0];
$ids = [];
foreach (range(1, 6) as $i) {
    $ids[] = $mkBook("Cover batch $i", ['isbn13' => '978999611001' . $i]);
}
$download = static function (string $isbn) use ($db, $ids): string {
    if ($isbn === '9789996110011') {
        $db->query("UPDATE libri SET copertina_url = 'manual.jpg' WHERE id = {$ids[0]} AND deleted_at IS NULL");
        return 'stale.jpg';
    }
    return $isbn === '9789996110016' ? 'final.jpg' : '';
};
$sync = static fn ($value) => (new App\Controllers\LibriController())->syncCovers(
    $request->withQueryParams(['after' => $value]), new Slim\Psr7\Response(), $db, $download
);
$check($sync(-1)->getStatusCode() === 422, 'negative cover cursor rejected');
$first = json_decode((string) $sync($last)->getBody(), true);
$check($first['total'] === 5 && $first['next_after'] === $ids[4], 'bounded cover batch advances past failed sources');
$check($first['skipped'] === 1 && $book($ids[0])['copertina_url'] === 'manual.jpg', 'cover sync preserves a concurrent edit');
$second = json_decode((string) $sync($first['next_after'])->getBody(), true);
$check($second['total'] === 1 && $second['next_after'] === null && $book($ids[5])['copertina_url'] === 'final.jpg', 'resuming downloads the final cover exactly once');

$sandbox['drop']();
echo PHP_EOL . "{$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
