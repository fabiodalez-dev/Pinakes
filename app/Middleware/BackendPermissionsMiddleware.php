<?php
declare(strict_types=1);

namespace App\Middleware;

use App\Support\HtmlHelper;
use App\Support\Permissions;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Response;

/** Covers backend routes even when a plugin omitted its route-level guard. */
final class BackendPermissionsMiddleware implements MiddlewareInterface
{
    /**
     * Legacy Italian first segment of an admin path => the English one it
     * redirects to. app/Routes/web.php registers one redirect route per entry
     * from this same list (so the two cannot drift apart), and this middleware
     * judges such a path as its English target: no capability maps to the
     * Italian spelling, so without the translation a custom role was refused
     * on a bookmark that only redirects to a page it may open.
     *
     * @var array<string, string>
     */
    public const LEGACY_ADMIN_SEGMENTS = [
        'libri'        => 'books',
        'prestiti'     => 'loans',
        'utenti'       => 'users',
        'collane'      => 'series',
        'autori'       => 'authors',
        'generi'       => 'genres',
        'editori'      => 'publishers',
        'prenotazioni' => 'reservations',
        'collocazione' => 'placement',
        'recensioni'   => 'reviews',
        'statistiche'  => 'statistics',
        'presenze'     => 'attendance',
        'fornitori'    => 'suppliers',
    ];

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $path = $request->getUri()->getPath();
        // Decide on the path the router dispatches: Slim rawurldecode()s it once
        // before matching, so '/%61dmin/books' reaches /admin/books and must be
        // gated as such. Repeated leading slashes are collapsed so that a form the
        // router would not route anyway is gated rather than waved through.
        // Permissions::authorizePath() decodes the same way and refuses (for
        // custom roles) anything that is not a plain decoded path: an encoded
        // '/', '\' or NUL, or a '%' left after the one decode.
        $decoded = rawurldecode($path);
        $base = HtmlHelper::getBasePath();
        $local = $base !== '' && str_starts_with($decoded, $base . '/') ? substr($decoded, strlen($base)) : $decoded;
        $local = '/' . ltrim($local, '/');
        if ($local === '/admin' || (!str_starts_with($local, '/admin/') && !str_starts_with($local, '/api/admin/'))
            || empty($_SESSION['user'])) {
            return $handler->handle($request);
        }
        if (!Permissions::authorizePath($this->legacyTarget($path, $local, $base), null, $request->getMethod())) {
            $response = new Response(403);
            // A refusal has to arrive in the shape the caller reads: JSON for an
            // /api/ route, an XHR call or a fetch() asking for JSON (the same
            // rule as AdminAuthMiddleware), the readable text for a browser.
            if (str_starts_with($local, '/api/')
                || strtolower($request->getHeaderLine('X-Requested-With')) === 'xmlhttprequest'
                || str_contains($request->getHeaderLine('Accept'), 'application/json')) {
                $response->getBody()->write((string) json_encode([
                    'error' => true,
                    'message' => __('Non hai il permesso di accedere a questa sezione.'),
                    'code' => 'FORBIDDEN',
                ], JSON_UNESCAPED_UNICODE));
                return $response->withHeader('Content-Type', 'application/json')->withHeader('Cache-Control', 'no-store');
            }
            $response->getBody()->write(__('Non hai il permesso di accedere a questa sezione.'));
            return $response->withHeader('Cache-Control', 'no-store');
        }
        return $handler->handle($request);
    }

    /**
     * The path to authorise: the request path itself, or, for a legacy Italian
     * admin path, the English path its redirect leads to. Only the first
     * segment after /admin/ is translated, and only on an exact match, so
     * '/admin/libri-x' is judged as written (and refused for a custom role).
     * The raw path is returned untouched in every other case, so
     * Permissions::authorizePath() still sees (and refuses) odd encodings.
     */
    private function legacyTarget(string $path, string $local, string $base): string
    {
        if (preg_match('#^/admin/([^/]+)(/.*)?$#', $local, $m) !== 1 || !isset(self::LEGACY_ADMIN_SEGMENTS[$m[1]])
            || str_contains($path, '%')) {
            return $path;
        }

        return $base . '/admin/' . self::LEGACY_ADMIN_SEGMENTS[$m[1]] . ($m[2] ?? '');
    }
}
