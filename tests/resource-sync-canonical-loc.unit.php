<?php
declare(strict_types=1);

/**
 * ResourceSync: every book <loc> is the URL the book page itself considers
 * canonical, so a harvester never gets a redirect instead of the resource.
 *
 * fetchBooks() and fetchChangedBooks() selected no author, so book_path() fell
 * back to the 'autore' placeholder and every book with a principal author was
 * listed as /autore/<title>/<id>, which FrontendController::bookDetail answers
 * with a 301 to /<author>/<title>/<id>. The expected URL below is computed BY
 * the detail page's own query (FrontendController::buildBookDetailStatic(),
 * through reflection), not by a copy of its SQL, so the test follows the page.
 * With several principal authors both producers must pick the first one in
 * credit order (ordine_credito, NULL last), then the lowest autore_id.
 *
 * Run: php tests/resource-sync-canonical-loc.unit.php   (exit 0 iff all pass)
 */

use App\Plugins\ResourceSync\ResourceSyncPlugin;
use App\Support\HookManager;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as SlimResponse;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
require_once __DIR__ . '/helpers/hardening-sandbox-db.php';
require_once $root . '/storage/plugins/resource-sync/ResourceSyncPlugin.php';

if (!function_exists('__')) {
    function __(string $text, mixed ...$args): string
    {
        return $args ? vsprintf($text, $args) : $text;
    }
}

$pass = 0;
$fail = 0;
$check = static function (bool $ok, string $label) use (&$pass, &$fail): void {
    if ($ok) { $pass++; echo "  OK  {$label}\n"; }
    else     { $fail++; echo "  FAIL {$label}\n"; }
};

$sb = hardeningSandboxDb('rsloc');
if ($sb === null) {
    echo "SKIP: no database configured\n";
    exit(0);
}
$db = $sb['db'];

try {
    $author = static function (string $name) use ($db): int {
        $stmt = $db->prepare('INSERT INTO autori (nome) VALUES (?)');
        $stmt->bind_param('s', $name);
        $stmt->execute();
        $id = (int) $db->insert_id;
        $stmt->close();
        return $id;
    };
    $book = static function (string $title, array $links) use ($db): int {
        $stmt = $db->prepare('INSERT INTO libri (titolo, copie_totali) VALUES (?, 1)');
        $stmt->bind_param('s', $title);
        $stmt->execute();
        $id = (int) $db->insert_id;
        $stmt->close();
        foreach ($links as $link) {
            [$authorId, $role] = $link;
            $credit = $link[2] ?? null;
            $l = $db->prepare('INSERT INTO libri_autori (libro_id, autore_id, ruolo, ordine_credito) VALUES (?, ?, ?, ?)');
            $l->bind_param('iisi', $id, $authorId, $role, $credit);
            $l->execute();
            $l->close();
        }
        return $id;
    };

    $eco = $author('Umberto Eco');
    $co = $author('Coautrice Sola');
    $first = $author('Alfa Primo');
    $second = $author('Beta Secondo');
    $calvino = $author('Italo Calvino');

    $idA = $book('Il nome della rosa', [[$eco, 'principale']]);
    $idB = $book('Libro senza autori', []);
    $idC = $book('Solo coautori', [[$co, 'co-autore']]);
    // Credit order contradicts id order: Beta (higher id) is credited first.
    $idD = $book('Due principali', [[$first, 'principale', 2], [$second, 'principale', 1]]);
    $idE = $book('Le citta invisibili', [[$calvino, 'principale']]);
    // No credit order at all: the tie-break is the lowest autore_id.
    $idF = $book('Pari merito', [[$second, 'principale'], [$first, 'principale']]);

    /** The canonical URL, from the detail page's own query, built as bookDetail() does. */
    $detailQuery = new ReflectionMethod(\App\Controllers\FrontendController::class, 'buildBookDetailStatic');
    $detailQuery->setAccessible(true);
    $frontend = new \App\Controllers\FrontendController();
    $canonical = static function (int $id) use ($db, $detailQuery, $frontend): string {
        $detail = $detailQuery->invoke($frontend, $db, $id);
        $r = is_array($detail) ? $detail['book'] : [];
        return \App\Support\HtmlHelper::getBaseUrl() . book_path([
            'id' => $id,
            'titolo' => $r['titolo'] ?? '',
            'autore_principale' => $r['autore_principale'] ?? '',
            'autori' => $r['autore_principale'] ?? '',
        ]);
    };

    $call = static function (string $action, array $params = []) use ($db): string {
        $plugin = new ResourceSyncPlugin($db, new HookManager($db));
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/resync')->withQueryParams($params);
        $response = $plugin->{$action}($request, new SlimResponse());
        $body = $response->getBody();
        $body->rewind();
        return $body->getContents();
    };
    /** @return array{0: bool, 1: array<int, array{loc: string, lastmod: string, change: string}>} */
    $parse = static function (string $xml): array {
        $prev = libxml_use_internal_errors(true);
        $doc = simplexml_load_string($xml);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if ($doc === false) {
            return [false, []];
        }
        $out = [];
        foreach ($doc->children('http://www.sitemaps.org/schemas/sitemap/0.9')->url as $url) {
            $loc = (string) $url->loc;
            $md = $url->children('http://www.openarchives.org/rs/terms/')->md;
            if (preg_match('~/(\d+)$~', $loc, $m)) {
                $out[(int) $m[1]] = [
                    'loc' => $loc,
                    'lastmod' => (string) $url->lastmod,
                    'change' => $md !== null ? (string) ($md->attributes()['change'] ?? '') : '',
                ];
            }
        }
        return [true, $out];
    };

    [$ok, $rl] = $parse($call('resourceListAction'));
    $locA = $rl[$idA]['loc'] ?? '';
    $check(str_ends_with($locA, '/umberto-eco/il-nome-della-rosa/' . $idA) && !str_contains($locA, '/autore/'), '01 resource list: A is listed under its author (' . $locA . ')');
    foreach (['A' => $idA, 'B' => $idB, 'C' => $idC, 'D' => $idD, 'E' => $idE, 'F' => $idF] as $label => $id) {
        $check(($rl[$id]['loc'] ?? null) === $canonical($id), "02 resource list: {$label} <loc> is the canonical URL (" . ($rl[$id]['loc'] ?? 'missing') . ')');
    }
    $locD = $rl[$idD]['loc'] ?? '';
    $check(str_ends_with($locD, '/beta-secondo/due-principali/' . $idD), '02b D: credit order beats id order (' . $locD . ')');
    $locF = $rl[$idF]['loc'] ?? '';
    $check(str_ends_with($locF, '/alfa-primo/pari-merito/' . $idF), '02c F: without credit order the lowest autore_id wins (' . $locF . ')');
    $check($ok && count($rl) === 6, '05 resource list well-formed with one <url> per visible book (' . count($rl) . ')');
    $w3c = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(Z|[+-]\d{2}:\d{2})$/';
    $check(array_reduce($rl, static fn (bool $c, array $u): bool => $c && preg_match($w3c, $u['lastmod']) === 1, true), '05b resource list lastmod values are W3C datetimes');

    $locEBefore = $rl[$idE]['loc'] ?? '';
    $db->query('UPDATE libri SET deleted_at = NOW() WHERE id = ' . $idE);

    [$ok, $cl] = $parse($call('changeListAction'));
    $check($ok && ($cl[$idA]['loc'] ?? null) === $locA, '03 change list (no from): A has the same <loc> as in the resource list');
    $check(($cl[$idD]['loc'] ?? null) === $locD && ($cl[$idF]['loc'] ?? null) === $locF, '03c change list: D and F have the same <loc> as in the resource list');
    [$ok2, $clFrom] = $parse($call('changeListAction', ['from' => gmdate('Y-m-d\TH:i:s\Z', time() - 86400)]));
    $check($ok2 && ($clFrom[$idA]['loc'] ?? null) === $locA, '03b change list (from yesterday): A has the same <loc>');
    $check(($cl[$idE]['change'] ?? '') === 'deleted' && ($cl[$idE]['loc'] ?? null) === $locEBefore, '04 the deleted entry for E carries the <loc> E had in the resource list');
    $check(
        count($cl) === 6 && array_reduce($cl, static fn (bool $c, array $u): bool => $c && preg_match($w3c, $u['lastmod']) === 1, true),
        '05c change list well-formed, six entries, W3C lastmod (bind order intact)'
    );

    // BIBFRAME branch unchanged.
    $db->query("INSERT INTO plugins (name, display_name, version, is_active, path, main_file) VALUES ('bibframe-linked-data', 'BIBFRAME', '1.0.0', 1, 'bibframe-linked-data', 'wrapper.php')");
    [, $rlBf] = $parse($call('resourceListAction'));
    $check(str_ends_with($rlBf[$idA]['loc'] ?? '', '/api/bibframe/book/' . $idA), '06 with bibframe active the <loc> is the BIBFRAME endpoint');
} catch (\Throwable $e) {
    $check(false, 'unexpected ' . get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    ($sb['drop'])();
}

echo "\n{$pass} PASS, {$fail} FAIL\n";
exit($fail === 0 ? 0 : 1);
