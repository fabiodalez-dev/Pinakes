<?php
declare(strict_types=1);

/**
 * D3-M5, D3-B3, D3-M6 (part), D1-A2 (routes) — import rules, export, routes.
 *
 * M5. CSV import with scraping replaced the cover of a book that ALREADY had
 *     one: the rule looked at the CSV cell ("no cover in the file") and never
 *     at the book. Every other scraped field is gated; the cover was not.
 * B3. Import errors were HTML-escaped by the controller and again by the view
 *     (and by the page's JavaScript): a title like  O'Brien & Sons  was shown
 *     as  O&#039;Brien &amp; Sons.
 * M6. /admin/books/export/csv threw on a delimiter that is not one character
 *     (a 500); /proxy/cover, public, had no rate limit.
 * D1-A2. The three /admin/plugins/librarything routes let staff through.
 *
 * Real controllers, views and routes (the Slim application of web.php, built
 * in process by tests/helpers/flows-d4-harness.php) against the slot database.
 * The CSV cover rule sits in a private method reached only after a network
 * scrape, so it is called through reflection on a subclass whose only
 * override is the download itself.
 *
 * Run: php tests/flows-d3-import-rules-and-routes.unit.php
 */

use App\Controllers\CsvImportController;
use App\Controllers\LibraryThingImportController;
use App\Controllers\LibriController;
use App\Support\LibraryThingInstaller;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\Response as SlimResponse;

require __DIR__ . '/helpers/flows-d4-harness.php';
$t = require __DIR__ . '/helpers/flows-review-d3.php';
$db = $t->db;
D4::boot($t->root); // clears the slot's rate-limit bypass for this process
// The route middlewares re-read the account's role on a connection of their
// own, configured from the environment D4::db() exports.
D4::db()->close();
$prefix = 'ZZ_D3IMP_' . $t->run;
$like = $db->real_escape_string($prefix) . '%';
/** @var list<string> $files */
$files = [];
/** @var list<int> $userIds */
$userIds = [];
$t->onCleanup(static function () use ($db, $like, &$files, &$userIds): void {
    $db->query("DELETE FROM log_modifiche WHERE tabella = 'libri' AND record_id IN (SELECT id FROM (SELECT id FROM libri WHERE titolo LIKE '{$like}') x)");
    $db->query("DELETE FROM libri WHERE titolo LIKE '{$like}'");
    $db->query("DELETE FROM import_logs WHERE file_name LIKE '{$like}'");
    foreach ($userIds as $id) {
        $db->query("DELETE FROM utenti WHERE id = {$id}");
    }
    foreach ($files as $file) {
        if (is_file($file)) {
            @unlink($file);
        }
    }
});
$factory = new ServerRequestFactory();
$mkUser = static function (string $tipo) use ($db, $prefix, $t, &$userIds): int {
    $card = 'D3' . substr($t->run, 0, 8) . count($userIds);
    $email = strtolower("{$prefix}-{$tipo}@example.invalid");
    $stmt = $db->prepare("INSERT INTO utenti (codice_tessera, nome, cognome, email, password, stato, tipo_utente, email_verificata) VALUES (?, 'Flows', ?, ?, 'x', 'attivo', ?, 1)");
    $stmt->bind_param('ssss', $card, $prefix, $email, $tipo);
    $stmt->execute();
    $stmt->close();
    $userIds[] = (int) $db->insert_id;
    return (int) $db->insert_id;
};
$adminId = $mkUser('admin');
$staffId = $mkUser('staff');
$asUser = static function (int $id, string $tipo): void {
    $_SESSION['user'] = ['id' => $id, 'tipo_utente' => $tipo, 'stato' => 'attivo', 'nome' => 'Flows', 'cognome' => 'D3', 'email' => 'x@example.invalid'];
};
$asUser($adminId, 'admin');

$seq = 0;
$mkBook = static function (string $label, ?string $cover) use ($db, $prefix, &$seq): int {
    $title = "{$prefix} {$label} " . (++$seq);
    $stmt = $db->prepare('INSERT INTO libri (titolo, copertina_url, copie_totali, copie_disponibili, created_at, updated_at) VALUES (?, ?, 1, 1, NOW(), NOW())');
    $stmt->bind_param('ss', $title, $cover);
    $stmt->execute();
    $stmt->close();
    return (int) $db->insert_id;
};
$cover = static fn (int $id): ?string => $db->query("SELECT copertina_url FROM libri WHERE id = {$id} AND deleted_at IS NULL")->fetch_row()[0] ?? null;

// ── M5 scraped cover on an existing book ─────────────────────────────────────
$t->section('M5 CSV import with scraping: the cover of a book that has one');
$scrapedLocal = '/uploads/copertine/d3-scraped.jpg';
$importer = new class($scrapedLocal) extends CsvImportController {
    public int $downloads = 0;

    public function __construct(private string $stored)
    {
    }

    protected function downloadScrapedCover(string $imageUrl): string
    {
        $this->downloads++;
        return $this->stored;
    }
};
$enrich = new ReflectionMethod(CsvImportController::class, 'enrichBookWithScrapedData');
$enrich->setAccessible(true);
// A CSV row that names the book but leaves every optional cell empty.
$csvRow = ['copertina_url' => '', 'descrizione' => 'kept', 'sottotitolo' => 'kept', 'prezzo' => '1', 'numero_pagine' => '1',
    'classificazione_dewey' => '1', 'anno_pubblicazione' => '2000', 'lingua' => 'it', 'parole_chiave' => 'k', 'autori' => 'a', 'editore' => 'e'];
$scraped = ['image' => 'https://covers.example/remote.jpg'];
$withCover = $mkBook('HasCover', '/uploads/copertine/custom.jpg');
$enrich->invoke($importer, $db, $withCover, $csvRow, $scraped, [], 'updated');
$t->check($cover($withCover) === '/uploads/copertine/custom.jpg', 'an existing book keeps the cover it has', (string) $cover($withCover));
$t->check($importer->downloads === 0, 'and nothing is downloaded for it');
$withoutCover = $mkBook('NoCover', null);
$enrich->invoke($importer, $db, $withoutCover, $csvRow, $scraped, [], 'updated');
$t->check($cover($withoutCover) === $scrapedLocal, 'an existing book without a cover still gets the scraped one', (string) $cover($withoutCover));
$created = $mkBook('JustCreated', null);
$enrich->invoke($importer, $db, $created, $csvRow, $scraped, [], 'created');
$t->check($cover($created) === $scrapedLocal, 'a book the import just created gets it too');

// ── B3 import errors are escaped once ────────────────────────────────────────
$t->section('B3 import errors on the result pages');
$rawTitle = "O'Brien & Sons <b>";
$once = htmlspecialchars($rawTitle, ENT_QUOTES, 'UTF-8');
$twice = htmlspecialchars($once, ENT_QUOTES, 'UTF-8');
$error = ['line' => 7, 'title' => $rawTitle, 'message' => 'Titolo "mancante" & altro', 'type' => 'validation'];

// CSV: the last chunk request builds both the JSON details and the flash.
$csvPath = $t->root . '/storage/tmp/' . strtolower($prefix) . '.csv';
if (!is_dir(dirname($csvPath))) {
    mkdir(dirname($csvPath), 0700, true);
}
file_put_contents($csvPath, "titolo;autori\n");
$files[] = $csvPath;
$_SESSION['csv_import_data'] = [
    'file_path' => $csvPath, 'original_filename' => "{$prefix}.csv", 'delimiter' => ';', 'total_rows' => 0,
    'enable_scraping' => false, 'update_fields' => [], 'fornitore_id' => null,
    'imported' => 0, 'updated' => 0, 'scraped' => 0, 'authors_created' => 0, 'publishers_created' => 0, 'errors' => [$error],
];
$csv = new CsvImportController();
$body = (new StreamFactory())->createStream((string) json_encode(['start' => 0, 'size' => 10]));
$response = $csv->processChunk($factory->createServerRequest('POST', '/admin/books/import/csv/chunk')->withBody($body), new SlimResponse(), $db);
$json = json_decode((string) $response->getBody(), true);
$detail = (string) ($json['error_details'][0] ?? '');
$t->check(str_contains($detail, $rawTitle), 'CSV: the JSON carries the text as it is (the page script escapes it)', $detail);
$html = (string) $csv->showImportPage($factory->createServerRequest('GET', '/admin/books/import/csv'), new SlimResponse(), $db)->getBody();
$t->check(str_contains($html, $once) && !str_contains($html, $twice), 'CSV: the page shows it escaped exactly once');
$t->check(!str_contains($html, $rawTitle), 'CSV: never unescaped');

// LibraryThing: the results request builds the flash for its page.
$_SESSION['librarything_import'] = [
    'import_id' => 'x', 'file_path' => '', 'file_sha256' => '', 'original_filename' => "{$prefix}.tsv", 'total_rows' => 1,
    'enable_scraping' => false, 'imported' => 0, 'updated' => 0, 'authors_created' => 0, 'publishers_created' => 0, 'scraped' => 0,
    'errors' => [$error], 'current_row' => 1,
];
$lt = new LibraryThingImportController();
$lt->getImportResults($factory->createServerRequest('GET', '/admin/books/import/librarything/results'), new SlimResponse());
ob_start();
require $t->root . '/app/Views/libri/import_librarything.php';
$html = (string) ob_get_clean();
$t->check(str_contains($html, $once) && !str_contains($html, $twice), 'LibraryThing: the page shows it escaped exactly once');
$t->check(!str_contains($html, $rawTitle), 'LibraryThing: never unescaped');

// ── M6 export delimiter ──────────────────────────────────────────────────────
$t->section('M6 CSV export with an unusable delimiter');
$oneBook = $mkBook('Exported', null);
$export = static function (mixed $delimiter) use ($factory, $db, $oneBook): array {
    try {
        $response = (new LibriController())->exportCsv(
            $factory->createServerRequest('GET', '/admin/books/export/csv')->withQueryParams(['ids' => (string) $oneBook, 'delimiter' => $delimiter]),
            new SlimResponse(),
            $db
        );
        return [$response->getStatusCode(), (string) $response->getBody(), null];
    } catch (Throwable $e) {
        return [0, '', get_class($e)];
    }
};
[$status, $bodyText, $threw] = $export('||');
$firstLine = strtok(preg_replace('/^\xEF\xBB\xBF/', '', $bodyText), "\n");
$t->check($threw === null && $status === 200, 'two characters: the export is produced', (string) $threw);
$t->check($threw === null && substr_count((string) $firstLine, ';') > 3 && !str_contains((string) $firstLine, '||'), 'with the default separator (;)', (string) $firstLine);
[$status, , $threw] = $export(['x']);
$t->check($threw === null && $status === 200, 'a list instead of a string: same', (string) $threw);
[$status, $bodyText, $threw] = $export('comma');
$firstLine = strtok(preg_replace('/^\xEF\xBB\xBF/', '', $bodyText), "\n");
$t->check($threw === null && substr_count((string) $firstLine, ',') > 3, '"comma" still selects the comma');
[$status, $bodyText, $threw] = $export('tab');
$firstLine = strtok(preg_replace('/^\xEF\xBB\xBF/', '', $bodyText), "\n");
$t->check($threw === null && substr_count((string) $firstLine, "\t") > 3, '"tab" still selects the tab');

// ── M6 /proxy/cover rate limit ───────────────────────────────────────────────
$t->section('M6 /proxy/cover is rate limited');
$_SESSION = [];
$statuses = [];
// No url: the handler answers 400 at once, nothing is fetched.
for ($i = 0; $i < 90; $i++) {
    $statuses[] = D4::request($db, 'GET', '/proxy/cover', [], null, [], ['REMOTE_ADDR' => '203.0.113.77'])->getStatusCode();
}
$t->check($statuses[0] === 400, 'the first request reaches the handler', 'HTTP ' . $statuses[0]);
$t->check(in_array(429, $statuses, true), 'a burst from one address is answered 429 at some point', implode(',', array_unique($statuses)));
$other = D4::request($db, 'GET', '/proxy/cover', [], null, [], ['REMOTE_ADDR' => '203.0.113.78'])->getStatusCode();
$t->check($other === 400, 'another address is not affected', 'HTTP ' . $other);

// ── D1-A2 LibraryThing plugin routes ─────────────────────────────────────────
$t->section('D1-A2 /admin/plugins/librarything routes as staff');
$installedBefore = LibraryThingInstaller::isInstalled($db);
$asUser($staffId, 'staff');
$json = ['Accept' => 'application/json'];
$page = D4::request($db, 'GET', '/admin/plugins/librarything', [], null, $json)->getStatusCode();
$t->check($page === 403, 'GET the page: 403', 'HTTP ' . $page);
if ($page === 403) {
    // Only with the guard in place: unguarded, these would really add or
    // DROP the LibraryThing columns of the shared database.
    foreach (['install', 'uninstall'] as $action) {
        $status = D4::request($db, 'POST', "/admin/plugins/librarything/{$action}", [], [], $json)->getStatusCode();
        $t->check($status === 403, "POST {$action}: 403", 'HTTP ' . $status);
    }
} else {
    $t->check(false, 'POST install / uninstall: 403', 'not attempted: the page itself is open to staff');
}
$t->check(LibraryThingInstaller::isInstalled($db) === $installedBefore, 'the LibraryThing columns are as they were');
$import = D4::request($db, 'GET', '/admin/books/import/librarything', [], null, $json)->getStatusCode();
$t->check($import === 200, 'the import page stays open to staff', 'HTTP ' . $import);
$asUser($adminId, 'admin');
$page = D4::request($db, 'GET', '/admin/plugins/librarything', [], null, $json)->getStatusCode();
$t->check($page === 200, 'an administrator still gets the plugin page', 'HTTP ' . $page);

$t->finish();
