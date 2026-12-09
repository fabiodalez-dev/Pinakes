<?php
declare(strict_types=1);

/**
 * Maintenance gate — only the update UI, the login and static files get through.
 *
 * public/index.php matched its allow-list by prefix, so anything beginning with
 * /login reached the application during an update: `/login/x/42` is answered by
 * the catalogue's `/{authorSlug}/{bookSlug}/{id}` route, against a database the
 * update may have left half-migrated.
 *
 *   A. Catalogue-shaped and look-alike paths are held at the maintenance page.
 *   B. The update UI, login/logout (localised too) and assets stay reachable.
 *   C. public/index.php asks this gate, not an inline prefix loop.
 *
 * No database needed. Run: php tests/maintenance-gate-paths.unit.php
 */

require __DIR__ . '/../vendor/autoload.php';

use App\Support\MaintenanceGate;

$passed = 0;
$failed = 0;
$check = static function (bool $condition, string $label) use (&$passed, &$failed): void {
    if ($condition) { $passed++; echo "  OK   {$label}\n"; return; }
    $failed++;
    echo "  FAIL {$label}\n";
};
$auth = ['/accedi', '/esci'];

echo "A. Held at the maintenance page\n";
foreach ([
    '/', '/catalogo', '/login/x/42', '/logout/x/42', '/accedi/x/42', '/esci/some-book/42',
    '/assets/x/42', '/login/anything', '/loginx', '/logout-everything', '/favicon.ico/x/42',
    '/admin/updatesx', '/admin/books', '/api/books/1/availability', '/login/x/42?next=/admin',
    // The book catch-all /{authorSlug}/{bookSlug}/{id} answers here too.
    '/admin/updates/42', '/admin/updates/42/', '/admin/updates/42?x=1',
    // The router decodes the path once (rawurldecode) before matching.
    '/assets/x/%34%32', '/admin/updates/%342', '/assets%2Fx%2F42', '/%61dmin/updates/42',
] as $uri) {
    $check(!MaintenanceGate::allows($uri, $auth), "{$uri} is held");
}

echo "B. Still reachable\n";
foreach ([
    '/admin/updates', '/admin/updates/status', '/admin/updates/maintenance/clear', '/assets/app%20file.js', '/%61dmin/updates/status',
    '/admin/updates/backup/restore-upload', '/admin/updates?tab=backups',
    '/assets/main.css', '/assets/tinymce/tinymce.min.js', '/assets/main.css?v=0.9.7',
    '/favicon.ico', '/login', '/logout', '/login?error=private_mode', '/login/',
    '/accedi', '/esci', '/accedi?return=%2Fadmin%2Fupdates',
] as $uri) {
    $check(MaintenanceGate::allows($uri, $auth), "{$uri} passes");
}
$check(MaintenanceGate::allows('/login', []), '/login passes with no localised routes');
$check(!MaintenanceGate::allows('/accedi', []), 'a route that is not this install\'s login is held');

echo "C. public/index.php uses the gate\n";
$index = (string) file_get_contents(__DIR__ . '/../public/index.php');
$check(str_contains($index, 'MaintenanceGate::allows('), 'index.php calls MaintenanceGate::allows()');
$check(!str_contains($index, 'strpos($requestUri, $path) === 0'), 'the inline prefix match is gone');

echo "D. The base path of a subfolder install is removed in either spelling\n";
// HtmlHelper::getBasePath() gives the folder encoded (from APP_CANONICAL_URL)
// or decoded (from SCRIPT_NAME); REQUEST_URI is always the raw, encoded form.
foreach (['/biblioteca%20test', '/biblioteca test'] as $base) {
    $check(MaintenanceGate::stripBasePath('/biblioteca%20test/login', $base) === '/login', "'{$base}': /biblioteca%20test/login becomes /login");
    $check(MaintenanceGate::allows(MaintenanceGate::stripBasePath('/biblioteca%20test/login', $base), $auth), "'{$base}': the login passes during maintenance");
    $check(MaintenanceGate::stripBasePath('/biblioteca%20test', $base) === '/', "'{$base}': the bare base path is /");
    $check(MaintenanceGate::stripBasePath('/biblioteca%20test/x/%34%32', $base) === '/x/%34%32', "'{$base}': the rest keeps its encoding (decoded once, by allows())");
    $check(!MaintenanceGate::allows(MaintenanceGate::stripBasePath('/biblioteca%20test/x/%34%32', $base), $auth), "'{$base}': the catalogue shape is still held");
    $check(MaintenanceGate::stripBasePath('/biblioteca%20testx/login', $base) === '/biblioteca%20testx/login', "'{$base}': a longer folder name is not cut");
}
$check(MaintenanceGate::stripBasePath('/biblioteca/login', '/biblioteca') === '/login', 'a plain base path is removed');
$check(MaintenanceGate::stripBasePath('/login', '') === '/login', 'no base path: unchanged');

echo "E. The front controller next to an older app/ without the gate\n";
// A failed update rolled back by a release that did not restore public/index.php.
// Its real maintenance block runs in a child where the class cannot be loaded.
$from = strpos($index, '// Check for maintenance mode (created during updates)');
$to = strpos($index, '    if (!$isAllowed) {', (int) $from);
$check($from !== false && $to !== false, 'the maintenance block is where this test expects it');
$block = substr($index, (int) $from, (int) $to - (int) $from);
$block = str_replace("__DIR__ . '/../storage/.maintenance'", '__FILE__', $block);
$child = tempnam(sys_get_temp_dir(), 'mgate');
file_put_contents($child, "<?php\nnamespace App\\Support { class HtmlHelper { public static function getBasePath(): string { return \$_SERVER['BASE']; } }"
    . " class RouteTranslator { public static function route(string \$k): string { return ['login' => '/accedi', 'logout' => '/esci'][\$k]; } } }\n"
    . "namespace {\n\$_SERVER['REQUEST_URI'] = \$argv[1]; \$_SERVER['BASE'] = \$argv[2];\n" . $block . "    echo \$isAllowed ? 'passes' : 'held';\n}\n}\n");
foreach ([
    ['/admin/updates/status', '', 'passes'], ['/biblioteca/admin/updates', '/biblioteca', 'passes'], ['/biblioteca/accedi?x=1', '/biblioteca', 'passes'],
    ['/assets/main.css', '', 'passes'], ['/login', '', 'passes'],
    ['/', '', 'held'], ['/login/x/42', '', 'held'], ['/admin/updates/42', '', 'held'], ['/admin/updatesx', '', 'held'], ['/admin/books', '', 'held'],
] as [$uri, $base, $expected]) {
    $output = [];
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($child) . ' ' . escapeshellarg($uri) . ' ' . escapeshellarg($base) . ' 2>&1', $output);
    $check(implode("\n", $output) === $expected, "{$base}|{$uri}: {$expected} (" . substr(implode(' ', $output), 0, 120) . ')');
}
unlink($child);

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
