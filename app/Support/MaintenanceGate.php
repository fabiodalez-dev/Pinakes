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
    /**
     * @param string       $requestUri REQUEST_URI with the base path already removed
     * @param list<string> $authRoutes the install's localised login/logout routes
     */
    public static function allows(string $requestUri, array $authRoutes = []): bool
    {
        $path = (string) parse_url($requestUri, PHP_URL_PATH);
        if ($path === '') {
            $path = '/';
        }

        // The update UI and its endpoints: an administrator drives the update
        // (and clears a stuck lock) from here.
        if ($path === '/admin/updates' || str_starts_with($path, '/admin/updates/')) {
            return true;
        }
        // Static files; when one is missing the request falls through to the
        // application, where nothing but a 404 answers under /assets/.
        if (str_starts_with($path, '/assets/') && preg_match('#^/[^/]+/[^/]+/\d+/?$#', $path) !== 1) {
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
