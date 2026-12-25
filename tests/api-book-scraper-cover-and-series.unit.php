<?php
declare(strict_types=1);

/**
 * What a library's own API server (plugin API Book Scraper) sends has to reach the saved book.
 *
 *   1. the cover: LibriController fetched covers only from a fixed list of shops, so the picture
 *      of the library's own server was dropped on save, or stored as a remote link;
 *   2. the number in the series, which the server guide documents, was not read;
 *   3. an answer 404 is "not found": no error in the log, no scrape.error hook.
 *
 * No database, no network. Run: php tests/api-book-scraper-cover-and-series.unit.php
 */
require dirname(__DIR__) . '/vendor/autoload.php';
require_once dirname(__DIR__) . '/storage/plugins/api-book-scraper/ApiBookScraperPlugin.php';

$checks = 0;
$failures = 0;
$check = static function (bool $ok, string $label) use (&$checks, &$failures): void {
    $checks++;
    if (!$ok) { $failures++; }
    echo ($ok ? 'PASS ' : 'FAIL ') . $label . PHP_EOL;
};

// 1. covers
$controller = (new ReflectionClass(App\Controllers\LibriController::class))->newInstanceWithoutConstructor();
$allowed = new ReflectionMethod($controller, 'isUrlAllowed');
foreach ([
    'https://api.my-library.example/covers/9788842935780.jpg' => true,
    'https://cdn.my-library.example:443/c.png' => true,
    'https://covers.openlibrary.org/b/id/1-L.jpg' => true,
    'http://books.google.com/books/content?id=x' => true,
    '/uploads/copertine/a.jpg' => true,
    'http://api.my-library.example/c.jpg' => false,
    'https://api.my-library.example:8443/c.jpg' => false,
    'https://user:secret@api.my-library.example/c.jpg' => false,
    'https://localhost/c.jpg' => false,
    'https://127.0.0.1/c.jpg' => false,
    'https://169.254.169.254/latest/meta-data/' => false,
    'https://10.0.0.1/c.jpg' => false,
    'https://[::1]/c.jpg' => false,
    'ftp://api.my-library.example/c.jpg' => false,
    'httpsfoo' => false,
] as $url => $expected) {
    $check($allowed->invoke($controller, $url) === $expected, ($expected ? 'accepted: ' : 'refused:  ') . $url);
}
// a host that does not resolve to a public address is never fetched: the link comes back as it was
$download = new ReflectionMethod($controller, 'downloadExternalCover');
$check($download->invoke($controller, 'https://127.0.0.1/c.jpg') === 'https://127.0.0.1/c.jpg', 'nothing is downloaded from an internal address');

// signed addresses and credentials stay out of the log
$forLog = new ReflectionMethod($controller, 'urlForLog');
$check($forLog->invoke(null, 'https://user:secret@cdn.example:8443/c.jpg?token=abc#x') === 'https://cdn.example:8443/c.jpg', 'the log gets no credentials, query or fragment');
$check($forLog->invoke(null, 'https://:80') === '(invalid URL)', 'an address that cannot be read is not copied to the log');

// 2. series number, and the Italian author objects
$plugin = new ApiBookScraperPlugin();
$mapper = new ReflectionMethod($plugin, 'mapApiResponse');
$map = static fn(array $data): array => $mapper->invoke($plugin, ['data' => $data], '9780306406157');
$check(($map(['title' => 'T', 'series' => 'S', 'series_number' => 3])['numero_serie'] ?? null) === '3', 'series_number becomes numero_serie');
$check(($map(['titolo' => 'T', 'collana' => 'S', 'numero_serie' => 'IV'])['numero_serie'] ?? null) === 'IV', 'the Italian name works too');
$check(!isset($map(['title' => 'T', 'series_number' => '3'])['numero_serie']), 'a number without its series is left out');
$check(($map(['titolo' => 'T', 'autori' => [['nome' => 'Primo Levi'], 'Italo Calvino']])['authors'] ?? null) === ['Primo Levi', 'Italo Calvino'], 'authors given as objects with "nome"');

// 2b. the names as the book form gets them: through the merger and the scrape controller
$scrape = (new ReflectionClass(App\Controllers\ScrapeController::class))->newInstanceWithoutConstructor();
$normalize = new ReflectionMethod($scrape, 'normalizeScrapedData');
foreach ([
    'authors, list of names' => ['authors' => ['Primo Levi', 'Italo Calvino']],
    'authors, objects with "name"' => ['authors' => [['name' => 'Primo Levi', 'role' => 'author'], ['name' => 'Italo Calvino']]],
    'autori, objects with "nome"' => ['autori' => [['nome' => 'Primo Levi'], ['nome' => 'Italo Calvino']]],
    'authors, unusable entries skipped' => ['authors' => ['Primo Levi', ['name' => ['x']], ['name' => ' '], 7, 'Italo Calvino']],
] as $label => $sent) {
    $form = $normalize->invoke($scrape, App\Support\BookDataMerger::merge(null, $map(['title' => 'T'] + $sent), 'api-book-scraper'));
    $check(($form['authors'] ?? null) === ['Primo Levi', 'Italo Calvino'], "names reach the form: $label");
}
foreach (['authors', 'author', 'autori', 'autore'] as $key) {
    $form = $normalize->invoke($scrape, $map(['title' => 'T', $key => 'Primo Levi']));
    $check(($form['authors'] ?? null) === ['Primo Levi'], "names reach the form: \"$key\" as one string");
}

// 2c. a remote address that looks like our own upload folder is not a file of ours
$db = new class extends mysqli {
    public int $writes = 0;
    public function __construct() {}
    public function prepare(string $query): mysqli_stmt|false { $this->writes++; throw new RuntimeException('write'); }
};
$_ENV['APP_CANONICAL_URL'] = 'https://library.example';
$handle = new ReflectionMethod($controller, 'handleCoverUrl');
$writes = static function (string $url) use ($handle, $controller, $db): int {
    $db->writes = 0;
    try { $handle->invoke($controller, $db, 1, $url); } catch (RuntimeException) {}
    return $db->writes;
};
$check($writes('https://api.library.invalid/uploads/copertine/new.jpg') === 0, 'a failed download from another host does not touch the book');
$check($writes('https://library.example/uploads/copertine/new.jpg') === 1, 'an address of this site is stored as the local file');
$check($writes('/uploads/copertine/new.jpg') === 1, 'a local path is stored as before');

// 2d. next to another source
$earlier = static fn(array $data): array => App\Support\BookDataMerger::merge(null, ['title' => 'T'] + $data, 'scraping-pro') ?? [];
$merge = static fn(array $before, array $sent): array => App\Support\BookDataMerger::merge($earlier($before), $map(['title' => 'T'] + $sent), 'api-book-scraper') ?? [];
$both = $normalize->invoke($scrape, $merge(['authors' => ['Primo Levi']], ['authors' => ['Primo Levi', ['name' => 'Italo Calvino'], 'Elsa Morante']]));
$check(($both['authors'] ?? null) === ['Primo Levi', 'Italo Calvino', 'Elsa Morante'], 'every author of the server is kept after another source sent names');
$check(!isset($merge(['series' => 'Series A'], ['series' => 'Series B', 'series_number' => 3])['numero_serie']), 'the number of one series is not given to another');
$check(!isset($merge(['collana' => 'Series A'], ['series' => 'Series B', 'series_number' => 3])['numero_serie']), 'nor when the other source used the Italian field');
$check(($merge(['series' => 'Series A'], ['series' => ' series a ', 'series_number' => 3])['numero_serie'] ?? null) === '3', 'the number of the same series is');
$check(($merge(['series' => 'Oscar Moderni'], ['series' => "Oscar \u{a0} Moderni", 'series_number' => 12])['numero_serie'] ?? null) === '12', 'spaces inside the name do not make it another series');
$check(($merge(['publisher' => 'E'], ['series' => 'Series B', 'series_number' => 3])['numero_serie'] ?? null) === '3', 'and that of a series nobody else named');
$check(!isset($map(['title' => 'T', 'series' => '  ', 'series_number' => 3])['numero_serie']), 'a blank series is no series');

// 2e. a scan too large to decode in memory is refused by its header, before GD sees it
$png = static fn(int $w, int $h): string => "\x89PNG\r\n\x1a\n" . pack('N', 13) . 'IHDR' . pack('NN', $w, $h) . "\x08\x02\x00\x00\x00" . pack('N', crc32('IHDR' . pack('NN', $w, $h) . "\x08\x02\x00\x00\x00"));
$decodable = new ReflectionMethod($controller, 'coverFitsInMemory');
$check($decodable->invoke(null, $png(1200, 1800)) === true, 'an ordinary cover is decoded');
$check($decodable->invoke(null, $png(7000, 7000)) === false, 'a 49 megapixel scan is not');
$check($decodable->invoke(null, 'no image') === false, 'nor is something that is not an image');

// 2f. a host that did not answer is asked once per save, not twice
$log = dirname(__DIR__) . '/storage/logs/app.log';
$refusals = static fn(): int => substr_count((string) @file_get_contents($log), 'gone.library.invalid"');
$before = $refusals();
$gone = 'https://gone.library.invalid/c.jpg';
$download->invoke($controller, $gone);
$first = $refusals();
$check($first > $before, 'the first attempt is made');
$check($writes($gone) === 0 && $refusals() === $first, 'the second step of the same save does not try again');

// 2f-bis. a scan refused for its pixels is not fetched again by the second step, which has no such limit
$huge = 'https://huge.library.invalid/c.png';
$tooLarge = new ReflectionMethod($controller, 'coverTooLarge');
$check($tooLarge->invoke($controller, $huge, $png(1200, 1800)) === false, 'an ordinary cover goes on');
$check($tooLarge->invoke($controller, $huge, $png(7000, 7000)) === true, 'a scan with too many pixels is refused');
$logged = static fn(): int => substr_count((string) @file_get_contents($log), 'huge.library.invalid"');
$before = $logged();
$check($writes($huge) === 0 && $logged() === $before, 'and the second step of the same save does not fetch it');

// 2f-ter. a source outside the list was accepted because it is https: a redirect must not undo that
$httpsOnly = new ReflectionMethod($controller, 'coverNeedsHttps');
$check($httpsOnly->invoke(null, 'https://api.my-library.example/c.jpg') === true, 'a source outside the list stays on https');
$check($httpsOnly->invoke(null, 'http://books.google.com/books/content?id=x') === false, 'the sources of the list are fetched as before');
$plain = static fn(): int => substr_count((string) @file_get_contents($log), 'cover hop without https refused');
$before = $plain();
$check(App\Support\SsrfGuard::fetchImage('http://plain.library.invalid/c.jpg', 1000, 4, true) === null && $plain() === $before + 1, 'a hop over http is refused before any request');

// 2g. IPv6 literals: the brackets belong to the URL, not to the address
use App\Support\SsrfGuard;
$pin = static fn(string $url): ?string => SsrfGuard::resolvePinnedIp(SsrfGuard::hostOf($url));
$check($pin('https://[2606:4700:4700::1111]/c.jpg') === '2606:4700:4700::1111', 'a public IPv6 address can be fetched');
foreach (['https://[::1]/c.jpg', 'https://[::ffff:127.0.0.1]/c.jpg', 'https://[fd00::1]/c.jpg'] as $url) {
    $check($pin($url) === null, "refused: $url");
}

// 3. the statuses
$answer = new ReflectionMethod($plugin, 'readApiResponse');
$read = static function (int $status, string $body) use ($answer, $plugin): mixed {
    try {
        return $answer->invoke($plugin, $status, $body, '9780306406157');
    } catch (Throwable $e) {
        return get_class($e);
    }
};
$check($read(404, '{"success":false,"error":{"code":"NOT_FOUND"}}') === null, '404 means the server does not know the book');
$check($read(404, '') === null, '404 without a body too');
foreach ([401, 429, 500] as $status) {
    $check($read($status, '{}') === 'Exception', "$status stays an error");
}
$check(($read(200, '{"success":true,"data":{"title":"T"}}')['title'] ?? null) === 'T', '200 is read as before');
$check($read(200, '<html>') === 'Exception', 'a web page is no answer');
foreach (['"text"', '[]', '[{"titolo":"T"}]', 'null', '12'] as $body) {
    $check($read(200, $body) === 'Exception', "not an object, no answer: $body");
}
$check(is_array($read(200, '{}')), 'an empty object is still an object');

echo "$checks checks, $failures failures\n";
exit($failures > 0 ? 1 : 0);
