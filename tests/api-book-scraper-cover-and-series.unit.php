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

// 2. series number, and the Italian author objects
$plugin = new ApiBookScraperPlugin();
$mapper = new ReflectionMethod($plugin, 'mapApiResponse');
$map = static fn(array $data): array => $mapper->invoke($plugin, ['data' => $data], '9780306406157');
$check(($map(['title' => 'T', 'series' => 'S', 'series_number' => 3])['numero_serie'] ?? null) === '3', 'series_number becomes numero_serie');
$check(($map(['titolo' => 'T', 'collana' => 'S', 'numero_serie' => 'IV'])['numero_serie'] ?? null) === 'IV', 'the Italian name works too');
$check(!isset($map(['title' => 'T', 'series_number' => '3'])['numero_serie']), 'a number without its series is left out');
$check(($map(['titolo' => 'T', 'autori' => [['nome' => 'Primo Levi'], 'Italo Calvino']])['authors'] ?? null) === [['name' => 'Primo Levi'], ['name' => 'Italo Calvino']], 'authors given as objects with "nome"');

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
$check($read(200, '"text"') === 'Exception', 'JSON that is not an object is no answer');

echo "$checks checks, $failures failures\n";
exit($failures > 0 ? 1 : 0);
