<?php
declare(strict_types=1);

/**
 * ResourceSync: every book <loc> is the URL the book page itself considers
 * canonical, so a harvester never gets a redirect instead of the resource.
 *
 * fetchBooks() and fetchChangedBooks() selected no author, so book_path() fell
 * back to the 'autore' placeholder and every book with a principal author was
 * listed as /autore/<title>/<id>, which FrontendController::bookDetail answers
 * with a 301 to /<author>/<title>/<id>. The expected URL below is computed the
 * way the detail page computes its own canonical path, independently of the
 * plugin.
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
        foreach ($links as [$authorId, $role]) {
            $l = $db->prepare('INSERT INTO libri_autori (libro_id, autore_id, ruolo) VALUES (?, ?, ?)');
            $l->bind_param('iis', $id, $authorId, $role);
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
    $idD = $book('Due principali', [[$first, 'principale'], [$second, 'principale']]);
    $idE = $book('Le citta invisibili', [[$calvino, 'principale']]);

    /** The canonical URL, derived as FrontendController::bookDetail does. */
    $canonical = static function (int $id) use ($db): string {
        $r = $db->query(
            'SELECT l.titolo, a.nome AS autore_principale FROM libri l
               LEFT JOIN libri_autori la ON l.id = la.libro_id AND la.ruolo = \'principale\'
               LEFT JOIN autori a ON la.autore_id = a.id
              WHERE l.id = ' . $id . ' LIMIT 1'
        )->fetch_assoc();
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
    foreach (['A' => $idA, 'B' => $idB, 'C' => $idC, 'D' => $idD, 'E' => $idE] as $label => $id) {
        $check(($rl[$id]['loc'] ?? null) === $canonical($id), "02 resource list: {$label} <loc> is the canonical URL (" . ($rl[$id]['loc'] ?? 'missing') . ')');
    }
    $check($ok && count($rl) === 5, '05 resource list well-formed with one <url> per visible book (' . count($rl) . ')');
    $w3c = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(Z|[+-]\d{2}:\d{2})$/';
    $check(array_reduce($rl, static fn (bool $c, array $u): bool => $c && preg_match($w3c, $u['lastmod']) === 1, true), '05b resource list lastmod values are W3C datetimes');

    $locEBefore = $rl[$idE]['loc'] ?? '';
    $db->query('UPDATE libri SET deleted_at = NOW() WHERE id = ' . $idE);

    [$ok, $cl] = $parse($call('changeListAction'));
    $check($ok && ($cl[$idA]['loc'] ?? null) === $locA, '03 change list (no from): A has the same <loc> as in the resource list');
    [$ok2, $clFrom] = $parse($call('changeListAction', ['from' => gmdate('Y-m-d\TH:i:s\Z', time() - 86400)]));
    $check($ok2 && ($clFrom[$idA]['loc'] ?? null) === $locA, '03b change list (from yesterday): A has the same <loc>');
    $check(($cl[$idE]['change'] ?? '') === 'deleted' && ($cl[$idE]['loc'] ?? null) === $locEBefore, '04 the deleted entry for E carries the <loc> E had in the resource list');
    $check(
        count($cl) === 5 && array_reduce($cl, static fn (bool $c, array $u): bool => $c && preg_match($w3c, $u['lastmod']) === 1, true),
        '05c change list well-formed, five entries, W3C lastmod (bind order intact)'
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
