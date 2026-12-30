<?php
declare(strict_types=1);

/**
 * Different volumes sold with one ISBN (#427): the code of the set, who belongs
 * to it, the duplicate warning of the book form and the searches.
 *
 * Run: php tests/shared-isbn-427.unit.php
 */

use App\Support\IsbnFormatter;
use App\Support\SearchIndexBuilder;
use App\Support\SharedIsbn;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

$x = require __DIR__ . '/helpers/shared-isbn-427.php';
$t = $x->t;
$db = $t->db;
$_SESSION['user'] = ['id' => 0, 'tipo_utente' => 'admin'];

// is_desiderata, which schema.sql does not have.
require_once $t->root . '/storage/plugins/desiderata/DesiderataPlugin.php';
$desiderata = new \DesiderataPlugin($db, new \App\Support\HookManager($db));
$desiderata->ensureSchema();

$t->section('the code');
foreach ([SharedIsbn::class, App\Support\SetVolumeRow::class] as $utility) {
    $t->check((new ReflectionClass($utility))->getConstructor()?->isPrivate() === true, "$utility cannot be instantiated");
}
$t->check(SharedIsbn::normalize('ISBN1034567890') === SharedIsbn::normalize('1034567890'), 'the first digits of a compact ISBN belong to the code');
$t->check(SharedIsbn::normalize('ISBN-13: 9780306406157') === '9780306406157', 'explicit ISBN length label');
// The form checks the field before the server does: the label goes in the same way.
preg_match("~input\[name=\"isbn_set\"\]'\)\.value\.replace\(/(.+?)/i, ''\)~", (string) file_get_contents($t->root . '/app/Views/libri/partials/book_form.php'), $label);
foreach (['ISBN103456787X', 'ISBN1034567896', 'ISBN10: 0306406152', 'ISBN100306406152', 'ISBN139780306406157', 'ISBN-13978-0-306-40615-7', 'ISBN1300000000000', 'ISBN 1300000000000', 'ISBN-13: 9780306406157', 'isbn:9780306406157', '9780306406157'] as $typed) {
    $sent = (string) preg_replace('/[\s-]/u', '', (string) preg_replace('/' . ($label[1] ?? '(?!)') . '/iu', '', $typed));
    $t->check(isset($label[1]) && preg_match('/^(\d{9}[\dX]|\d{13})$/', $sent) === 1 && SharedIsbn::canonical($sent) === SharedIsbn::canonical($typed)
        && \App\Support\IsbnFormatter::typedIsbn($typed) === (str_ends_with($typed, '1300000000000') ? null : $sent), "the form, the server and the search read {$typed} the same way", json_encode([$sent, SharedIsbn::canonical($typed), \App\Support\IsbnFormatter::typedIsbn($typed)]));
}
$t->check(SharedIsbn::normalize(' 0-306-40615-2 ') === '9780306406157', 'an ISBN-10 becomes its ISBN-13');
$t->check(SharedIsbn::normalize('ISBN 978-0-306-40615-7') === '9780306406157', 'label and dashes are dropped');
$t->check(SharedIsbn::normalize('036000291452') === '0036000291452', 'a UPC becomes an EAN-13');
$t->check(SharedIsbn::normalize('  ') === null && SharedIsbn::normalize(null) === null, 'empty is null');
$t->check(SharedIsbn::normalize('ISBN 978-0-306-40615-0') === '9780306406150' && SharedIsbn::normalize('ISBN: 9780306406150') === SharedIsbn::normalize('9780306406150'), 'the label is dropped from a misprinted code too');
foreach (['abc', 'ISBN', '12345', '97803064061570000', "9780306406157' OR 1"] as $bad) {
    try {
        SharedIsbn::normalize($bad);
        $refused = false;
    } catch (InvalidArgumentException) {
        $refused = true;
    }
    $t->check($refused && SharedIsbn::canonical($bad) === null, "\"{$bad}\" is refused");
}
$t->check(SharedIsbn::forms('9780306406157') === ['9780306406157', '0306406152'], 'both forms are looked for', json_encode(SharedIsbn::forms('9780306406157')));
$wrong = [];
for ($n = 1; $n <= 40; $n++) {
    $got = $db->query('SELECT ' . SharedIsbn::isbn10Sql("'" . $x->isbn13($n) . "'"))->fetch_row()[0];
    if ($got !== $x->isbn10($n)) {
        $wrong[] = [$x->isbn13($n), $got];
    }
}
$t->check($wrong === [], 'the SQL conversion to ISBN-10 agrees with the PHP one', json_encode($wrong));
$t->check($db->query('SELECT ' . SharedIsbn::isbn10Sql("'9791032305690'"))->fetch_row()[0] === null, 'a 979 has no ISBN-10');

$t->section('the volumes of a set');
$set = $x->isbn13(1);
$first = $x->book('Set Vol. 1', ['isbn13' => $set, 'numero_serie' => '1']);
$t->check(SharedIsbn::volumes($db, $set) === [], 'a code only one record has is not a set');
$tenth = $x->book('Set Vol. 10', ['isbn_set' => $set, 'numero_serie' => '10']);
$second = $x->book('Set Vol. 2', ['isbn_set' => $set, 'numero_serie' => '2']);
$gone = $x->book('Set Vol. 3', ['isbn_set' => $set, 'numero_serie' => '3', 'deleted_at' => '2026-01-01 00:00:00']);
$ids = static fn (array $rows): array => array_map(static fn (array $r): int => (int) $r['id'], $rows);
$t->check($ids(SharedIsbn::volumes($db, $x->isbn10(1))) === [$first, $second, $tenth], 'the record with the code as its own is a volume too; order by number; deleted ones out', json_encode($ids(SharedIsbn::volumes($db, $set))));
$t->check($ids(SharedIsbn::setOf($db, $x->row($first))['others']) === [$second, $tenth], 'seen from the first volume');
$t->check($ids(SharedIsbn::setOf($db, $x->row($second))['others']) === [$first, $tenth], 'seen from the second');
$plain = $x->book('Plain', ['isbn13' => $x->isbn13(2)]);
$t->check(SharedIsbn::setOf($db, $x->row($plain)) === ['code' => null, 'others' => []], 'an ordinary book has no set');

$t->section('searches');
$find = static function (string $q) use ($db, $ids): array {
    $cond = SearchIndexBuilder::buildSearchCondition($db, 'l.search_index', $q);
    $stmt = $db->prepare("SELECT l.id FROM libri l WHERE {$cond['sql']} AND l.deleted_at IS NULL ORDER BY l.id");
    $stmt->bind_param($cond['types'], ...$cond['params']);
    $stmt->execute();
    return $ids($stmt->get_result()->fetch_all(MYSQLI_ASSOC));
};
$t->check($find($set) === [$first, $tenth, $second], 'the catalogue search finds every volume by the ISBN of the set', json_encode($find($set)));
$t->check($find($x->isbn10(1)) === [$first, $tenth, $second], 'and by its ISBN-10, the first one included', json_encode($find($x->isbn10(1))));
$legacy = (new ReflectionMethod(SearchIndexBuilder::class, 'buildLegacyCondition'))->invoke(null, $db, 'l.search_index', $set);
$stmt = $db->prepare("SELECT l.id FROM libri l WHERE {$legacy['sql']} AND l.deleted_at IS NULL ORDER BY l.id");
$stmt->bind_param($legacy['types'], ...$legacy['params']);
$stmt->execute();
$t->check($ids($stmt->get_result()->fetch_all(MYSQLI_ASSOC)) === [$first, $tenth, $second], 'the search without the index finds them too');

$request = static fn (string $path, array $query): \Psr\Http\Message\ServerRequestInterface => (new ServerRequestFactory())->createServerRequest('GET', "http://localhost{$path}")->withQueryParams($query);
$list = static function (string $isbn) use ($db, $request, $ids): array {
    $response = (new \App\Controllers\LibriApiController())->list($request('/api/libri', ['search_isbn' => $isbn, 'length' => '50', 'draw' => '1']), (new ResponseFactory())->createResponse(), $db);
    $found = $ids(json_decode((string) $response->getBody(), true)['data'] ?? []);
    sort($found);
    return $found;
};
$t->check($list($set) === [$first, $tenth, $second], 'the ISBN filter of the admin list finds every volume', json_encode($list($set)));
$t->check($list(substr($set, 0, 8)) !== [], 'a partial code still works');
$t->check($list($x->isbn10(1)) === [$first, $tenth, $second] && $list('"' . $x->isbn10(1) . '"') === [$first, $tenth, $second], 'the ISBN-10 finds them too, with or without quotes', json_encode([$list($x->isbn10(1)), $list('"' . $x->isbn10(1) . '"')]));
$t->check(SharedIsbn::volumeIds($db, [$x->isbn10(2), $x->isbn13(2)]) === [], 'for a book in no set the filter is the one it was');
$mention = $x->book('Mentions it', ['descrizione' => "Compare {$set} and " . $x->isbn10(1)]);
foreach ([$set, $x->isbn10(1)] as $typed) {
    $order = SearchIndexBuilder::buildRelevanceOrder($db, $typed);
    $stmt = $db->prepare("SELECT l.id, {$order['score_sql']} AS score FROM libri l WHERE l.id IN ({$first},{$second},{$mention}) AND l.deleted_at IS NULL");
    $stmt->bind_param($order['types'], ...$order['params']);
    $stmt->execute();
    $score = array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'score', 'id');
    $t->check($score[$first] >= 120 && $score[$second] >= 120 && $score[$mention] < 120, "{$typed}: the volumes come before a book that only mentions it", json_encode($score));
}
$db->query("UPDATE libri SET deleted_at = NOW() WHERE id = {$mention}");
$response = (new \App\Controllers\SearchController())->books($request('/api/search/libri', ['q' => $set]), (new ResponseFactory())->createResponse(), $db);
$byId = array_column(json_decode((string) $response->getBody(), true), 'isbn', 'id');
$t->check(count($byId) === 3 && $byId[$second] === $set, 'the book picker lists them, with the ISBN of the set', json_encode($byId));
$public = (new ReflectionMethod(\App\Controllers\PublicApiController::class, 'findBooks'))->invoke(new \App\Controllers\PublicApiController(), $db, null, $set, null, null);
$t->check(count($public) === 3 && array_column($public, 'isbn_set', 'id')[$second] === $set && array_column($public, 'isbn13', 'id')[$second] === null, 'the public API returns every volume and says which code is the one of the set', json_encode(array_column($public, 'isbn_set', 'id')));

$public10 = (new ReflectionMethod(\App\Controllers\PublicApiController::class, 'findBooks'))->invoke(new \App\Controllers\PublicApiController(), $db, null, null, $x->isbn10(1), null);
$t->check(array_column($public10, 'id') == array_column($public, 'id'), 'the public API gives the same volumes for the ISBN-10', json_encode([array_column($public10, 'id'), array_column($public, 'id')]));

$other = $x->book('Other form', ['ean' => $x->isbn13(9)]);
$x->book('Wanted', ['isbn_set' => $x->isbn13(9), 'is_desiderata' => 1]);
$shown = (new ReflectionMethod(\App\Controllers\PublicApiController::class, 'findBooks'))->invoke(new \App\Controllers\PublicApiController(), $db, null, null, $x->isbn10(9), null);
$t->check($shown === [], 'a wanted volume does not show through the public API by what it makes others match', json_encode(array_column($shown, 'id')));

$ownOnly = array_values(array_filter($public, static fn (array $b): bool => $b['id'] !== $second && $b['isbn13'] === $set));
$t->check(count($ownOnly) === 1 && !array_key_exists('isbn_set', $ownOnly[0]), 'a book without one keeps exactly the keys it had');

$ten = $x->isbn10(1);
$found = static fn (string $typed): array => SharedIsbn::volumeIds($db, [$typed]);
$halves = '"' . substr($ten, 0, 5) . '" "' . substr($ten, 5) . '"';
$t->check($found('"' . $ten . '"') !== [] && $found('"' . $ten . '"') === $found($ten) && $found(substr($ten, 0, 5) . ' ' . substr($ten, 5)) === $found($ten), 'an ISBN in quotes or with spaces is the ISBN');
$t->check($found($halves) === [], 'two quoted parts are two conditions, not one ISBN', json_encode($found($halves)));

$t->section('the book form: create');
$controller = new \App\Controllers\LibriController();
$submit = static function (string $label, array $fields, ?int $id = null) use ($x, $db, $controller): array {
    $request = (new ServerRequestFactory())->createServerRequest('POST', 'http://localhost/admin/books')
        ->withParsedBody($fields + ['titolo' => $x->title($label), 'copie_totali' => '1']);
    $response = (new ResponseFactory())->createResponse();
    $response = $id === null ? $controller->store($request, $response, $db) : $controller->update($request, $response, $db, $id);
    $created = preg_match('~/admin/books/(\d+)$~', $response->getHeaderLine('Location'), $m) === 1 ? (int) $m[1] : null;
    return ['status' => $response->getStatusCode(), 'json' => json_decode((string) $response->getBody(), true), 'id' => $created];
};
$code = $x->isbn13(3);
$one = $submit('Opera 1', ['isbn13' => $code, 'ean' => $code]);
$t->check($one['status'] === 302 && $x->codes((int) $one['id']) === ['isbn10' => null, 'isbn13' => $code, 'ean' => $code, 'isbn_set' => null], 'the first volume is saved as any book', json_encode($one));
$dup = $submit('Opera 2', ['isbn10' => $x->isbn10(3), 'isbn13' => $code, 'ean' => $code]);
$offer = $dup['json']['existing_book']['set_offer'] ?? null;
$t->check($dup['status'] === 409 && $dup['json']['existing_book']['id'] === $one['id'], 'the second is still reported as a duplicate', json_encode($dup));
$t->check($offer === ['isbn_set' => $code, 'clear' => ['isbn13', 'isbn10', 'ean']], 'with the offer to make it a volume of the same set', json_encode($offer));
$two = $submit('Opera 2', ['isbn10' => '', 'isbn13' => '', 'ean' => '', 'isbn_set' => $offer['isbn_set'] ?? '', 'scraped_ean' => $code]);
$t->check($two['status'] === 302 && $x->codes((int) $two['id']) === ['isbn10' => null, 'isbn13' => null, 'ean' => null, 'isbn_set' => $code], 'and saved so, the scraped EAN does not come back', json_encode([$two, $two['id'] ? $x->codes($two['id']) : null]));
$copies = (int) $db->query('SELECT COUNT(*) FROM copie WHERE libro_id = ' . (int) $two['id'])->fetch_row()[0];
$t->check($copies === 1, 'the volume has its own copy');
$own = $x->isbn13(4);
$three = $submit('Opera 3', ['isbn13' => $own, 'isbn_set' => $x->isbn10(3)]);
$t->check($three['status'] === 302 && $x->codes((int) $three['id'])['isbn13'] === $own && $x->codes((int) $three['id'])['isbn_set'] === $code, 'a volume can have its own ISBN and the one of the set, typed as ISBN-10');
$again = $submit('Copy of 3', ['isbn13' => $own]);
$t->check($again['status'] === 409 && $again['json']['existing_book']['set_offer'] === null, 'the ISBN of one volume is a plain duplicate, no offer', json_encode($again['json']));
$bad = $submit('Opera 4', ['isbn_set' => 'not a code']);
$t->check($bad['status'] === 400 && $bad['json']['error'] === 'validation', 'a set ISBN that is not a code is refused with a reason', json_encode($bad));

$t->check($submit('Opera 5', ['isbn_set' => ['x']])['status'] === 400, 'so is a value that is not text');
$ownA = $x->isbn13(6);
$ownB = $x->isbn13(7);
$x->book('Both', ['isbn_set' => $ownA, 'isbn13' => $ownB]);
$both = $submit('Both again', ['isbn13' => $ownA, 'ean' => $ownB]);
$t->check($both['status'] === 409 && $both['json']['existing_book']['set_offer'] === null, 'no offer when a second code is the own ISBN of that volume', json_encode($both['json']));

$onlySet = $x->isbn13(5);
$a = $submit('Later 1', ['isbn_set' => $onlySet]);
$b = $submit('Later 2', ['isbn_set' => $onlySet]);
$hit = $submit('Later 2', ['isbn13' => $onlySet]);
$t->check($hit['status'] === 409 && $hit['json']['existing_book']['id'] === $b['id'] && $hit['json']['existing_book']['by_set'] === true
    && $hit['json']['existing_book']['set_offer'] === ['isbn_set' => $onlySet, 'clear' => ['isbn13']], 'the ISBN of a set nobody has as its own is reported too, with the volume of the same title', json_encode($hit['json']));
$numbered = $x->isbn13(8);
$n1 = $x->book('Same title', ['isbn_set' => $numbered, 'numero_serie' => '1']);
$n2 = $x->book('Same title', ['isbn_set' => $numbered, 'numero_serie' => '2']);
$hit = $submit('Same title', ['isbn13' => $numbered, 'numero_serie' => '2'])['json']['existing_book'] ?? [];
$t->check(($hit['id'] ?? 0) === $n2 && ($hit['series_number'] ?? '') === '2' && ($hit['set_offer']['isbn_set'] ?? '') === $numbered, 'among volumes with one title the number says which, and the offer stays', json_encode($hit));
$t->check(($submit('Same title', ['isbn13' => $numbered])['json']['existing_book']['id'] ?? 0) === $n1, 'without a number it is the first of them');
$declared = $submit('Later 0', ['isbn13' => $onlySet, 'isbn_set' => $onlySet]);
$t->check($declared['status'] === 302, 'one volume can have it in both fields when it says so', json_encode($declared));

$t->section('the book form: edit');
$editOne = $submit('Opera 1', ['isbn13' => $code, 'ean' => $code], $one['id']);
$t->check($editOne['status'] === 302 && $x->codes($one['id'])['isbn13'] === $code, 'the first volume is edited without any warning', json_encode($editOne));
$keep = $submit('Opera 2 bis', [], $two['id']);
$t->check($keep['status'] === 302 && $x->codes($two['id'])['isbn_set'] === $code, 'a client that does not know the field leaves it alone');
$t->check($x->row($two['id'])['titolo'] === $x->title('Opera 2 bis'), 'while the rest is saved');
(new \App\Models\BookRepository($db))->updateOptionals($two['id'], ['scraped_ean' => $code]);
$t->check($x->codes($two['id'])['ean'] === null, 'nor does the scraped EAN bring the code back when the field was not sent');
$submit('Opera 2 bis', ['isbn_set' => ['x']], $two['id']);
$t->check($x->codes($two['id'])['isbn_set'] === $code, 'a value that is not text does not clear it');
$move = $submit('Plain', ['isbn13' => $code], $plain);
$t->check($move['status'] === 409 && $move['json']['existing_book']['set_offer']['isbn_set'] === $code, 'an existing book given the ISBN of the set gets the same offer', json_encode($move['json']));
$cover = '/uploads/copertine/zz-set427-' . $t->run . '.jpg';
$coverFile = $t->root . '/public' . $cover;
$t->ensureDir(dirname($coverFile));
file_put_contents($coverFile, 'x');
$t->onCleanup(static function () use ($coverFile): void {
    is_file($coverFile) && unlink($coverFile);
});
$db->query("UPDATE libri SET copertina_url = '{$cover}' WHERE id = {$plain}");
$remove = ['remove_cover' => '1', 'copertina_url' => $cover];
$t->check($submit('Plain', $remove + ['isbn13' => $code], $plain)['status'] === 409 && is_file($coverFile) && $x->row($plain)['copertina_url'] === $cover, 'a save that is refused does not remove the cover');
$t->check($submit('Plain', $remove, $plain)['status'] === 302 && !is_file($coverFile) && $x->row($plain)['copertina_url'] === null, 'one that goes through does', json_encode([is_file($coverFile), $x->row($plain)['copertina_url']]));
$submit('Opera 2', ['isbn_set' => ''], $two['id']);
$t->check($x->codes($two['id'])['isbn_set'] === null, 'an emptied field is cleared');
$log = $db->query("SELECT COUNT(*) FROM log_modifiche WHERE tabella = 'libri' AND record_id = {$two['id']} AND CONCAT_WS(' ', dati_precedenti, dati_nuovi) LIKE '%isbn\\_set%'")->fetch_row()[0];
$t->check((int) $log > 0, 'the change is in the activity log');

$t->section('lists that answer with many books');
$code = $x->isbn13(40);
$series = $x->title('Lists');
$listed = [
    $x->book('Listed 1', ['isbn13' => $code, 'collana' => $series, 'numero_serie' => '1']),
    $x->book('Listed 2', ['isbn_set' => $code, 'collana' => $series, 'numero_serie' => '2']),
];
$inSeries = (new \App\Models\SeriesRepository($db))->getBooksForSeries($series);
$t->check(array_map(\App\Support\SharedIsbn::displayCode(...), $inSeries) === [$code, $code], 'the page of a series shows it on every volume', json_encode($inSeries));

foreach (glob($t->root . '/storage/plugins/z39-server/classes/Exceptions/*.php') ?: [] as $file) {
    require_once $file;
}
require_once $t->root . '/storage/plugins/z39-server/classes/CQLParser.php';
require_once $t->root . '/storage/plugins/z39-server/classes/SRUServer.php';
$sru = (new ReflectionClass(\Z39Server\SRUServer::class))->newInstanceWithoutConstructor();
(new ReflectionProperty($sru, 'db'))->setValue($sru, $db);
$sruIds = static function (string $relation, string $value) use ($sru, $db): array {
    $clause = (new ReflectionMethod($sru, 'compileIsbnClause'))->invoke($sru, $relation, $value);
    return array_map('intval', array_column($db->query("SELECT l.id FROM libri l WHERE {$clause} AND l.deleted_at IS NULL ORDER BY l.id")->fetch_all(MYSQLI_ASSOC), 'id'));
};
$t->check($sruIds('=', $code) === $listed && $sruIds('=', $x->isbn10(40)) === $listed, 'SRU: an ISBN search finds every volume', json_encode([$sruIds('=', $code), $sruIds('=', $x->isbn10(40))]));

$outside = $x->book('No ISBN');
$others = $sruIds('!=', $code);
$t->check(array_intersect($listed, $others) === [] && in_array($outside, $others, true) && $sruIds('!=', $x->isbn10(40)) === $others, 'SRU: "not this ISBN" is all the others, those without one included');
$scan = (new ReflectionMethod($sru, 'scanTermSources'))->invoke($sru, 'bath.isbn');
foreach ([$code, $x->isbn10(40)] as $term) {
    $browsed = (new ReflectionMethod($sru, 'scanTerms'))->invoke($sru, $scan, '>=', $term, 1);
    $t->check($browsed === [['value' => $term, 'frequency' => 2]], "SRU: the browse list has {$term} with both volumes", json_encode($browsed));
}

// Whatever form the first volume is recorded in, browse and search agree.
$browse = static fn (string $term): array => (new ReflectionMethod($sru, 'scanTerms'))->invoke($sru, $scan, '>=', $term, 1);
$tenOnly = $x->book('Ten only 1', ['isbn10' => $x->isbn10(41)]);
$t->check(($browse($x->isbn13(41))[0]['value'] ?? '') !== $x->isbn13(41), 'SRU: the other form of the ISBN of a single book is no term of its own');
$withTen = [$tenOnly, $x->book('Ten only 2', ['isbn_set' => $x->isbn13(41)])];
foreach ([$x->isbn13(41), $x->isbn10(41)] as $term) {
    $t->check($sruIds('=', $term) === $withTen && $browse($term) === [['value' => $term, 'frequency' => 2]], "SRU: {$term} counts the volume that only has an ISBN-10", json_encode([$sruIds('=', $term), $browse($term)]));
}
$misprint = substr($x->isbn13(42), 0, 12) . (((int) substr($x->isbn13(42), -1) + 5) % 10);
$wrong = $x->book('Misprint', ['isbn_set' => $misprint]);
$t->check($sruIds('=', $misprint) === [$wrong] && $browse($misprint) === [['value' => $misprint, 'frequency' => 1]], 'SRU: a set with a misprinted ISBN is found and browsed by it');
// The ten digits can occur as the suffix of the misprint itself. Test whole terms.
$indexTerms = explode(' ', (string) ($x->row($wrong)['search_index'] ?? ''));
$t->check(in_array($misprint, $indexTerms, true) && ($browse($x->isbn10(42))[0]['value'] ?? '') !== $x->isbn10(42) && !in_array($x->isbn10(42), $indexTerms, true), 'and gets no ISBN-10 made up from it', json_encode($browse($x->isbn10(42))));
$seen = $x->book('Seen', ['isbn13' => $x->isbn13(43)]);
$x->book('Hidden', ['isbn_set' => $x->isbn13(43), 'is_desiderata' => 1]);
$t->check($sruIds('=', $x->isbn13(43)) === [$seen] && $sruIds('=', $x->isbn10(43)) === [] && ($browse($x->isbn10(43))[0]['value'] ?? '') !== $x->isbn10(43), 'SRU: a wanted volume does not show through the terms of the others', json_encode([$sruIds('=', $x->isbn10(43)), $browse($x->isbn10(43))]));

require_once $t->root . '/storage/plugins/book-club/src/Repo.php';
$picked = (new \App\Plugins\BookClub\Repo($db))->searchCatalog($code);
$t->check(array_map('intval', array_column($picked, 'id')) === $listed, 'the book club picker lists every volume', json_encode($picked));

spl_autoload_register(static function (string $class) use ($t): void {
    $file = $t->root . '/storage/plugins/book-club/src/' . str_replace('\\', '/', substr($class, 21)) . '.php';
    if (str_starts_with($class, 'App\\Plugins\\BookClub\\') && is_file($file)) {
        require_once $file;
    }
});
$twin = static fn (int $id, ?string $number, string $title = 'Twin'): array => ['id' => $id, 'titolo' => $title, 'numero_serie' => $number, 'autori' => 'A', 'anno_pubblicazione' => '1990'];
$labels = array_column((new ReflectionMethod(\App\Plugins\BookClub\PublicController::class, 'bookChoices'))->invoke(null, [$twin(1, '1'), $twin(2, '2'), $twin(3, '7', 'Alone')]), 'label', 'id');
$t->check($labels[1] !== $labels[2] && str_contains($labels[2], '2 — A (1990)') && $labels[3] === 'Alone — A (1990)', 'where two volumes would read the same it says which, the other labels are as they were', json_encode($labels, JSON_UNESCAPED_UNICODE));
$t->check(array_column($picked, 'numero_serie') === ['1', '2'], 'the picker has the number for it');

$answer = $desiderata->catalogueSearch((new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest('GET', '/x')->withQueryParams(['q' => $code]), new \Slim\Psr7\Response());
$rows = json_decode((string) $answer->getBody(), true);
$rows = $rows['data'] ?? $rows;
$t->check(array_map('intval', array_column((array) $rows, 'id')) === $listed, 'the donation picker too', json_encode($rows));
$db->query('UPDATE libri SET is_desiderata = 1 WHERE deleted_at IS NULL AND id = ' . $listed[1]);
$t->check(array_map('intval', array_column($desiderata->wanted($code), 'id')) === [$listed[1]], 'and the list of wanted books', json_encode(array_column($desiderata->wanted($code), 'id')));

$t->section('before the migration');
$known = (new ReflectionMethod(SharedIsbn::class, 'available'))->getStaticVariables()['known'] ?? null;
$known[$db] = false;
$before = $x->count();
$early = $submit('Early', ['isbn_set' => $x->isbn13(8)]);
$t->check($early['status'] === 400 && $x->count() === $before, 'an ISBN of the set that cannot be stored is refused, not dropped', json_encode($early));
$t->check($submit('Early', ['isbn_set' => ''])['status'] === 302, 'a book without one is saved as always');
$told = false;
try {
    \App\Support\SetVolumeRow::code($db, ['isbn_set' => $x->isbn13(8)]);
} catch (RuntimeException) {
    $told = true;
}
$t->check($told && \App\Support\SetVolumeRow::code($db, ['isbn13' => $x->isbn13(8)]) === null, 'the same for a row of a file');
$known[$db] = true;

$t->finish();
