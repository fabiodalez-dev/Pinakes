<?php
declare(strict_types=1);

/**
 * Flows review 0.9.7, domain 1 — two route registrations of app/Routes/web.php.
 *
 * B3b. Following a logout link by GET (a bookmark, a link in an old mail, the
 *      legacy /logout on an Italian install or /esci on an English one) was
 *      redirected with a 301 to the localized logout route, which only answers
 *      POST: an error page. Logging out by GET stays impossible (it must be a
 *      CSRF-protected POST); the visitor is sent to their account page.
 * M8.  POST {api_book}/{id}/reservation registered its middleware so that
 *      CSRF ran before authentication: a visitor who is not signed in got the
 *      "security error" answer instead of "sign in".
 *
 * Both are checked IN PROCESS, against the real Slim application built from
 * web.php with its route middlewares (tests/helpers/flows-d4-harness.php), so
 * they run wherever the database is reachable. The same checks are then
 * repeated over HTTP when a web server serves this checkout: its address comes
 * from E2E_BASE_URL, then APP_URL, then the .env; with none configured or
 * nothing answering there, that section is skipped (it adds the web server and
 * the global middlewares to the proof, not another rule).
 *
 * Run: php tests/flows-d1-routes-http.unit.php
 */

require __DIR__ . '/helpers/flows-d1-bootstrap.php';
require __DIR__ . '/helpers/flows-d4-harness.php';

use App\Support\RouteTranslator;

D4::boot(dirname(__DIR__));
$db = D4::db();

/**
 * One request through the real application, in process. A route that does
 * not exist or does not take the method is reported as the status the error
 * middleware of public/index.php would answer.
 *
 * @return array{status: int, location: string, type: string}
 */
$inProcess = static function (string $method, string $path, string $accept = 'text/html') use ($db): array {
    foreach (array_keys($_SESSION) as $key) {
        unset($_SESSION[$key]);
    }
    $level = ob_get_level();
    try {
        $response = D4::request($db, $method, $path, [], $method === 'POST' ? ['x' => '1'] : null, ['Accept' => $accept]);
        return [
            'status' => $response->getStatusCode(),
            'location' => $response->getHeaderLine('Location'),
            'type' => $response->getHeaderLine('Content-Type'),
        ];
    } catch (\Slim\Exception\HttpNotFoundException) {
        return ['status' => 404, 'location' => '', 'type' => ''];
    } catch (\Slim\Exception\HttpMethodNotAllowedException) {
        return ['status' => 405, 'location' => '', 'type' => ''];
    } catch (\Throwable $e) {
        while (ob_get_level() > $level) {
            ob_end_clean();
        }
        return ['status' => 500, 'location' => get_class($e) . ': ' . $e->getMessage(), 'type' => ''];
    }
};

/**
 * One request over HTTP, redirects not followed, no cookies.
 *
 * @return array{status: int, location: string, type: string}
 */
$overHttp = static function (string $base, string $method, string $path, string $accept = 'text/html'): array {
    $context = stream_context_create(['http' => [
        'method' => $method,
        'follow_location' => 0,
        'ignore_errors' => true,
        'timeout' => 120,
        'header' => "Accept: {$accept}\r\n" . ($method === 'POST' ? "Content-Type: application/x-www-form-urlencoded\r\n" : ''),
        'content' => $method === 'POST' ? 'x=1' : '',
    ]]);
    $headers = [];
    $stream = @fopen($base . $path, 'r', false, $context);
    if ($stream !== false) {
        $headers = stream_get_meta_data($stream)['wrapper_data'] ?? [];
        fclose($stream);
    }
    $status = 0;
    $location = '';
    $type = '';
    foreach (is_array($headers) ? $headers : [] as $line) {
        if (!is_string($line)) {
            continue;
        }
        if (preg_match('~^HTTP/\S+\s+(\d{3})~', $line, $m) === 1) {
            $status = (int) $m[1];
        } elseif (stripos($line, 'Location:') === 0) {
            $location = trim(substr($line, 9));
        } elseif (stripos($line, 'Content-Type:') === 0) {
            $type = trim(substr($line, 13));
        }
    }
    return ['status' => $status, 'location' => $location, 'type' => $type];
};

$logoutPaths = array_values(array_unique([
    '/logout',
    RouteTranslator::getRouteForLocale('logout', 'it_IT'),
    RouteTranslator::getRouteForLocale('logout', 'en_US'),
]));
$reservationPaths = array_values(array_unique([
    RouteTranslator::getRouteForLocale('api_book', 'it_IT') . '/1/reservation',
    RouteTranslator::getRouteForLocale('api_book', 'en_US') . '/1/reservation',
]));

/**
 * The checks themselves, the same for both transports.
 *
 * @param callable(string, string, string=): array{status: int, location: string, type: string} $send
 */
$verify = static function (string $via, callable $send) use ($logoutPaths, $reservationPaths): void {
    $registered = 0;
    foreach ($logoutPaths as $path) {
        $r = $send('GET', $path);
        if ($r['status'] === 404 && $path !== '/logout') {
            continue; // this language's variant is not registered on this install
        }
        $registered++;
        $next = (string) parse_url($r['location'], PHP_URL_PATH);
        $target = $r['location'] !== '' ? $send('GET', $next) : $r;
        // A legacy path may add one hop (301 to the localized logout route).
        if ($target['status'] >= 300 && $target['status'] < 400 && in_array($next, $logoutPaths, true)) {
            $target = $send('GET', (string) parse_url($target['location'], PHP_URL_PATH));
        }
        flowsCheck($r['status'] >= 300 && $r['status'] < 400 && $target['status'] > 0 && $target['status'] < 400,
            "B3b ({$via}) GET {$path} leads to a page, not to an error", "{$r['status']} → {$r['location']} → {$target['status']}");
    }
    flowsCheck($registered > 0, "B3b ({$via}) at least /logout answers a GET");
    $r = $send('POST', '/logout');
    flowsCheck(!in_array($r['status'], [0, 404, 405, 500], true) && !($r['status'] === 302 && str_contains($r['location'], 'profil')),
        "B3b ({$via}) POST /logout is still the (CSRF-protected) way to sign out", $r['status'] . ' ' . $r['location']);

    $checked = 0;
    foreach ($reservationPaths as $path) {
        $r = $send('POST', $path, 'application/json');
        if ($r['status'] === 404) {
            continue; // this language's variant is not registered on this install
        }
        $checked++;
        flowsCheck($r['status'] === 401 && str_contains($r['type'], 'application/json'),
            "M8 ({$via}) a logged-out POST {$path} is told to sign in (401), not shown a CSRF error", $r['status'] . ' ' . $r['type'] . ' ' . $r['location']);
    }
    flowsCheck($checked > 0, "M8 ({$via}) the reservation endpoint is registered");
};

try {
    flowsSection('In process: the real route table and its middlewares');
    $verify('in process', $inProcess);

    flowsSection('Over HTTP: the same, through the web server');
    $base = rtrim((string) (getenv('E2E_BASE_URL') ?: getenv('APP_URL') ?: (D4::$env['APP_URL'] ?? '') ?: (D4::$env['APP_CANONICAL_URL'] ?? '')), '/');
    if ($base === '') {
        echo "  SKIP over HTTP — no E2E_BASE_URL / APP_URL configured\n";
    } elseif ($overHttp($base, 'GET', '/health')['status'] === 0) {
        echo "  SKIP over HTTP — {$base} unreachable (start the web server to run it)\n";
    } else {
        $verify('HTTP', static fn (string $method, string $path, string $accept = 'text/html'): array => $overHttp($base, $method, $path, $accept));
    }
} catch (Throwable $e) {
    flowsCheck(false, 'uncaught ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    try {
        $db->close();
    } catch (Throwable) {
        // best effort
    }
}

flowsFinish();
