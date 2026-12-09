<?php
declare(strict_types=1);

namespace App\Support;

/**
 * Which requests may reach the application while storage/.maintenance exists.
 *
 * Used by public/index.php before the application boots. Kept apart from it so
 * the rule can be tested: the previous inline check matched by prefix, so
 * `/login/x/42` (the catalogue's `/{authorSlug}/{bookSlug}/{id}` route) reached
 * the application in the middle of an update, against a half-migrated database.
 */
final class MaintenanceGate
{
    /** web.php's canonical book route, `/{authorSlug}/{bookSlug}/{id}`. */
    private const CATALOGUE_CATCH_ALL = '#^/[^/]+/[^/]+/\d+/?$#';

    /**
     * REQUEST_URI without the base path of a subfolder install, still in its
     * raw (encoded) form: allows() decodes it once, as the router does.
     *
     * The base path can come encoded (from APP_CANONICAL_URL) or decoded (from
     * SCRIPT_NAME), so the leading segments are compared decoded; only whole
     * segments are removed.
     */
    public static function stripBasePath(string $requestUri, string $basePath): string
    {
        $basePath = rtrim($basePath, '/');
        if ($basePath === '') {
            return $requestUri;
        }
        $segments = count(explode('/', ltrim($basePath, '/')));
        $parts = explode('/', ltrim($requestUri, '/'), $segments + 1);
        if (count($parts) < $segments) {
            return $requestUri;
        }
        $head = '/' . implode('/', array_slice($parts, 0, $segments));
        $tail = $parts[$segments] ?? null;
        // The last base segment may carry the query string: "/base?x=1".
        $query = '';
        $last = $parts[$segments - 1];
        if ($tail === null && ($q = strpos($last, '?')) !== false) {
            $query = substr($last, $q);
            $head = substr($head, 0, strlen($head) - strlen($last) + $q);
        }
        if (rawurldecode($head) !== rawurldecode($basePath)) {
            return $requestUri;
        }
        return $tail === null ? '/' . ltrim($query, '/') : '/' . $tail;
    }

    /**
     * @param string       $requestUri REQUEST_URI with the base path already removed
     * @param list<string> $authRoutes the install's localised login/logout routes
     */
    public static function allows(string $requestUri, array $authRoutes = []): bool
    {
        // Judged in the form the router matches: Slim's RouteResolver decodes
        // the path once (rawurldecode), so /assets/x/%34%32 reaches the book
        // route as /assets/x/42.
        $path = rawurldecode((string) parse_url($requestUri, PHP_URL_PATH));
        if ($path === '' || $path[0] !== '/') {
            $path = '/' . ltrim($path, '/');
        }

        // The catalogue's catch-all `/{authorSlug}/{bookSlug}/{id}` answers
        // under any two first segments, the allowed prefixes below included
        // (/admin/updates/42, /assets/x/42): such a path never passes. No
        // update endpoint or static file has that shape.
        if (preg_match(self::CATALOGUE_CATCH_ALL, $path) === 1) {
            return false;
        }

        // The update UI and its endpoints: an administrator drives the update
        // (and clears a stuck lock) from here.
        if ($path === '/admin/updates' || str_starts_with($path, '/admin/updates/')) {
            return true;
        }
        // Static files; when one is missing the request falls through to the
        // application, where nothing but a 404 answers under /assets/.
        if (str_starts_with($path, '/assets/')) {
            return true;
        }

        // Exact paths only: the login/logout routes so an administrator can
        // ALWAYS authenticate while the site is locked, and the favicon.
        $exact = ['/favicon.ico', '/login', '/logout'];
        foreach ($authRoutes as $route) {
            if ($route !== '') {
                $exact[] = $route;
            }
        }
        $withoutTrailingSlash = $path === '/' ? '/' : rtrim($path, '/');

        return in_array($withoutTrailingSlash, $exact, true);
    }
}
