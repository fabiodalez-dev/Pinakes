<?php
declare(strict_types=1);

/**
 * Flows review 0.9.7, domain 1 — two route registrations, checked over HTTP
 * against the running application (the route table cannot be exercised without
 * booting it).
 *
 * B3b. Following a logout link by GET (a bookmark, a link in an old mail, the
 *      legacy /logout on an Italian install or /esci on an English one) was
 *      redirected with a 301 to the localized logout route, which only answers
 *      POST: an error page (404 from the application's not-found handler). Logging out by GET stays impossible (it must be
 *      a CSRF-protected POST); the visitor is sent to their account page.
 * M8.  POST {api_book}/{id}/reservation registered its middleware so that
 *      CSRF ran before authentication: a visitor who is not signed in got the
 *      "security error" answer instead of "sign in".
 *
 * Needs the slot's web server: FLOWS_BASE_URL (default http://localhost:8193).
 *
 * Run: php tests/flows-d1-routes-http.unit.php
 */

require __DIR__ . '/helpers/flows-d1-bootstrap.php';

use App\Support\RouteTranslator;

$base = rtrim((string) (getenv('FLOWS_BASE_URL') ?: 'http://localhost:8193'), '/');

/**
 * One request, redirects not followed, no cookies.
 *
 * @return array{status: int, location: string, type: string, body: string}
 */
$http = static function (string $method, string $path, string $accept = 'text/html') use ($base): array {
    $context = stream_context_create(['http' => [
        'method' => $method,
        'follow_location' => 0,
        'ignore_errors' => true,
        'timeout' => 120,
        'header' => "Accept: {$accept}\r\n" . ($method === 'POST' ? "Content-Type: application/x-www-form-urlencoded\r\n" : ''),
        'content' => $method === 'POST' ? 'x=1' : '',
    ]]);
    $body = @file_get_contents($base . $path, false, $context);
    $status = 0;
    $location = '';
    $type = '';
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('~^HTTP/\S+\s+(\d{3})~', $line, $m) === 1) {
            $status = (int) $m[1];
        } elseif (stripos($line, 'Location:') === 0) {
            $location = trim(substr($line, 9));
        } elseif (stripos($line, 'Content-Type:') === 0) {
            $type = trim(substr($line, 13));
        }
    }
    return ['status' => $status, 'location' => $location, 'type' => $type, 'body' => (string) $body];
};

$probe = $http('GET', '/health');
if ($probe['status'] === 0) {
    fwrite(STDERR, "FAIL: {$base} is not answering — this suite needs the slot's web server\n");
    exit(1);
}

flowsSection('B3b. A logout link followed by GET');
$logoutPaths = array_values(array_unique([
    '/logout',
    RouteTranslator::getRouteForLocale('logout', 'it_IT'),
    RouteTranslator::getRouteForLocale('logout', 'en_US'),
]));
foreach ($logoutPaths as $path) {
    $r = $http('GET', $path);
    $target = $r['location'] !== '' ? $http('GET', (string) parse_url($r['location'], PHP_URL_PATH)) : $r;
    flowsCheck($r['status'] >= 300 && $r['status'] < 400 && $target['status'] < 400,
        "B3b GET {$path} leads to a page, not to an error", "{$r['status']} → {$r['location']} → {$target['status']}");
}
$r = $http('POST', '/logout');
flowsCheck($r['status'] !== 404 && $r['status'] !== 405, 'B3b POST /logout is still the (CSRF-protected) way to sign out', (string) $r['status']);

flowsSection('M8. Authentication is checked before CSRF on the reservation endpoint');
foreach (array_values(array_unique([
    RouteTranslator::getRouteForLocale('api_book', 'it_IT'),
    RouteTranslator::getRouteForLocale('api_book', 'en_US'),
])) as $prefix) {
    $r = $http('POST', $prefix . '/1/reservation', 'application/json');
    if ($r['status'] === 404) {
        continue; // this language's variant is not registered on this install
    }
    flowsCheck($r['status'] === 401 && str_contains($r['type'], 'application/json'),
        "M8 a logged-out POST {$prefix}/1/reservation is told to sign in (401), not shown a CSRF error", $r['status'] . ' ' . $r['type']);
}

flowsFinish();
