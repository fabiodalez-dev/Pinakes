<?php
declare(strict_types=1);

/**
 * Flows review 0.9.7, domain 1 — the authorising middlewares answer in a shape
 * the caller can use.
 *
 * M1.  AuthMiddleware sent a refused browser to /403, a page that does not
 *      exist (404), and answered API and XHR callers with a 302 to the HTML
 *      login page instead of a JSON 401/403. It also looked for "/api/" at the
 *      very start of the path, which never matches on a subfolder install.
 * M6b. The login double-submit fallback of CsrfMiddleware (a sign-in posted
 *      after the server-side session expired) recognised the login route of
 *      the CURRENT language only: the same form posted to /login, or to the
 *      route of another language, was refused.
 * M7a. BackendPermissionsMiddleware answered a refused /api/admin/* or XHR
 *      call with a plain-text 403 the page's JavaScript cannot parse.
 * M7b. The legacy Italian admin paths (/admin/libri, /admin/prestiti …) only
 *      redirect to their English route, but a custom role was refused there
 *      because no capability maps to the Italian spelling.
 * M8.  RateLimitMiddleware answered a browser form (login, register, forgot
 *      password) with a raw JSON 429 page.
 *
 * The whole suite runs as a subfolder install (/pinakes) so every path
 * decision is made on the base-path-relative form. The role checks read the
 * account from the database the application is configured with: two fixture
 * accounts and one role are created there and removed at the end.
 *
 * Run: php tests/flows-d1-middleware.unit.php
 */

require __DIR__ . '/helpers/flows-d1-bootstrap.php';

// Before anything asks for the base path (computed once per process).
putenv('APP_CANONICAL_URL=https://library.example/pinakes');
$_ENV['APP_CANONICAL_URL'] = 'https://library.example/pinakes';
putenv('PINAKES_E2E_BYPASS_RATE_LIMIT');
unset($_ENV['PINAKES_E2E_BYPASS_RATE_LIMIT']);

use App\Middleware\AuthMiddleware;
use App\Middleware\BackendPermissionsMiddleware;
use App\Middleware\CsrfMiddleware;
use App\Middleware\RateLimitMiddleware;
use App\Support\I18n;
use App\Support\RouteTranslator;
use App\Support\SessionRoleRevalidator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Response as SlimResponse;

I18n::setLocale('it_IT');

$handler = new class implements RequestHandlerInterface {
    public int $calls = 0;

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->calls++;
        return new SlimResponse(204);
    }
};
$reached = static function (callable $run) use ($handler): array {
    $before = $handler->calls;
    /** @var ResponseInterface $response */
    $response = $run();
    return [$handler->calls === $before + 1, $response];
};
$isJson = static function (ResponseInterface $response): bool {
    return str_contains($response->getHeaderLine('Content-Type'), 'application/json')
        && is_array(json_decode((string) $response->getBody(), true));
};
$resetSession = static function (array $user = []): void {
    foreach (array_keys($_SESSION) as $key) {
        unset($_SESSION[$key]);
    }
    if ($user !== []) {
        $_SESSION['user'] = $user;
    }
    SessionRoleRevalidator::reset();
};

$db = hardeningSandboxConnect(hardeningDbSettings()['base']);
$tag = 'zzfd1mw' . bin2hex(random_bytes(4));
$userIds = [];
$roleId = 0;

try {
    $reader = flowsUser($db, $tag);
    $userIds[] = $reader;
    $suspended = flowsUser($db, $tag, 'standard', ['stato' => 'sospeso']);
    $userIds[] = $suspended;
    $stmt = $db->prepare('INSERT INTO ruoli (nome, permessi) VALUES (?, ?)');
    $roleName = $tag . '-cataloguer';
    $perms = json_encode(['backend.access', 'catalog.manage']);
    $stmt->bind_param('ss', $roleName, $perms);
    $stmt->execute();
    $stmt->close();
    $roleId = (int) $db->insert_id;
    $cataloguer = flowsUser($db, $tag, 'standard', ['ruolo_id' => (string) $roleId]);
    $userIds[] = $cataloguer;

    $readerSession = ['id' => $reader, 'tipo_utente' => 'standard', 'stato' => 'attivo'];
    $profile = RouteTranslator::route('profile');
    $login = RouteTranslator::route('login');

    // ─────────────────────────────────────────────────────────────────────
    flowsSection('M1. AuthMiddleware');
    // ─────────────────────────────────────────────────────────────────────
    $anyone = new AuthMiddleware(['admin', 'staff', 'standard', 'premium'], $db);
    $adminOnly = new AuthMiddleware(['admin'], $db);

    $resetSession();
    [$ok, $r] = $reached(static fn () => $anyone->process(flowsRequest('GET', '/pinakes/api/user/wishlist/status'), $handler));
    flowsCheck(!$ok && $r->getStatusCode() === 401 && $isJson($r), 'M1.1 logged out on an /api/ route (subfolder install): JSON 401, not a redirect',
        $r->getStatusCode() . ' ' . $r->getHeaderLine('Location'));
    [$ok, $r] = $reached(static fn () => $anyone->process(flowsRequest('POST', '/pinakes/profilo/sessioni/revoca', [], ['X-Requested-With' => 'XMLHttpRequest']), $handler));
    flowsCheck(!$ok && $r->getStatusCode() === 401 && $isJson($r), 'M1.2 logged out XHR call on a page route: JSON 401',
        $r->getStatusCode() . ' ' . $r->getHeaderLine('Location'));
    [$ok, $r] = $reached(static fn () => $anyone->process(flowsRequest('GET', '/pinakes/profilo', [], ['Accept' => 'text/html']), $handler));
    flowsCheck(!$ok && $r->getStatusCode() === 302 && str_starts_with($r->getHeaderLine('Location'), $login),
        'M1.3 a logged-out browser is still redirected to the login page');

    $resetSession($readerSession);
    [$ok, $r] = $reached(static fn () => $adminOnly->process(flowsRequest('GET', '/pinakes/admin/updates', [], ['Accept' => 'text/html']), $handler));
    $location = $r->getHeaderLine('Location');
    flowsCheck(!$ok && !str_contains($location, '/403'), 'M1.4 a refused browser is not sent to the non-existent /403 page', $location);
    flowsCheck(!$ok && $r->getStatusCode() === 302 && $location === $profile, 'M1.5 … it lands on its own profile page', $r->getStatusCode() . ' ' . $location);
    $resetSession($readerSession);
    [$ok, $r] = $reached(static fn () => $adminOnly->process(flowsRequest('GET', '/pinakes/api/libri/author/1'), $handler));
    flowsCheck(!$ok && $r->getStatusCode() === 403 && $isJson($r), 'M1.6 a refused /api/ call on a subfolder install gets JSON 403',
        $r->getStatusCode() . ' ' . $r->getHeaderLine('Location'));
    $resetSession($readerSession);
    [$ok, $r] = $reached(static fn () => $adminOnly->process(flowsRequest('POST', '/pinakes/admin/updates/perform', [], ['Accept' => 'application/json']), $handler));
    flowsCheck(!$ok && $r->getStatusCode() === 403 && $isJson($r), 'M1.7 a refused fetch() asking for JSON gets JSON 403');

    $resetSession(['id' => $suspended, 'tipo_utente' => 'standard', 'stato' => 'attivo']);
    [$ok, $r] = $reached(static fn () => $anyone->process(flowsRequest('GET', '/pinakes/api/user/wishlist/status'), $handler));
    flowsCheck(!$ok && $r->getStatusCode() === 401 && $isJson($r) && empty($_SESSION['user']),
        'M1.8 a session whose account was suspended: JSON 401 on the API, and the session is ended');

    $resetSession($readerSession);
    [$ok] = $reached(static fn () => $anyone->process(flowsRequest('GET', '/pinakes/profilo'), $handler));
    flowsCheck($ok, 'M1.9 an allowed role still passes');

    // ─────────────────────────────────────────────────────────────────────
    flowsSection('M7. BackendPermissionsMiddleware');
    // ─────────────────────────────────────────────────────────────────────
    $backend = new BackendPermissionsMiddleware();

    $resetSession($readerSession);
    [$ok, $r] = $reached(static fn () => $backend->process(flowsRequest('GET', '/pinakes/api/admin/pending-registrations-count'), $handler));
    flowsCheck(!$ok && $r->getStatusCode() === 403 && $isJson($r), 'M7a.1 refused on /api/admin/*: JSON 403', $r->getHeaderLine('Content-Type'));
    $resetSession($readerSession);
    [$ok, $r] = $reached(static fn () => $backend->process(flowsRequest('POST', '/pinakes/admin/plugins/upload', [], ['X-Requested-With' => 'XMLHttpRequest']), $handler));
    flowsCheck(!$ok && $r->getStatusCode() === 403 && $isJson($r), 'M7a.2 refused XHR call on an /admin/ page route: JSON 403', $r->getHeaderLine('Content-Type'));
    $resetSession($readerSession);
    [$ok, $r] = $reached(static fn () => $backend->process(flowsRequest('GET', '/pinakes/admin/books', [], ['Accept' => 'text/html']), $handler));
    flowsCheck(!$ok && $r->getStatusCode() === 403 && !$isJson($r) && trim((string) $r->getBody()) !== '', 'M7a.3 a refused browser still gets the readable 403 text');

    $cataloguerSession = ['id' => $cataloguer, 'tipo_utente' => 'standard', 'stato' => 'attivo'];
    $resetSession($cataloguerSession);
    [$ok] = $reached(static fn () => $backend->process(flowsRequest('GET', '/pinakes/admin/books'), $handler));
    flowsCheck($ok, 'M7b.0 a cataloguing role reaches /admin/books');
    $resetSession($cataloguerSession);
    [$ok, $r] = $reached(static fn () => $backend->process(flowsRequest('GET', '/pinakes/admin/libri/modifica/5'), $handler));
    flowsCheck($ok, 'M7b.1 … and the legacy /admin/libri/… that redirects to it', (string) $r->getStatusCode());
    $resetSession($cataloguerSession);
    [$ok, $r] = $reached(static fn () => $backend->process(flowsRequest('GET', '/pinakes/admin/autori'), $handler));
    flowsCheck($ok, 'M7b.2 … and /admin/autori', (string) $r->getStatusCode());
    $resetSession($cataloguerSession);
    [$ok] = $reached(static fn () => $backend->process(flowsRequest('GET', '/pinakes/admin/prestiti'), $handler));
    flowsCheck(!$ok, 'M7b.3 but not /admin/prestiti: the loan desk is not in its role');
    $resetSession($cataloguerSession);
    [$ok] = $reached(static fn () => $backend->process(flowsRequest('GET', '/pinakes/admin/utenti/modifica/1'), $handler));
    flowsCheck(!$ok, 'M7b.4 nor /admin/utenti');
    $resetSession($cataloguerSession);
    [$ok] = $reached(static fn () => $backend->process(flowsRequest('GET', '/pinakes/admin/libri-segreti'), $handler));
    flowsCheck(!$ok, 'M7b.5 nor a path that merely starts like a legacy segment');

    // ─────────────────────────────────────────────────────────────────────
    flowsSection('M6b. Login double-submit fallback on every login route');
    // ─────────────────────────────────────────────────────────────────────
    $csrf = new CsrfMiddleware();
    $token = bin2hex(random_bytes(16));
    $loginPost = static function (string $path, string $cookie) use ($csrf, $handler, $token, $resetSession): array {
        $resetSession(); // server-side session gone: no CSRF token in it
        $request = flowsRequest('POST', $path, ['csrf_token' => $token, 'email' => 'x@example.invalid', 'password' => 'x'], ['Accept' => 'text/html'])
            ->withCookieParams([CsrfMiddleware::LOGIN_COOKIE_HTTP => $cookie]);
        $before = $handler->calls;
        $csrf->process($request, $handler);
        return [$handler->calls === $before + 1];
    };
    [$ok] = $loginPost('/pinakes' . $login, $token);
    flowsCheck($ok, "M6b.0 the current language's login route is accepted ({$login})");
    [$ok] = $loginPost('/pinakes/login', $token);
    flowsCheck($ok, 'M6b.1 the always-registered /login is accepted too');
    $german = RouteTranslator::getRouteForLocale('login', 'de_DE');
    [$ok] = $loginPost('/pinakes' . $german, $token);
    flowsCheck($ok, "M6b.2 and the login route of another language ({$german})");
    [$ok] = $loginPost('/pinakes/login', 'another-token');
    flowsCheck(!$ok, 'M6b.3 a cookie that does not match the form token is still refused');
    [$ok] = $loginPost('/pinakes/x/login', $token);
    flowsCheck(!$ok, 'M6b.4 a path that only ends in /login is still refused');
    [$ok] = $loginPost('/pinakes' . RouteTranslator::route('register'), $token);
    flowsCheck(!$ok, 'M6b.5 the fallback stays limited to the login form');

    // ─────────────────────────────────────────────────────────────────────
    flowsSection('M8. RateLimitMiddleware and a browser form');
    // ─────────────────────────────────────────────────────────────────────
    $resetSession();
    $form = ['Accept' => 'text/html,application/xhtml+xml', 'Content-Type' => 'application/x-www-form-urlencoded'];
    $limit = new RateLimitMiddleware(1, 60, 'flows-d1-' . $tag . '-form', RateLimitMiddleware::SAME_PAGE);
    $limit->process(flowsRequest('POST', '/pinakes' . $login, ['email' => 'x'], $form), $handler);
    [$ok, $r] = $reached(static fn () => $limit->process(flowsRequest('POST', '/pinakes' . $login, ['email' => 'x'], $form), $handler));
    $location = $r->getHeaderLine('Location');
    flowsCheck(!$ok && in_array($r->getStatusCode(), [302, 303], true) && !$isJson($r),
        'M8.1 a browser form over the limit is redirected, not shown raw JSON', $r->getStatusCode() . ' ' . $r->getHeaderLine('Content-Type'));
    flowsCheck(str_starts_with($location, '/pinakes' . $login) && str_contains($location, 'error=rate_limit'),
        'M8.2 … back to the same page with error=rate_limit', $location);

    $limit = new RateLimitMiddleware(1, 60, 'flows-d1-' . $tag . '-reset', RateLimitMiddleware::SAME_PAGE);
    $resetPath = '/pinakes' . RouteTranslator::route('reset_password');
    $referer = 'https://library.example' . $resetPath . '?token=abc123';
    $limit->process(flowsRequest('POST', $resetPath, ['token' => 'abc123'], $form + ['Referer' => $referer]), $handler);
    [, $r] = $reached(static fn () => $limit->process(flowsRequest('POST', $resetPath, ['token' => 'abc123'], $form + ['Referer' => $referer]), $handler));
    $location = $r->getHeaderLine('Location');
    flowsCheck(str_contains($location, 'token=abc123') && str_contains($location, 'error=rate_limit') && str_starts_with($location, $resetPath),
        'M8.3 the page the form came from keeps its own query (the reset token)', $location);
    $limit = new RateLimitMiddleware(1, 60, 'flows-d1-' . $tag . '-kept', RateLimitMiddleware::SAME_PAGE, ['close_access']);
    $kept = static function (array $body, string $page) use ($limit, $resetPath, $form, $handler, $reached): array {
        $send = static fn () => $limit->process(flowsRequest('POST', $resetPath, $body + ['password' => 'Secret1'], $form + ['Referer' => 'https://library.example' . $resetPath . $page]), $handler);
        $send();
        [, $r] = $reached($send);
        parse_str((string) parse_url($r->getHeaderLine('Location'), PHP_URL_QUERY), $query);
        return $query;
    };
    flowsCheck($kept(['close_access' => ['oidc-login', ['x']]], '?token=abc123') === ['token' => 'abc123', 'error' => 'rate_limit', 'close_access' => ['oidc-login']],
        'M8.3b a choice made in the refused form goes back with it, and nothing else of the form does');
    flowsCheck($kept([], '?token=abc123&close_access%5B0%5D=oidc-login') === ['token' => 'abc123', 'error' => 'rate_limit'],
        'M8.3c also when the choice was taken back');
    $limit = new RateLimitMiddleware(1, 60, 'flows-d1-' . $tag . '-foreign', RateLimitMiddleware::SAME_PAGE);
    $foreign = $form + ['Referer' => 'https://evil.example/somewhere?x=1'];
    $limit->process(flowsRequest('POST', $resetPath, [], $foreign), $handler);
    [, $r] = $reached(static fn () => $limit->process(flowsRequest('POST', $resetPath, [], $foreign), $handler));
    flowsCheck(str_starts_with($r->getHeaderLine('Location'), $resetPath . '?error=rate_limit'),
        'M8.4 a Referer pointing elsewhere is ignored', $r->getHeaderLine('Location'));

    $limit = new RateLimitMiddleware(1, 60, 'flows-d1-' . $tag . '-xhr');
    $xhr = ['X-Requested-With' => 'XMLHttpRequest', 'Content-Type' => 'application/x-www-form-urlencoded'];
    $limit->process(flowsRequest('POST', '/pinakes/admin/books/store', ['a' => 'b'], $xhr), $handler);
    [$ok, $r] = $reached(static fn () => $limit->process(flowsRequest('POST', '/pinakes/admin/books/store', ['a' => 'b'], $xhr), $handler));
    flowsCheck(!$ok && $r->getStatusCode() === 429 && $isJson($r), 'M8.5 an XHR caller keeps the JSON 429');
    $limit = new RateLimitMiddleware(1, 60, 'flows-d1-' . $tag . '-get');
    $limit->process(flowsRequest('GET', '/pinakes/admin/books/export/csv', [], ['Accept' => 'text/html']), $handler);
    [$ok, $r] = $reached(static fn () => $limit->process(flowsRequest('GET', '/pinakes/admin/books/export/csv', [], ['Accept' => 'text/html']), $handler));
    flowsCheck(!$ok && $r->getStatusCode() === 429, 'M8.6 a GET over the limit keeps 429 (a redirect to itself would loop)');

    // Most limited routes accept only POST: sent back there, the browser lands
    // on a "method not allowed" page. Only a route that names its page redirects.
    $limit = new RateLimitMiddleware(1, 60, 'flows-d1-' . $tag . '-post-only');
    $limit->process(flowsRequest('POST', '/pinakes/admin/loans/bulk-recall', ['ids' => '1'], $form), $handler);
    [$ok, $r] = $reached(static fn () => $limit->process(flowsRequest('POST', '/pinakes/admin/loans/bulk-recall', ['ids' => '1'], $form), $handler));
    flowsCheck(!$ok && $r->getStatusCode() === 429 && $r->getHeaderLine('Location') === '', 'M8.7 a form posted to a POST-only route is not redirected to it',
        $r->getStatusCode() . ' ' . $r->getHeaderLine('Location'));

    // The real registrations: every page that sends a form back must answer a
    // GET and word the error (login, register, forgot and reset password, contacts).
    $routes = (string) file_get_contents(dirname(__DIR__) . '/app/Routes/web.php');
    foreach (['login' => 'login', 'register' => 'register', 'forgot_password' => 'forgot-password', 'reset_password' => 'reset-password'] as $action => $view) {
        $registered = preg_match_all("/RateLimitMiddleware\\(\\d+, \\d+, '{$action}'([^)]*)\\)/", $routes, $found);
        flowsCheck($registered > 0 && array_unique($found[1]) === [', \\App\\Middleware\\RateLimitMiddleware::SAME_PAGE' . ($action === 'reset_password' ? ", ['close_access']" : '')],
            "M8.8 {$action}: every registration goes back to its own page", json_encode($found[1]));
        flowsCheck(str_contains((string) file_get_contents(dirname(__DIR__) . "/app/Views/auth/{$view}.php"), "'rate_limit'"), "M8.8 … which words error=rate_limit");
    }
} catch (Throwable $e) {
    flowsCheck(false, 'uncaught ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    try {
        foreach ($userIds as $id) {
            $db->query('DELETE FROM utenti WHERE id = ' . (int) $id);
        }
        if ($roleId > 0) {
            $db->query('DELETE FROM ruoli WHERE id = ' . $roleId);
        }
        $db->close();
    } catch (Throwable) {
        // best effort
    }
}

flowsFinish();
