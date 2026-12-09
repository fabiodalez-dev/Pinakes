<?php
declare(strict_types=1);

/**
 * RSS feed caching and the "about" CMS page in a language without its own row.
 *
 *   A. /feed.xml always answered `Cache-Control: public, max-age=3600,
 *      s-maxage=3600`. In private mode the feed is behind the login wall, so
 *      the copy a signed-in reader fetched was marked as storable by any
 *      shared cache in front of the site — and served from there to anyone.
 *      The feed's language and links also follow the visitor's language, with
 *      nothing telling a cache that the answer varies.
 *   B. The about page is stored per language. A visitor who switched to a
 *      language the library never wrote the page in got a bare text/plain-like
 *      "Pagina non trovata" (Italian, whatever the language): the page exists,
 *      in the library's own language, and that is what must be shown.
 *   C. When the page really does not exist the answer is the site's 404 page,
 *      not an untranslated line of text.
 *
 * Drives the real application (web.php) in process.
 *
 * Run: php tests/flows-d4-feed-and-cms-page.unit.php
 */

require __DIR__ . '/helpers/flows-d4-harness.php';

use App\Support\ConfigStore;
use App\Support\I18n;
use App\Support\RouteTranslator;

$db = D4::db();
// An installation redirects the other languages' spelling of a page to its own
// (legacy-URL redirects in web.php): follow that one hop, as a browser does.
$follow = static function (string $path) use ($db): array {
    $r = D4::get($db, $path);
    if ($r['status'] === 301 && isset($r['headers']['location'])) {
        $r = D4::get($db, (string) parse_url($r['headers']['location'], PHP_URL_PATH));
    }
    return $r;
};
$privateRow = D4::settingRow($db, 'advanced', 'private_mode');
$installLocale = I18n::getInstallationLocale();

try {
    // Load the languages as the web bootstrap does, so setLocale() accepts them.
    D4::app($db);
    $installLocale = I18n::getInstallationLocale();

    // -----------------------------------------------------------------------
    D4::section('A. The feed is only publicly cacheable when it is public');
    // -----------------------------------------------------------------------
    D4::setSetting($db, 'advanced', 'private_mode', '0');
    $open = D4::get($db, '/feed.xml');
    $cc = strtolower($open['headers']['cache-control'] ?? '');
    D4::check($open['status'] === 200 && str_contains($open['body'], '<rss'), 'the feed is served', 'status ' . $open['status'] . ' ' . $open['error']);
    D4::check(str_contains($cc, 'public') && str_contains($cc, 'max-age=3600'), 'public site: the feed stays cacheable for an hour', $cc);
    D4::check(str_contains(strtolower($open['headers']['vary'] ?? ''), 'cookie'), 'public site: caches are told the feed varies with the visitor (language cookie)', $open['headers']['vary'] ?? '(no Vary)');

    D4::setSetting($db, 'advanced', 'private_mode', '1');
    // public/index.php puts PrivateModeMiddleware in front of every route, and
    // web.php (what D4::app() builds) does not: the feed goes through it here,
    // so the login wall is part of what runs.
    $throughGate = static function (?array $user) use ($db): array {
        $sessionBefore = $_SESSION['user'] ?? null;
        if ($user === null) {
            unset($_SESSION['user']);
        } else {
            $_SESSION['user'] = $user;
        }
        try {
            $request = (new Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest('GET', '/feed.xml', ['REMOTE_ADDR' => '127.0.0.1']);
            $response = (new App\Middleware\PrivateModeMiddleware())->process($request, D4::app($db));
            $headers = [];
            foreach ($response->getHeaders() as $name => $values) {
                $headers[strtolower($name)] = implode("\n", $values);
            }
            return ['status' => $response->getStatusCode(), 'headers' => $headers, 'body' => (string) $response->getBody()];
        } finally {
            if ($sessionBefore === null) {
                unset($_SESSION['user']);
            } else {
                $_SESSION['user'] = $sessionBefore;
            }
        }
    };
    $anonymous = $throughGate(null);
    D4::check($anonymous['status'] === 302 && str_contains($anonymous['headers']['location'] ?? '', RouteTranslator::route('login')),
        'private site: an anonymous request for the feed is sent to the login page', 'status ' . $anonymous['status'] . ' ' . ($anonymous['headers']['location'] ?? ''));
    $closed = $throughGate(['id' => 1, 'tipo_utente' => 'standard', 'stato' => 'attivo']);
    $cc = strtolower($closed['headers']['cache-control'] ?? '');
    D4::check($closed['status'] === 200 && str_contains($closed['body'], '<rss'), 'private site: a signed-in reader gets the feed through the login wall', 'status ' . $closed['status']);
    D4::check(!str_contains($cc, 'public') && !str_contains($cc, 's-maxage'), 'private site: the feed is not marked for shared caches', $cc);
    D4::check(str_contains($cc, 'private') && str_contains($cc, 'no-store'), 'private site: private, no-store', $cc);
    D4::restoreSetting($db, 'advanced', 'private_mode', $privateRow);

    // -----------------------------------------------------------------------
    D4::section('B. The about page falls back to the library\'s own language');
    // -----------------------------------------------------------------------
    $stmt = $db->prepare('SELECT slug, title, locale FROM cms_pages WHERE locale = ? AND is_active = 1 AND slug IN (\'chi-siamo\', \'about-us\') LIMIT 1');
    $stmt->bind_param('s', $installLocale);
    $stmt->execute();
    $own = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if ($own === null) {
        D4::check(false, "the installation ({$installLocale}) has an active about page to fall back to");
    } else {
        // A language without its own about page. When every language of this
        // database has one, the condition is made for the test: one language's
        // about pages are hidden inside a transaction that is rolled back (and
        // re-enabled by id afterwards, should anything have committed it).
        $other = null;
        $fallbackCandidate = null;
        foreach (array_keys(I18n::getAvailableLocales()) as $candidate) {
            if ($candidate === $installLocale) {
                continue;
            }
            $fallbackCandidate ??= $candidate;
            $has = (int) $db->query("SELECT COUNT(*) FROM cms_pages WHERE locale = '" . $db->real_escape_string($candidate) . "' AND is_active = 1 AND slug IN ('chi-siamo', 'about-us')")->fetch_row()[0];
            if ($has === 0) {
                $other = $candidate;
                break;
            }
        }
        $hiddenIds = [];
        $db->begin_transaction();
        try {
            if ($other === null && $fallbackCandidate !== null) {
                $other = $fallbackCandidate;
                $esc = $db->real_escape_string($other);
                foreach ($db->query("SELECT id FROM cms_pages WHERE locale = '{$esc}' AND is_active = 1 AND slug IN ('chi-siamo', 'about-us')")->fetch_all() as [$id]) {
                    $hiddenIds[] = (int) $id;
                }
                $db->query("UPDATE cms_pages SET is_active = 0 WHERE locale = '{$esc}' AND slug IN ('chi-siamo', 'about-us')");
                echo "  --   every language has an about page here: {$other}'s is hidden for this run\n";
            }
            if ($other === null) {
                D4::check(false, 'a second language is available to switch to');
            } else {
                $ownPage = D4::get($db, RouteTranslator::getRouteForLocale('about', $installLocale));
                D4::check($ownPage['status'] === 200 && str_contains($ownPage['body'], htmlspecialchars($own['title'], ENT_QUOTES, 'UTF-8')), "[{$installLocale}] the about page opens in its own language", 'status ' . $ownPage['status'] . ' ' . $ownPage['error']);

                I18n::setLocale($other);
                foreach (array_unique([RouteTranslator::getRouteForLocale('about', $other), RouteTranslator::getRouteForLocale('about', $installLocale)]) as $path) {
                    $page = $follow($path);
                    D4::check($page['status'] === 200, "[{$other}] GET {$path} answers 200", 'status ' . $page['status'] . ' ' . substr($page['body'], 0, 60) . $page['error']);
                    D4::check(str_contains($page['body'], htmlspecialchars($own['title'], ENT_QUOTES, 'UTF-8')) && str_contains($page['body'], '<html'), "[{$other}] GET {$path} shows the library's page inside the site layout");
                }

                // -------------------------------------------------------------
                D4::section('C. A page that does not exist is the site 404, in the visitor\'s language');
                // -------------------------------------------------------------
                // Hidden for this connection only: rolled back below, nobody else sees it.
                $db->query("UPDATE cms_pages SET is_active = 0 WHERE slug IN ('chi-siamo', 'about-us')");
                $missing = $follow(RouteTranslator::getRouteForLocale('about', $other));
                D4::check($missing['status'] === 404 && $missing['error'] === '', 'the about route answers a 404 itself (not a missing route)', 'status ' . $missing['status'] . ' ' . $missing['error']);
                D4::check(str_contains($missing['body'], '<html') && str_contains($missing['body'], '</html>'), 'it is the site\'s 404 page, a whole HTML document', substr($missing['body'], 0, 80));
                D4::check(trim($missing['body']) !== 'Pagina non trovata', 'it is not the hardcoded Italian sentence');
                I18n::setLocale($installLocale);
            }
        } finally {
            $db->rollback();
            if ($hiddenIds !== []) {
                $db->query('UPDATE cms_pages SET is_active = 1 WHERE id IN (' . implode(',', $hiddenIds) . ')');
            }
        }
    }
} finally {
    I18n::setLocale($installLocale);
    D4::restoreSetting($db, 'advanced', 'private_mode', $privateRow);
    ConfigStore::clearCache();
    $db->close();
}

D4::finish();
