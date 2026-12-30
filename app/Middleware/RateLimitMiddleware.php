<?php
declare(strict_types=1);

namespace App\Middleware;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;
use App\Support\ClientIpResolver;
use App\Support\RateLimiter;

class RateLimitMiddleware implements MiddlewareInterface
{
    /** $formRedirectRoute for a path that answers a GET with the form and words error=rate_limit. */
    public const SAME_PAGE = '';

    private int $maxAttempts;
    private int $window; // in seconds
    private ?string $actionKey;
    private ?string $formRedirectRoute;
    /** @var list<string> */
    private array $keptFields;

    /**
     * @param string|null $formRedirectRoute Where a browser FORM over the
     *        limit is sent: SAME_PAGE for the path it was posted to, or an
     *        application route without the base path (e.g. the contacts page
     *        for the POST-only contact submit route). Only for a page that
     *        words error=rate_limit. Null, the default, answers the plain 429:
     *        most limited routes accept only POST, and a browser sent back to
     *        one of them lands on a "method not allowed" page.
     * @param list<string> $keptFields Fields of the refused form, each a list
     *        of names, that its page gets back in the query. Never a secret.
     */
    public function __construct(int $maxAttempts = 10, int $window = 900, ?string $actionKey = null, ?string $formRedirectRoute = null, array $keptFields = []) // 15 minutes default
    {
        $this->maxAttempts = max(1, $maxAttempts);
        $this->window = max(1, $window);
        $this->actionKey = $actionKey;
        $this->formRedirectRoute = $formRedirectRoute;
        $this->keptFields = $keptFields;
    }

    public function process(Request $request, RequestHandler $handler): Response
    {
        // Test-env escape hatch — opt-in via PINAKES_E2E_BYPASS_RATE_LIMIT=1
        // in the env (NOT shipped to production .env). When set, the flag
        // bypasses *every* instance of this middleware, not only the login
        // throttle — also register/forgot-password and any future route
        // that wires this middleware in. That is exactly what an E2E
        // suite with ~30 serial describe blocks (each with a beforeAll
        // login) needs: without this flag the 5/300s throttle saturates
        // after ~6 hooks and the remaining tests cascade to "did not run".
        // Production is unaffected — the flag is ignored when absent or
        // empty, and only `1`/`true` enables it.
        $bypassFlag = $_ENV['PINAKES_E2E_BYPASS_RATE_LIMIT']
            ?? getenv('PINAKES_E2E_BYPASS_RATE_LIMIT')
            ?: '';
        if ($bypassFlag === '1' || strtolower((string) $bypassFlag) === 'true') {
            return $handler->handle($request);
        }

        $ip = $this->getClientIP($request);
        // Use action-based key if provided (prevents bypass via localized URLs)
        $endpoint = $this->actionKey ?? $request->getUri()->getPath();
        // IPv6 clients share one bucket per /64 (RateLimiter::clientKey).
        $identifier = RateLimiter::clientKey($ip) . ':' . $endpoint;

        if (RateLimiter::isLimited($identifier, $this->maxAttempts, $this->window)) {
            return self::limitedResponse($request, $this->window, $this->formRedirectRoute, $this->keptFields);
        }

        return $handler->handle($request);
    }

    /**
     * The answer to a caller over a limit, in the shape that caller reads.
     * Public and static so a limit enforced elsewhere (the per-account login
     * limit in AuthController) answers exactly like this middleware.
     *
     * @param list<string> $keptFields
     */
    public static function limitedResponse(Request $request, int $window, ?string $formRedirectRoute = null, array $keptFields = []): Response
    {
        $formRedirect = self::formRedirectTarget($request, $formRedirectRoute, $keptFields);
        if ($formRedirect !== null) {
            // A browser submitting a form would be shown the raw JSON below as
            // a page. Send it back to the form, which words the error itself.
            return (new \Slim\Psr7\Response(303))
                ->withHeader('Location', $formRedirect)
                ->withHeader('Retry-After', (string) $window);
        }

        {
            $response = new \Slim\Psr7\Response();
            $body = fopen('php://temp', 'r+');
            if ($body === false) {
                // Fallback: return response without body if stream creation fails
                return $response
                    ->withStatus(429)
                    ->withHeader('Retry-After', (string) $window);
            }

            $jsonData = json_encode([
                'error' => __('Too many requests'),
                'message' => __('Rate limit exceeded. Please try again later.')
            ]);

            if ($jsonData === false) {
                // Fallback: use hardcoded JSON if encoding fails
                $jsonData = '{"error":"Too many requests","message":"Rate limit exceeded. Please try again later."}';
            }
            fwrite($body, $jsonData);

            rewind($body);
            return $response
                ->withStatus(429)
                ->withHeader('Content-Type', 'application/json')
                ->withHeader('Retry-After', (string) $window)
                ->withBody(new \Slim\Psr7\Stream($body));
        }
    }

    /**
     * Where to send a browser whose FORM went over the limit, or null when the
     * caller is not one: only a POST whose Accept names text/html and that is
     * neither XHR nor asking for JSON. A fetch() sends Accept: *\/* and keeps
     * the JSON 429; a GET is never redirected (to itself: a loop).
     *
     * The target is the page the route registration names, with error=rate_limit. If
     * the Referer is that same page its query string is kept, so the reset
     * form comes back with the token it needs; any other Referer is ignored.
     * The kept fields are as this form had them, not as its page began.
     *
     * @param list<string> $keptFields
     */
    private static function formRedirectTarget(Request $request, ?string $formRedirectRoute, array $keptFields): ?string
    {
        if ($formRedirectRoute === null) {
            return null;
        }
        $accept = $request->getHeaderLine('Accept');
        if (strtoupper($request->getMethod()) !== 'POST'
            || !str_contains($accept, 'text/html')
            || str_contains($accept, 'application/json')
            || strtolower($request->getHeaderLine('X-Requested-With')) === 'xmlhttprequest') {
            return null;
        }

        $path = $request->getUri()->getPath();
        if ($formRedirectRoute !== self::SAME_PAGE) {
            // A route that only accepts POST has no page of its own to go back
            // to: the GET the browser makes next would be a 404/405. The route
            // registration names the page that shows the form instead. It is
            // given without the base path, which the request path above
            // already carries on a subfolder install.
            $path = \App\Support\HtmlHelper::getBasePath() . $formRedirectRoute;
        }
        if ($path === '' || $path[0] !== '/' || str_starts_with($path, '//') || preg_match('/[\x00-\x1F\x7F\\\\]/', $path) === 1) {
            return null;
        }

        $query = [];
        $referer = parse_url($request->getHeaderLine('Referer'));
        if (is_array($referer) && ($referer['path'] ?? '') === $path && isset($referer['query'])) {
            parse_str((string) $referer['query'], $query);
        }
        unset($query['error'], $query['success'], $query['sent']);
        $query['error'] = 'rate_limit';
        $body = (array) ($request->getParsedBody() ?? []);
        foreach ($keptFields as $field) {
            $query[$field] = array_values(array_unique(array_filter((array) ($body[$field] ?? []), 'is_string')));
        }

        return $path . '?' . http_build_query($query);
    }

    /**
     * Get the real client IP considering proxies
     */
    private function getClientIP(Request $request): string
    {
        return self::clientIp($request);
    }

    /**
     * The client address every limiter keys on: the direct peer, or the
     * address a TRUSTED proxy forwards (ClientIpResolver). Public so a limit
     * enforced outside this middleware counts the same client the same way.
     */
    public static function clientIp(Request $request): string
    {
        $serverParams = $request->getServerParams();
        $headers = [];
        foreach (['X-Forwarded-For', 'X-Real-IP', 'CF-Connecting-IP', 'True-Client-IP', 'X-Client-IP'] as $name) {
            $headers[$name] = $request->getHeaderLine($name);
        }

        return ClientIpResolver::resolve((string) ($serverParams['REMOTE_ADDR'] ?? 'unknown'), $headers);
    }
}
