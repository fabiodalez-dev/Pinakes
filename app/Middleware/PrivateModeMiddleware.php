<?php
declare(strict_types=1);

namespace App\Middleware;

use App\Support\ConfigStore;
use App\Support\HtmlHelper;
use App\Support\I18n;
use App\Support\RouteTranslator;
use App\Support\SecureLogger;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;
use Slim\Psr7\Response as SlimResponse;

/**
 * Private mode (issue #158): when an administrator enables
 * security.private_mode, the entire public site is restricted to authenticated
 * users. Logged-out visitors are redirected to the login page and only the
 * authentication flow, the installer and static assets stay reachable.
 *
 * Off by default — the library remains fully public unless an admin opts in.
 *
 * Runs AFTER RememberMeMiddleware so a returning user auto-logged-in via a
 * persistent token is already recognised here.
 */
class PrivateModeMiddleware implements MiddlewareInterface
{
    /** Auth route keys that must stay reachable while logged out. */
    private const AUTH_ROUTE_KEYS = [
        'login', 'logout', 'register', 'register_success',
        'verify_email', 'forgot_password', 'reset_password',
    ];

    /**
     * Locales whose route variants are always registered in web.php. The
     * languages the administrator added are joined to these at request time.
     */
    private const LOCALES = ['it_IT', 'en_US', 'de_DE', 'fr_FR', 'da_DK', 'ru_RU'];

    /**
     * Directory prefixes always allowed (static assets, the installer).
     *
     * These are DIRECTORIES of files the web server answers on its own; a
     * request under them reaches the application only when no such file
     * exists. isAllowed() therefore refuses, under any of them, a path shaped
     * like the catalogue's catch-all route (see CATALOGUE_CATCH_ALL).
     *
     * NOTE: `/uploads/` is deliberately NOT blanket-allowed. It also holds
     * private library content — digital-library files (`/uploads/digital/`),
     * archive documents (`/uploads/archives/documents/`) and generic storage
     * (`/uploads/storage/`) — which must stay behind the login wall in private
     * mode. Only `/uploads/settings/` (the admin-uploaded branding/logo shown
     * on the login & register pages) is exposed.
     */
    private const ALLOWED_PREFIXES = [
        '/assets/', '/css/', '/js/', '/img/', '/images/', '/fonts/',
        '/uploads/settings/',
        '/installer/',
        '/.well-known/',
        // Test-only cache-flush endpoint (web.php): the route 404s unless the
        // server env sets PINAKES_E2E_CACHE_FLUSH=1, so allowing the prefix
        // exposes nothing in production. E2E specs must be able to flush the
        // page cache even while a test has private mode enabled.
        '/_e2e/',
        // Security scan F3 (CWE-862): /feed.xml, /sitemap(.xml) and /llms.txt
        // are content-bearing — they leak book titles, authors, descriptions and
        // enumerate every catalog URL to unauthenticated visitors. In private
        // mode the whole catalog must be behind the login wall, so they are NOT
        // allow-listed here (they stay fully public when private mode is off,
        // since isAllowed() only runs once advanced.private_mode === '1').
    ];

    /**
     * API surfaces that enforce their OWN access policy.
     *
     * `/api/public` validates API keys, while `/api/v1` deliberately exposes
     * discovery/auth routes and protects the remaining Mobile API routes with
     * bearer-token middleware. Private mode must not pre-empt either surface
     * with its web-session 401 before those policies run.
     */
    private const SELF_AUTHENTICATING_API_PREFIXES = [
        '/api/public',
        '/api/v1',
    ];

    /** Infrastructure endpoints that are one exact path, nothing below it. */
    private const ALLOWED_EXACT_PATHS = [
        '/health', '/robots.txt', '/installer', '/login', '/login.php',
        // The two steps of the oidc-login plugin: part of signing in, 404
        // while the plugin is off.
        '/auth/oidc/start', '/auth/oidc/callback',
    ];

    /**
     * Endpoints that take exactly ONE more segment: the language switch and
     * the interface strings (the same for every visitor: the login page needs
     * them), and the favicon variants the browser asks for at the root.
     */
    private const ALLOWED_SINGLE_SEGMENT = '#^/(?:language/[^/]+|i18n/[^/]+|favicon[^/]*)$#';

    /**
     * web.php's canonical book route, `/{authorSlug}/{bookSlug}/{id}`: it
     * ignores both slugs and loads the book by id, so it answers under ANY
     * first segment — including every prefix allowed here. Without this,
     * `/login/x/42` or `/assets/x/42` walked a logged-out visitor past the
     * login wall into the book controller, whose redirect to the canonical URL
     * names the author and the title of whatever id was asked for.
     */
    private const CATALOGUE_CATCH_ALL = '#^/[^/]+/[^/]+/\d+/?$#';

    /** Exact infrastructure endpoints authenticated without a web session. */
    private const SELF_AUTHENTICATING_PATHS = [
        '/_pinakes/litespeed-purge',
    ];

    /** @var callable(): mixed */
    private $settingReader;

    /** One log line per request, however many times the check runs. */
    private static bool $readFailureLogged = false;

    /**
     * @param (callable(): mixed)|null $settingReader returns the raw
     *        advanced.private_mode value and THROWS when the settings cannot be
     *        read. Injectable for tests; defaults to ConfigStore::getStrict().
     */
    public function __construct(?callable $settingReader = null)
    {
        $this->settingReader = $settingReader
            ?? static fn (): mixed => ConfigStore::getStrict('advanced.private_mode', '0');
    }

    /**
     * Fail closed: an absent or explicit '0' setting means public (as before),
     * but a settings read that FAILED (DB unreachable, query error) means
     * private for this request. The login, password-reset and asset routes
     * stay reachable, so an administrator can still sign in.
     */
    private function isPrivateModeOn(): bool
    {
        try {
            $value = ($this->settingReader)();
        } catch (\Throwable $e) {
            if (!self::$readFailureLogged) {
                self::$readFailureLogged = true;
                SecureLogger::warning('[PrivateMode] settings read failed; treating private mode as ON for this request', [
                    'exception' => get_class($e),
                ]);
            }
            return true;
        }
        // ConfigStore stores the flag as '1'/'0' (string); a boolean true can
        // reach here after an in-request ConfigStore::set().
        return $value === true || (is_scalar($value) && (string) $value === '1');
    }

    public function process(Request $request, RequestHandler $handler): Response
    {
        // Authenticated users are never restricted by this middleware.
        if (!empty($_SESSION['user'])) {
            return $handler->handle($request);
        }

        // Feature is opt-in and off by default (but fails closed on a read error).
        if (!$this->isPrivateModeOn()) {
            return $handler->handle($request);
        }

        $path = $this->normalizePath($request->getUri()->getPath());

        if ($this->isAllowed($path)) {
            return $handler->handle($request);
        }

        // The app opens Digital Library files with a signed link instead of a session.
        // Let it reach ProtectedUploadController, which verifies the signature and the
        // file's own visibility and answers 403 to anything forged or expired.
        if (str_starts_with($path, '/uploads/digital/') && isset($request->getQueryParams()['pk_sig'])) {
            return $handler->handle($request);
        }

        // API consumers get a JSON 401; browsers are redirected to the login page.
        if (str_starts_with($path, '/api/')) {
            $res = new SlimResponse(401);
            $res->getBody()->write(json_encode([
                'error' => true,
                'message' => __('Autenticazione richiesta.'),
            ], JSON_UNESCAPED_UNICODE));
            return $res->withHeader('Content-Type', 'application/json');
        }

        $loginUrl = RouteTranslator::route('login') . '?error=private_mode';
        return (new SlimResponse(302))->withHeader('Location', $loginUrl);
    }

    /**
     * The path as the router will match it, without the base path (subfolder
     * installs) so comparisons are absolute.
     *
     * PSR-7 keeps the percent-encoding; Slim's RouteResolver decodes the path
     * once (rawurldecode) before dispatching. Every rule here is judged on
     * that same decoded form: on the raw one, /assets/x/%34%32 or
     * /language/x%2F42 would pass a prefix or single-segment rule and then
     * reach the book catch-all as /assets/x/42 or /language/x/42.
     *
     * The base path is compared in that same decoded form. Slim registers
     * every route as basePath . pattern and matches it against the decoded
     * path, so the literal base path is tried first (exactly what the router
     * strips: /biblioteca%2520test/x/y/42 decodes to /biblioteca%20test/x/y/42
     * and is judged as /x/y/42). Then its decoded form: APP_CANONICAL_URL keeps
     * the encoding (/biblioteca%20test) while the request path, once decoded,
     * reads /biblioteca test/login; without this the prefix stays and even the
     * login page is refused. The path is decoded once only, before every rule.
     */
    private function normalizePath(string $path): string
    {
        $path = rawurldecode($path);
        if ($path === '' || $path[0] !== '/') {
            $path = '/' . $path;
        }
        $basePath = rtrim(HtmlHelper::getBasePath(), '/');
        if ($basePath !== '') {
            foreach (array_unique([$basePath, rawurldecode($basePath)]) as $prefix) {
                // Whole segments only: /biblioteca does not strip /bibliotecax.
                if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
                    $path = substr($path, strlen($prefix));
                    break;
                }
            }
        }
        return $path === '' ? '/' : $path;
    }

    private function isAllowed(string $path): bool
    {
        // Before every allow rule: a path the catalogue's catch-all answers
        // is never let through, whatever prefix it starts with. No allowed
        // endpoint has that shape (API routes with an id have four segments,
        // e.g. /api/v1/catalog/books/42), while /api/v1/42 or /login/x/42
        // would reach the book controller and its redirect names the book.
        if (preg_match(self::CATALOGUE_CATCH_ALL, $path) === 1) {
            return false;
        }

        if (in_array($path, self::SELF_AUTHENTICATING_PATHS, true)) {
            return true;
        }

        // API surfaces with their own public/authenticated route policy: defer
        // to that policy instead of pre-empting with a web-session-based 401.
        foreach (self::SELF_AUTHENTICATING_API_PREFIXES as $prefix) {
            if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
                return true;
            }
        }

        // Locale-aware auth routes (all registered variants, any install
        // locale). Each is ONE path: none of them takes a sub-path, so a prefix
        // match would only open whatever catch-all route answers below it.
        $withoutTrailingSlash = $path === '/' ? '/' : rtrim($path, '/');
        foreach (self::AUTH_ROUTE_KEYS as $key) {
            foreach ($this->authLocales() as $locale) {
                $route = RouteTranslator::getRouteForLocale($key, $locale);
                if ($route !== '' && $withoutTrailingSlash === $route) {
                    return true;
                }
            }
        }

        // Infrastructure endpoints and the legacy English login aliases.
        if (in_array($path, self::ALLOWED_EXACT_PATHS, true)) {
            return true;
        }
        if (preg_match(self::ALLOWED_SINGLE_SEGMENT, $path) === 1) {
            return true;
        }

        // Static assets and the installer: directories (the catch-all shape
        // was refused at the top).
        foreach (self::ALLOWED_PREFIXES as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The fixed locales plus every language the administrator added: web.php
     * registers the auth routes for those too, and the redirect below targets
     * the current one — refusing it would be a redirect loop.
     *
     * @return list<string>
     */
    private function authLocales(): array
    {
        try {
            $available = array_keys(I18n::getAvailableLocales());
        } catch (\Throwable) {
            $available = [];
        }
        return array_values(array_unique(array_merge(
            self::LOCALES,
            array_filter($available, 'is_string')
        )));
    }
}
