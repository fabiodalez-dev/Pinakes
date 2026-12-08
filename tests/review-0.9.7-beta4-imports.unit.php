<?php
declare(strict_types=1);

/**
 * Review before 0.9.7-beta.4: rules fixed in one importer (or one form) and
 * missing in its sibling.
 *
 * A. CSV import. The number of an "id" column selected a catalogue book before
 *    anything else was looked at, and "Book Id", "codice" and "code" counted as
 *    that column: a file from another program overwrote the books whose id
 *    happened to equal its numbers. Our own export keeps working by id, with a
 *    corrected title or ISBN included.
 * B. LibraryThing import with scraping: the cover of a book already in the
 *    catalogue was replaced by the scraped one, even when uploaded by hand.
 * C. Wanted books: a donor over the limit of proposals was sent to an address
 *    that accepts no GET, losing the form. They get it back, with the reason.
 * D. Settings repairs of 0.9.7: an update from the admin page still runs the old
 *    Updater, which does not know them. The maintenance pass does them.
 *
 * Real CSV file through processChunk(), the slot database.
 * Run: php tests/review-0.9.7-beta4-imports.unit.php
 */

use App\Controllers\CsvImportController;
use App\Controllers\LibraryThingImportController;
use App\Middleware\RateLimitMiddleware;
use App\Support\HookManager;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\Response as SlimResponse;

require __DIR__ . '/helpers/flows-d4-harness.php';
$t = require __DIR__ . '/helpers/flows-review-d3.php';
$db = $t->db;
D4::boot($t->root); // the keys of .env, and no rate-limit bypass in this process
D4::db()->close();
$prefix = 'ZZ_B4IMP_' . $t->run;
$like = $db->real_escape_string($prefix) . '%';
/** @var list<string> $files */
$files = [];
$t->onCleanup(static function () use ($db, $like, &$files): void {
    $ids = array_map(static fn (array $r): int => (int) $r[0], $db->query("SELECT id FROM libri WHERE titolo LIKE '{$like}'")->fetch_all(MYSQLI_NUM));
    if ($ids !== []) {
        $in = implode(',', $ids);
        $db->query("DELETE FROM copie WHERE libro_id IN ({$in})");
        $db->query("DELETE FROM libri_autori WHERE libro_id IN ({$in})");
        $db->query("DELETE FROM log_modifiche WHERE tabella = 'libri' AND record_id IN ({$in})");
        $db->query("DELETE FROM libri WHERE id IN ({$in})");
    }
    $db->query("DELETE FROM autori WHERE nome LIKE '{$like}'");
    $db->query("DELETE FROM import_logs WHERE file_name LIKE '{$like}'");
    foreach ($files as $file) {
        @unlink($file);
    }
});
$_SESSION = [];
$factory = new ServerRequestFactory();

/** An ISBN-13 (979 prefix) nobody else has. */
$digits = str_pad((string) (hexdec(substr($t->run, 0, 7)) % 10000000), 7, '0', STR_PAD_LEFT);
$isbn = static function (int $n) use ($digits): string {
    $twelve = '9798' . $digits . $n;
    $sum = 0;
    for ($i = 0; $i < 12; $i++) {
        $sum += (int) $twelve[$i] * ($i % 2 === 0 ? 1 : 3);
    }
    return $twelve . (10 - $sum % 10) % 10;
};
$mkBook = static function (string $label, ?string $isbn13 = null, ?string $cover = null) use ($db, $prefix): array {
    $title = "{$prefix} {$label}";
    $stmt = $db->prepare("INSERT INTO libri (titolo, isbn13, copertina_url, copie_totali, copie_disponibili, stato, created_at, updated_at) VALUES (?, ?, ?, 1, 1, 'disponibile', NOW(), NOW())");
    $stmt->bind_param('sss', $title, $isbn13, $cover);
    $stmt->execute();
    $stmt->close();
    return [(int) $db->insert_id, $title];
};
$book = static fn (int $id): array => $db->query("SELECT titolo, isbn13, copertina_url, anno_pubblicazione FROM libri WHERE id = {$id}")->fetch_assoc() ?? [];
$count = static fn (): int => (int) $t->scalar("SELECT COUNT(*) FROM libri WHERE deleted_at IS NULL AND titolo LIKE '{$like}'");

/** Import one row through the real chunk endpoint. */
$import = static function (array $row) use ($t, $db, $factory, $prefix, &$files): array {
    $path = $t->root . '/storage/tmp/' . strtolower($prefix) . '-' . count($files) . '.csv';
    $t->ensureDir(dirname($path));
    $handle = fopen($path, 'w');
    fputcsv($handle, array_keys($row), ';', '"', '');
    fputcsv($handle, array_values($row), ';', '"', '');
    fclose($handle);
    $files[] = $path;
    $_SESSION['csv_import_data'] = [
        'file_path' => $path, 'original_filename' => "{$prefix}.csv", 'delimiter' => ';', 'total_rows' => 1,
        'enable_scraping' => false, 'update_fields' => [], 'fornitore_id' => null,
        'imported' => 0, 'updated' => 0, 'scraped' => 0, 'authors_created' => 0, 'publishers_created' => 0, 'errors' => [],
    ];
    $body = (new StreamFactory())->createStream((string) json_encode(['start' => 0, 'size' => 10]));
    $response = (new CsvImportController())->processChunk($factory->createServerRequest('POST', '/admin/books/import/csv/chunk')->withBody($body), new SlimResponse(), $db);
    return (array) json_decode((string) $response->getBody(), true);
};

$t->section('A. CSV import: a number in the file never decides alone');
foreach (['Book Id', 'codice', 'code'] as $n => $header) {
    [$mine, $mineTitle] = $mkBook("Mine {$n}");
    $before = $count();
    $result = $import([$header => (string) $mine, 'titolo' => "{$prefix} From another program {$n}", 'autori' => "{$prefix} Author"]);
    $t->check($book($mine)['titolo'] === $mineTitle, "a \"{$header}\" equal to a local id leaves that book alone", (string) $book($mine)['titolo']);
    $t->check($count() === $before + 1 && (int) ($result['imported'] ?? 0) === 1, '… and the row is a new book', json_encode($result));
}
[$mine, $mineTitle] = $mkBook('Same title');
$before = $count();
$import(['Book Id' => (string) $mine, 'titolo' => $mineTitle, 'anno_pubblicazione' => '1999']);
$t->check($count() === $before && (int) $book($mine)['anno_pubblicazione'] === 1999, '"Book Id" with the same title still updates the book');

[$mine, $mineTitle] = $mkBook('Other installation', $isbn(1));
$before = $count();
$import(['id' => (string) $mine, 'isbn13' => $isbn(2), 'titolo' => "{$prefix} Book of another installation"]);
$t->check($book($mine)['titolo'] === $mineTitle && $book($mine)['isbn13'] === $isbn(1), 'an "id" whose title and ISBN are both of another book leaves the local one alone', json_encode($book($mine)));
$t->check($count() === $before + 1, '… and the row is a new book');
[$decoy, $decoyTitle] = $mkBook('Decoy');
[$owner] = $mkBook('Owner of the ISBN', $isbn(3));
$import(['id' => (string) $decoy, 'isbn13' => $isbn(3), 'titolo' => "{$prefix} Owner renamed"]);
$t->check($book($decoy)['titolo'] === $decoyTitle && $book($owner)['titolo'] === "{$prefix} Owner renamed", 'the ISBN wins over an "id" that points to a book with another title');

// Without an ISBN on either side, the authors tell.
$withAuthor = static function (string $label, string $author) use ($db, $mkBook): array {
    [$id, $title] = $mkBook($label);
    $db->query("INSERT INTO autori (nome, created_at) VALUES ('" . $db->real_escape_string($author) . "', NOW())");
    $db->query("INSERT INTO libri_autori (libro_id, autore_id, ruolo, ordine_credito) VALUES ({$id}, " . (int) $db->insert_id . ", 'principale', 1)");
    return [$id, $title];
};
[$mine, $mineTitle] = $withAuthor('No ISBN', "{$prefix} Jane Austen");
$before = $count();
$import(['id' => (string) $mine, 'titolo' => "{$prefix} Dune", 'autori' => "{$prefix} Frank Herbert"]);
$t->check($book($mine)['titolo'] === $mineTitle && $count() === $before + 1, 'an "id" with the title and the author of another book leaves a local book without ISBN alone', json_encode($book($mine)));
$import(['id' => (string) $mine, 'isbn13' => $isbn(7), 'titolo' => "{$prefix} Dune Messiah", 'autori' => "{$prefix} Frank Herbert"]);
$t->check($book($mine)['titolo'] === $mineTitle && $book($mine)['isbn13'] === null, '… also when only the row has an ISBN, which is not written on it', json_encode($book($mine)));

$t->section('A2. Our own export, edited in a spreadsheet, still matches by id');
$before = $count();
[$mine] = $mkBook('Tipo in the title');
$import(['id' => (string) $mine, 'titolo' => "{$prefix} Typo in the title"]);
$t->check($book($mine)['titolo'] === "{$prefix} Typo in the title", 'a corrected title, no ISBN');
[$mine] = $withAuthor('Tipo with author', "{$prefix} Giulia Verdi");
$import(['id' => (string) $mine, 'titolo' => "{$prefix} Typo with author", 'autori' => "{$prefix} Giulia Verdi;{$prefix} Another"]);
$t->check($book($mine)['titolo'] === "{$prefix} Typo with author", 'a corrected title, one of the authors unchanged');
[$mine] = $mkBook('Tipo with ISBN', $isbn(4));
$import(['id' => (string) $mine, 'isbn13' => $isbn(4), 'titolo' => "{$prefix} Typo with ISBN"]);
$t->check($book($mine)['titolo'] === "{$prefix} Typo with ISBN", 'a corrected title, same ISBN');
[$mine, $title] = $mkBook('Wrong ISBN', $isbn(5));
$import(['id' => (string) $mine, 'isbn13' => $isbn(6), 'titolo' => $title]);
$t->check($book($mine)['isbn13'] === $isbn(6), 'a corrected ISBN, same title', (string) $book($mine)['isbn13']);
$t->check($count() === $before + 4, 'and no book is duplicated');

$t->section('B. LibraryThing import with scraping keeps the cover a book has');
$importer = new class extends LibraryThingImportController {
    public int $downloads = 0;
    protected function downloadScrapedCover(string $imageUrl): string
    {
        $this->downloads++;
        return '/uploads/copertine/scraped.jpg';
    }
};
$enrich = new ReflectionMethod(LibraryThingImportController::class, 'enrichBookWithScrapedData');
[$covered] = $mkBook('Has cover', null, '/uploads/copertine/by-hand.jpg');
$enrich->invoke($importer, $db, $covered, ['descrizione' => 'kept'], ['image' => 'https://covers.example/x.jpg']);
$t->check($book($covered)['copertina_url'] === '/uploads/copertine/by-hand.jpg' && $importer->downloads === 0, 'a cover already there stays, nothing is downloaded', (string) $book($covered)['copertina_url']);
[$bare] = $mkBook('No cover');
$enrich->invoke($importer, $db, $bare, ['descrizione' => 'kept'], ['image' => 'https://covers.example/x.jpg']);
$t->check($book($bare)['copertina_url'] === '/uploads/copertine/scraped.jpg', 'a book without one gets the scraped cover');

$t->section('C. Wanted books: over the limit the donor gets the form back');
require_once $t->root . '/storage/plugins/desiderata/DesiderataPlugin.php';
$app = \Slim\Factory\AppFactory::create();
(new DesiderataPlugin($db, new HookManager($db)))->registerRoutes($app);
$ip = '198.51.100.' . random_int(1, 254);
$send = static function (string $accept) use ($app, $factory, $ip, $prefix, $t): ResponseInterface {
    $request = $factory->createServerRequest('POST', '/desiderata/offers', ['REMOTE_ADDR' => $ip, 'REQUEST_TIME' => $t->run])
        ->withHeader('Accept', $accept)->withParsedBody(['csrf_token' => 'wrong', 'title' => "{$prefix} typed & kept", 'donor_name' => 'Donor']);
    ob_start();
    try {
        return $app->handle($request);
    } finally {
        ob_end_clean();
    }
};
$last = null;
for ($i = 0; $i < 6; $i++) {
    $last = $send('text/html,application/xhtml+xml');
}
$html = (string) $last->getBody();
$t->check($last->getStatusCode() === 429 && $last->getHeaderLine('Location') === '' && $last->getHeaderLine('Retry-After') !== '', 'the sixth proposal is refused on the spot', $last->getStatusCode() . ' ' . $last->getHeaderLine('Location'));
$t->check(str_contains($html, htmlspecialchars("{$prefix} typed & kept", ENT_QUOTES, 'UTF-8')), 'what the donor typed is still in the form');
$t->check(str_contains($html, __('Troppi tentativi. Attendi qualche minuto prima di riprovare')), 'and the page says why');
$json = $send('application/json');
$t->check($json->getStatusCode() === 429 && is_array(json_decode((string) $json->getBody(), true)), 'a script keeps the JSON answer');

$t->section('D. The maintenance pass runs the settings repairs');
$saved = $db->query("SELECT setting_value FROM system_settings WHERE category='contacts' AND setting_key='recaptcha_secret_key'")->fetch_row();
$t->onCleanup(static function () use ($db, $saved): void {
    $db->query("DELETE FROM system_settings WHERE category='contacts' AND setting_key='recaptcha_secret_key'");
    if ($saved !== null) {
        $stmt = $db->prepare("INSERT INTO system_settings (category, setting_key, setting_value) VALUES ('contacts', 'recaptcha_secret_key', ?)");
        $stmt->bind_param('s', $saved[0]);
        $stmt->execute();
    }
    \App\Support\ConfigStore::clearCache();
});
$db->query("REPLACE INTO system_settings (category, setting_key, setting_value) VALUES ('contacts', 'recaptcha_secret_key', 'clear-text-secret')");
// A key of this process only: the slot's .env may have none.
$_ENV['PLUGIN_ENCRYPTION_KEY'] = 'beta4-' . $t->run;
putenv('PLUGIN_ENCRYPTION_KEY=' . $_ENV['PLUGIN_ENCRYPTION_KEY']);
$source = new ReflectionMethod(\App\Support\MaintenanceService::class, 'repairStoredSettings');
$source->invoke(new \App\Support\MaintenanceService($db));
$stored = (string) $t->scalar("SELECT setting_value FROM system_settings WHERE category='contacts' AND setting_key='recaptcha_secret_key'");
$t->check(str_starts_with($stored, 'ENC:'), 'a reCAPTCHA secret left in clear text is encrypted');
$sweep = (string) file_get_contents($t->root . '/app/Support/MaintenanceService.php');
$t->check(substr_count($sweep, '$this->repairStoredSettings()') === 1, 'and runAll() calls it');

$t->finish();
