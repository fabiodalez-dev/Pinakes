<?php
declare(strict_types=1);

/**
 * Private mode — an allow-listed prefix must not open the catalogue.
 *
 * The allow-list matched by prefix: any path beginning with a login route plus
 * "/", or with /health, /assets/, /language/… was let through. web.php has a
 * catch-all `/{authorSlug}/{bookSlug}/{id}` that ignores its two slugs and
 * loads the book by id, so `GET /login/x/42` — logged out, private mode on —
 * reached the book controller, whose 301 to the canonical URL discloses the
 * author and the title of any book id (and serves the page itself when the
 * slugs happen to be the canonical ones).
 *
 *   A. Catalogue-shaped paths under every allow-listed prefix are refused.
 *   B. Look-alike paths that only share a prefix are refused.
 *   C. What the login wall needs stays reachable.
 *   D. A language added by the administrator keeps its own login route open
 *      (the redirect target must never be refused: that is a redirect loop).
 *
 * No database needed. Run: php tests/private-mode-prefix-bypass.unit.php
 */

require __DIR__ . '/../vendor/autoload.php';

use App\Middleware\PrivateModeMiddleware;
use App\Support\RouteTranslator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

$passed = 0;
$failed = 0;
$check = static function (bool $condition, string $label) use (&$passed, &$failed): void {
    if ($condition) {
        $passed++;
        echo "  OK   {$label}\n";
        return;
    }
    $failed++;
    echo "  FAIL {$label}\n";
};

$_SESSION = [];
$handler = new class implements RequestHandlerInterface {
    public int $calls = 0;

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->calls++;
        return new Response(204);
    }
};
// Private mode ON, read without a database.
$middleware = new PrivateModeMiddleware(static fn (): string => '1');
$factory = new ServerRequestFactory();

$reaches = static function (string $path) use ($middleware, $factory, $handler): bool {
    $before = $handler->calls;
    $response = $middleware->process($factory->createServerRequest('GET', $path), $handler);
    return $response->getStatusCode() === 204 && $handler->calls === $before + 1;
};

$authRoutes = [];
foreach (['login', 'logout', 'register', 'register_success', 'verify_email', 'forgot_password', 'reset_password'] as $key) {
    foreach (['it_IT', 'en_US', 'de_DE', 'fr_FR', 'da_DK'] as $locale) {
        $route = RouteTranslator::getRouteForLocale($key, $locale);
        if ($route !== '') {
            $authRoutes[$route] = true;
        }
    }
}
$authRoutes = array_keys($authRoutes);

// ---------------------------------------------------------------------------
echo "A. Catalogue-shaped paths under an allow-listed prefix are refused\n";
// ---------------------------------------------------------------------------
$prefixes = array_merge($authRoutes, [
    '/login', '/health', '/assets', '/css', '/js', '/img', '/images', '/fonts',
    '/installer', '/language', '/i18n', '/favicon', '/favicon.ico', '/robots.txt',
    '/.well-known', '/_e2e',
]);
foreach ($prefixes as $prefix) {
    $path = $prefix . '/some-book/42';
    $check(!$reaches($path), "{$path} does not reach the application");
}
$check(!$reaches('/uploads/settings/42'), '/uploads/settings/42 does not reach the application');

// ---------------------------------------------------------------------------
echo "B. Paths that only share a prefix are refused\n";
// ---------------------------------------------------------------------------
foreach ([
    '/healthcheck-of-something',
    '/health/anything',
    '/robots.txt/anything',
    '/robots.txtx',
    '/login/anything',
    '/language/it_IT/extra',
    '/i18n/it_IT/extra',
    '/faviconized/page',
    '/installerx',
] as $path) {
    $check(!$reaches($path), "{$path} does not reach the application");
}

// ---------------------------------------------------------------------------
echo "C. What the login wall needs stays reachable\n";
// ---------------------------------------------------------------------------
$needed = array_merge($authRoutes, [
    '/login', '/login.php', '/health', '/robots.txt', '/favicon.ico', '/favicon-32x32.png',
    '/assets/main.css', '/assets/tinymce/models/dom/model.min.js',
    '/css/a.css', '/js/a.js', '/img/a.png', '/images/a.png', '/fonts/a.woff2',
    '/uploads/settings/logo.png',
    '/installer', '/installer/', '/installer/index.php', '/installer/assets/installer.js',
    '/language/it_IT', '/language/en_US', '/i18n/it_IT',
    '/.well-known/security.txt', '/.well-known/acme-challenge/token',
    '/_e2e/flush-cache',
    '/api/v1/health', '/api/public/books/search', '/_pinakes/litespeed-purge',
]);
foreach ($needed as $path) {
    $check($reaches($path), "{$path} reaches the application");
}
foreach ($authRoutes as $route) {
    $check($reaches($route . '/'), "{$route}/ (trailing slash) reaches the application");
}

// ---------------------------------------------------------------------------
echo "D. A language added by the administrator keeps its login route open\n";
// ---------------------------------------------------------------------------
$languages = new ReflectionProperty(\App\Support\I18n::class, 'languagesCache');
$loaded = new ReflectionProperty(\App\Support\I18n::class, 'languagesLoadedFromDb');
$languages->setAccessible(true);
$loaded->setAccessible(true);
$previous = [$languages->getValue(), $loaded->getValue()];
$languages->setValue(null, ['it_IT' => 'Italiano', 'es_ES' => 'Español']);
$loaded->setValue(null, true);
$spanishLogin = RouteTranslator::getRouteForLocale('login', 'es_ES');
if ($spanishLogin === '' || in_array($spanishLogin, $authRoutes, true)) {
    // No distinct es_ES route in this checkout: nothing extra to assert.
    echo "  --   es_ES has no login route of its own here ({$spanishLogin}); skipped\n";
} else {
    $check($reaches($spanishLogin), "{$spanishLogin} (es_ES login) reaches the application");
    $check(!$reaches($spanishLogin . '/some-book/42'), "{$spanishLogin}/some-book/42 does not");
}
$languages->setValue(null, $previous[0]);
$loaded->setValue(null, $previous[1]);

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
