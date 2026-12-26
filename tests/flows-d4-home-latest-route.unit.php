<?php
declare(strict_types=1);

/**
 * Home page — "load more" must call the route this installation registers.
 *
 * The home feed endpoint is a translated route (`api_home`: /api/home,
 * /api/startseite, /api/accueil, /api/hjem) and web.php registers it once per
 * ACTIVE language. The page script fetched the literal '/api/home/latest':
 * right only while Italian or English is active, or while nobody renamed the
 * route in Admin → Languages → Routes. On an installation where neither holds
 * the button answers 404 and the grid stays on its spinner.
 *
 * Reproduced by giving every language its own name for the route — what the
 * route editor writes — before the application is built, so '/api/home' is
 * registered nowhere:
 *
 *   A. The URL the served home page fetches is one the application answers.
 *   B. It is the route of the installation language.
 *   C. The literal the page used to call is, here, a 404.
 *
 * Run: php tests/flows-d4-home-latest-route.unit.php
 */

require __DIR__ . '/helpers/flows-d4-harness.php';

use App\Support\I18n;
use App\Support\RouteTranslator;

$db = D4::db();

try {
    // Prime the per-language route tables, then rename api_home in each: the
    // in-memory equivalent of an edited locale/routes_<lang>.json.
    $cacheProperty = new ReflectionProperty(RouteTranslator::class, 'cache');
    foreach (glob(__DIR__ . '/../locale/routes_*.json') ?: [] as $routesFile) {
        $locale = substr(basename($routesFile, '.json'), strlen('routes_'));
        RouteTranslator::getRouteForLocale('api_home', $locale);
    }
    $cache = $cacheProperty->getValue();
    foreach (array_keys($cache) as $n => $locale) {
        $cache[$locale]['api_home'] = '/api/zz-home-' . strtolower(substr($locale, 0, 2));
    }
    $cacheProperty->setValue(null, $cache);

    D4::app($db);
    $installLocale = I18n::getInstallationLocale();
    $expected = '/api/zz-home-' . strtolower(substr($installLocale, 0, 2)) . '/latest';

    $home = D4::get($db, '/');
    D4::check($home['status'] === 200, 'the home page opens', 'status ' . $home['status'] . ' ' . $home['error']);

    // The address the script fetches: the one string literal ending in /latest.
    $body = str_replace('\\/', '/', $home['body']);
    preg_match_all('#["\']([^"\'\s<>]*/latest)(?:\?page=)?["\']#', $body, $m);
    $urls = array_values(array_unique($m[1]));
    D4::check(count($urls) === 1, 'the page script names exactly one feed address', json_encode($urls));
    $url = $urls[0] ?? '';

    D4::section('A. The address the page fetches is answered');
    $feed = D4::get($db, $url, ['page' => '1']);
    $json = json_decode($feed['body'], true);
    D4::check($feed['status'] === 200 && is_array($json) && array_key_exists('html', $json), "GET {$url}?page=1 answers 200 with the grid", 'status ' . $feed['status'] . ' ' . $feed['error']);

    D4::section('B. It is the route of the installation language');
    D4::check($url === $expected, "the address is {$expected}", $url);

    D4::section('C. The hardcoded address is not a route here');
    $literal = D4::get($db, '/api/home/latest', ['page' => '1']);
    D4::check($literal['status'] === 404, '/api/home/latest answers 404 on this configuration', 'status ' . $literal['status']);
} finally {
    $db->close();
}

D4::finish();
