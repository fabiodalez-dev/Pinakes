<?php
declare(strict_types=1);
/**
 * Issue #569: the "Search author…" box of the catalogue finds every author the
 * active filters reach, not only the hundred that are on the page, and the
 * facet says how many there are. Real controller, rolled-back transaction.
 */
require dirname(__DIR__) . '/vendor/autoload.php';
use App\Controllers\FrontendController;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

$env = Dotenv\Dotenv::parse((string) file_get_contents(dirname(__DIR__) . '/.env'));
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli($env['DB_HOST'] ?? 'localhost', getenv('E2E_DB_USER') ?: $env['DB_USER'],
    getenv('E2E_DB_PASS') ?: ($env['DB_PASS'] ?? $env['DB_PASSWORD'] ?? ''), getenv('E2E_DB_NAME') ?: $env['DB_NAME'],
    (int) ($env['DB_PORT'] ?? 3306), getenv('E2E_DB_SOCKET') ?: ($env['DB_SOCKET'] ?? null));
$db->set_charset('utf8mb4');

$controller = new FrontendController();
$call = static function (array $params) use ($controller, $db): array {
    $request = (new ServerRequestFactory())->createServerRequest('GET', '/api/catalogo')->withQueryParams($params);
    return json_decode((string) $controller->catalogAPI($request, new Response(), $db)->getBody(), true, 512, JSON_THROW_ON_ERROR);
};
$names = static fn (array $data): array => array_column($data['autori'] ?? [], 'nome');
$checks = 0;
$failed = 0;
$check = static function (bool $ok, string $label) use (&$checks, &$failed): void {
    $checks++;
    if (!$ok) { $failed++; }
    echo ($ok ? 'OK   ' : 'FAIL ') . $label . "\n";
};

$db->begin_transaction();
try {
    $mark = 'zq' . bin2hex(random_bytes(5));
    // The publisher keeps the counts apart from what the database already
    // holds. Not a word search: FULLTEXT does not see uncommitted rows.
    $db->query("INSERT INTO editori (nome) VALUES ('Casa $mark')");
    $publisher = (int) $db->insert_id;
    $house = ['editore' => "Casa $mark"];
    $addAuthor = static function (string $name, string $pseudonym = '') use ($db): int {
        $stmt = $db->prepare("INSERT INTO autori (nome, pseudonimo) VALUES (?, NULLIF(?, ''))");
        $stmt->bind_param('ss', $name, $pseudonym);
        $stmt->execute();
        return (int) $db->insert_id;
    };
    $addBook = static function (string $title, int $author, string $role = 'principale', int $year = 2001) use ($db, $publisher): int {
        $stmt = $db->prepare('INSERT INTO libri (titolo, anno_pubblicazione, editore_id, copie_totali, copie_disponibili) VALUES (?, ?, ?, 1, 1)');
        $stmt->bind_param('sii', $title, $year, $publisher);
        $stmt->execute();
        $book = (int) $db->insert_id;
        $stmt = $db->prepare('INSERT INTO libri_autori (libro_id, autore_id, ruolo) VALUES (?, ?, ?)');
        $stmt->bind_param('iis', $book, $author, $role);
        $stmt->execute();
        return $book;
    };

    for ($i = 1; $i <= 120; $i++) {
        $addBook("Volume $i $mark", $addAuthor(sprintf('Aaron %03d %s', $i, $mark)));
    }
    $last = $addAuthor("Quirino Zuccà $mark");
    $addBook("Late in the alphabet $mark", $last);
    $addBook("Second of the same author $mark", $last, 'co-autore', 1950);
    $pen = $addAuthor("Charles Dodgson $mark", "Lewis Carroll $mark");
    $addBook("Under a pen name $mark", $pen);
    $addBook("Only translated $mark", $addAuthor("Tradotto Soltanto $mark"), 'traduttore');
    $gone = $addBook("Deleted $mark", $addAuthor("Cancellato Presto $mark"));
    $db->query("UPDATE libri SET deleted_at = NOW() WHERE id = $gone");
    $wild = $addAuthor("Cento% $mark");
    $addBook("Wildcards $mark", $wild);

    // 120 + Quirino + Dodgson + Cento%; neither the translator nor the deleted book.
    $page = $call($house);
    $check(count($page['filter_options']['autori']) === 100, 'the page still carries one hundred authors');
    $check(($page['filter_options']['autori_total'] ?? null) === 123, 'and says how many there are in all');

    $find = static fn (string $q, array $filters = []): array => $call(['facet' => 'autori', 'facet_q' => $q] + $filters);
    $found = $find('quirino', $house);
    $check($names($found) === ["Quirino Zuccà $mark"], 'an author after the first hundred is found');
    $check((int) ($found['autori'][0]['cnt'] ?? 0) === 2, 'with the number of its books');
    $check(($found['autori_total'] ?? null) === 1, 'and the number of authors found');
    $check(!isset($found['html']), 'the search of the box does not run the whole catalogue');

    $check($names($find("quirino $mark")) === ["Quirino Zuccà $mark"], 'also with no filter');
    $check($names($find('zucca quirino', $house)) === ["Quirino Zuccà $mark"], 'words in any order, accents aside');
    $check($names($find('carroll', $house)) === $names($find('dodgson', $house))
        && count($names($find('carroll', $house))) === 1, 'by the pen name and by the real one');
    $check($names($find('%', $house)) === ["Cento% $mark"], 'a percent sign is a character');
    $check($names($find('_', $house)) === [], 'and so is an underscore');
    $check($names($find('soltanto', $house)) === [], 'a translator is not an author of the facet');
    $check($names($find('cancellato', $house)) === [], 'a deleted book does not bring its author');

    $narrow = $find('quirino', $house + ['anno_max' => '1960', 'autore_id' => (string) $pen]);
    $check((int) ($narrow['autori'][0]['cnt'] ?? 0) === 1, 'the other filters count, the chosen author does not');
    $check($names($find('quirino', $house + ['anno_max' => '1900'])) === [], 'an author the filters exclude is not offered');

    $many = $find('aaron', $house);
    $check(count($many['autori'] ?? []) === 100 && ($many['autori_total'] ?? null) === 120, 'a wide search is cut at one hundred and says so');
    $check(count($find('', $house)['autori'] ?? []) === 100, 'an empty box is the plain list');
    $odd = $call(['facet' => 'autori', 'facet_q' => ['x']] + $house);
    $check(count($odd['autori'] ?? []) === 100, 'an array in the address is no search');
} finally {
    $db->rollback();
}
echo "\n$checks checks, $failed failed\n";
exit($failed === 0 ? 0 : 1);
