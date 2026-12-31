<?php
declare(strict_types=1);

/**
 * Multi-volume sets sold with one ISBN (#427) in the mobile API: the ISBN lookup
 * names the volumes of the set next to the single record it always answered with,
 * and a book refused as a duplicate can be sent again as another volume.
 *
 * Run: php tests/shared-isbn-427-mobile.unit.php
 */

$x = require __DIR__ . '/helpers/shared-isbn-427.php';
$t = $x->t;
$db = $x->db;
$plugin = $t->root . '/storage/plugins/mobile-api/src';
spl_autoload_register(static function (string $class) use ($plugin): void {
    if (str_starts_with($class, 'App\\Plugins\\MobileApi\\')) {
        $file = $plugin . '/' . str_replace('\\', '/', substr($class, 22)) . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    }
});

use App\Plugins\MobileApi\Controllers\StaffBooksController;
use App\Plugins\MobileApi\Support\StaffBookPayload;
use App\Plugins\MobileApi\Support\StaffBookReader;
use Slim\Psr7\Factory\ServerRequestFactory;

$admin = (int) ($db->query("SELECT id FROM utenti WHERE tipo_utente = 'admin' ORDER BY id LIMIT 1")->fetch_row()[0] ?? 0);
$_SESSION['user'] = ['id' => $admin, 'tipo_utente' => 'admin'];
$post = static function (array $json) use ($db, $admin): array {
    $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/v1/staff/books')
        ->withHeader('Content-Type', 'application/json')
        ->withAttribute('user', ['id' => $admin, 'tipo_utente' => 'admin'])
        ->withBody((new \Slim\Psr7\Factory\StreamFactory())->createStream((string) json_encode($json)));
    $response = (new StaffBooksController($db))->create($request, new \Slim\Psr7\Response());
    return [$response->getStatusCode(), (array) json_decode((string) $response->getBody(), true)];
};

$lookups = (new StaffBooksController($db))->lookups(
    (new ServerRequestFactory())->createServerRequest('GET', '/api/v1/staff/lookups'), new \Slim\Psr7\Response()
);
$t->check((json_decode((string) $lookups->getBody(), true)['data']['supports_isbn_set'] ?? false) === true,
    'the migrated catalogue advertises support for shared ISBN writes');

$t->section('the payload');
$t->check(StaffBookPayload::validate(['title' => 'x', 'isbn_set' => $x->isbn10(1)], true) === null, 'an ISBN-10 is accepted');
$t->check((StaffBookPayload::validate(['title' => 'x', 'isbn_set' => 'abc'], true)['field'] ?? '') === 'isbn_set', 'a value that is no code names its field');

$t->section('lookup');
$code = $x->isbn13(2);
$one = $x->book('One', ['isbn13' => $code, 'numero_serie' => '1']);
$reader = new StaffBookReader($db);
$t->check($reader->findByIdentifiers([$code])['id'] === $one && $reader->setByIdentifiers([$code]) === null, 'the ISBN of a single book is no set');
$two = $x->book('Two', ['isbn_set' => $code, 'numero_serie' => '2']);
$t->check($reader->findByIdentifiers([$code])['id'] === $one, 'the single answer is the same with a second volume');
$t->check($reader->setByIdentifiers([$code]) === ['isbn_set' => $code, 'volumes' => [
    ['id' => $one, 'title' => $x->title('One'), 'series_number' => '1'],
    ['id' => $two, 'title' => $x->title('Two'), 'series_number' => '2'],
]], 'and the volumes are listed', json_encode($reader->setByIdentifiers([$code])));
$t->check($reader->load($two)['isbn_set'] === $code, 'the record says it', json_encode($reader->load($two)['isbn_set'] ?? null));

foreach ([false, true] as $operator) {
    $catalog = new \App\Plugins\MobileApi\Controllers\CatalogController($db, $operator);
    $request = (new ServerRequestFactory())->createServerRequest('GET', '/api/v1/catalog/search')
        ->withQueryParams(['q' => $code]);
    $page = $catalog->search($request, new \Slim\Psr7\Response());
    $results = array_column(json_decode((string) $page->getBody(), true)['data'] ?? [], null, 'id');
    $t->check(($results[$two]['isbn_set'] ?? '') === $code && ($results[$two]['isbn13'] ?? null) === null
        && ($results[$one]['isbn13'] ?? '') === $code && !array_key_exists('isbn_set', $results[$one]),
        ($operator ? 'staff' : 'public') . ' search distinguishes shared and individual codes', (string) $page->getBody());
}

$alone = $x->book('Alone', ['isbn13' => $x->isbn13(9)]);
$t->check(!array_key_exists('isbn_set', $reader->load($alone)), 'a book in no set has exactly the keys it had');

$t->section('a duplicate that is another volume');
$json = ['title' => $x->title('Three'), 'isbn13' => $x->isbn13(3)];
[$status] = $post($json);
$t->check($status === 201, 'the first book is created', (string) $status);
$json = ['title' => $x->title('Four'), 'isbn13' => $x->isbn13(3)];
[$status, $body] = $post($json);
$offer = $body['error']['meta']['set_offer'] ?? $body['meta']['set_offer'] ?? null;
$existing = $body['error']['meta']['existing'] ?? $body['meta']['existing'] ?? [];
$t->check($status === 409 && ($existing['title'] ?? '') === $x->title('Three'), 'the second is refused as always', json_encode([$status, $body]));
$bySet = $body['error']['meta']['by_set'] ?? $body['meta']['by_set'] ?? null;
$t->check($bySet === false, 'which has the code as its own');
$t->check($offer === ['isbn_set' => $x->isbn13(3), 'clear' => ['isbn13']], 'with the offer', json_encode($offer));
$json['isbn_set'] = $offer['isbn_set'] ?? '';
foreach ($offer['clear'] ?? [] as $field) {
    $json[$field] = null;
}
[$status, $body] = $post($json);
$id = (int) ($body['data']['id'] ?? 0);
$t->check($status === 201 && $x->codes($id)['isbn_set'] === $x->isbn13(3) && $x->codes($id)['isbn13'] === null, 'and saved when sent as another volume', json_encode([$status, $x->codes($id)]));

$x->book('Only in set', ['isbn_set' => $x->isbn13(8)]);
[$status, $body] = $post(['title' => $x->title('New one'), 'isbn13' => $x->isbn13(8)]);
$t->check($status === 409 && ($body['error']['meta']['by_set'] ?? $body['meta']['by_set'] ?? null) === true, 'a volume that only shares the code is said to be one', json_encode([$status, $body]));
$meta = $body['error']['meta'] ?? $body['meta'] ?? [];
$t->check(array_key_exists('existing', $meta) && $meta['existing'] === null && ($meta['set_volume']['title'] ?? '') === $x->title('Only in set'), 'and is not in "existing", where a client would add copies to it', json_encode($meta));

// No external source available. Exercise the endpoint, not just its reader.
\App\Support\Hooks::init(new class($db) extends \App\Support\HookManager {
    public function applyFilters(string $hookName, $value, array $args = [])
    {
        return $hookName === 'scrape.sources' ? [] : $value;
    }
});
$three = $x->book('Third', ['isbn_set' => $code, 'numero_serie' => '3']);
$four = $x->book('Fourth', ['isbn_set' => $code, 'numero_serie' => '4']);
foreach ([$code, $x->isbn10(2), $x->isbn13(8), $x->isbn13(9), $x->isbn13(7)] as $raw) {
    $request = (new ServerRequestFactory())->createServerRequest('GET', '/api/v1/staff/isbn/' . $raw);
    $response = (new StaffBooksController($db))->isbnLookup($request, new \Slim\Psr7\Response(), $raw);
    $data = json_decode((string) $response->getBody(), true)['data'] ?? [];
    if ($raw === $x->isbn13(7)) {
        $t->check($response->getStatusCode() === 503, 'no local match preserves the unavailable-source error');
    } elseif ($raw === $x->isbn13(9)) {
        $t->check(($data['existing']['id'] ?? null) === $alone && !isset($data['set']), 'a local duplicate survives a scraper outage');
    } elseif ($raw === $x->isbn13(8)) {
        $t->check(count($data['set']['volumes'] ?? []) === 1 && !isset($data['existing']), 'a set-only match is never a copy target');
    } else {
        $t->check($response->getStatusCode() === 200 && ($data['found'] ?? true) === false
            && ($data['existing']['id'] ?? null) === $one && !isset($data['preview'])
            && array_column($data['set']['volumes'] ?? [], 'id') === [$one, $two, $three, $four],
            'four distinct volumes without external metadata, ' . strlen($raw) . ' digits');
    }
}

$t->finish();
