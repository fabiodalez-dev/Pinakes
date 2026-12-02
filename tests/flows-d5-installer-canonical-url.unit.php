<?php
declare(strict_types=1);

/**
 * Flows review D5-A2 — the canonical URL the installer detects must be a
 * plain scheme://host[:port], whatever the request headers carry.
 *
 * Installer::createEnvFile() wrote APP_CANONICAL_URL from X-Forwarded-Host /
 * Host / X-Forwarded-Port as received: a header with a space, a path, a quote
 * or an out-of-range port went into .env unvalidated and unquoted. A value
 * with whitespace is one phpdotenv refuses, so the freshly written .env could
 * not be loaded at all; a path or a userinfo part became the base of every
 * absolute link.
 *
 * Runs the REAL createEnvFile() against a temporary site directory and reads
 * the result back with Installer::readEnvFile() (the phpdotenv-compatible
 * reader), once per header combination.
 *
 *   A. Well-formed proxy headers are still honoured (no TRUSTED_PROXIES is
 *      configured during an install, and step 5 lets the operator correct it).
 *   B. A malformed X-Forwarded-Host is skipped in favour of the Host header.
 *   C. Malformed everything falls back to localhost; ports out of range are
 *      dropped; the file always stays loadable.
 *
 * No database needed. Run: php tests/flows-d5-installer-canonical-url.unit.php
 */

$ROOT = dirname(__DIR__);

if (!function_exists('__')) {
    function __(string $key, mixed ...$args): string
    {
        return $args ? sprintf($key, ...$args) : $key;
    }
}

require_once $ROOT . '/installer/classes/Installer.php';

final class D5CanonicalInstaller extends Installer
{
    // The probe of the configured database is not what this test is about.
    public function recordSchemaImportByOwner(): bool
    {
        return true;
    }
}

$failed = 0;
$passed = 0;
$check = static function (bool $cond, string $label) use (&$failed, &$passed): void {
    if ($cond) { $passed++; echo "  OK   $label\n"; }
    else       { $failed++; echo "  FAIL $label\n"; }
};

$tmpRoot = sys_get_temp_dir() . '/pk_d5canon_' . bin2hex(random_bytes(5));
mkdir($tmpRoot . '/sessions', 0700, true);
// createEnvFile() binds the install to the session: it needs a live one.
ini_set('session.use_cookies', '0');
ini_set('session.cache_limiter', '');
session_save_path($tmpRoot . '/sessions');
session_start();
$baseServer = $_SERVER;

/**
 * @param array<string, string> $server request headers / server vars
 * @return array{url: ?string, loadable: bool, raw: string}
 */
$detect = static function (array $server) use ($tmpRoot, $baseServer): array {
    $site = $tmpRoot . '/site_' . bin2hex(random_bytes(4));
    mkdir($site . '/storage', 0700, true);
    $_SERVER = $baseServer;
    foreach (['HTTPS', 'REQUEST_SCHEME', 'SERVER_PORT', 'SERVER_NAME', 'HTTP_HOST', 'HTTP_X_FORWARDED_HOST',
        'HTTP_X_FORWARDED_PROTO', 'HTTP_X_FORWARDED_PORT', 'HTTP_X_FORWARDED_SSL'] as $key) {
        unset($_SERVER[$key]);
    }
    $_SERVER['REMOTE_ADDR'] = '198.51.100.20';
    foreach ($server as $key => $value) {
        $_SERVER[$key] = $value;
    }
    $_SESSION = [];
    $installer = new D5CanonicalInstaller($site);
    $ok = $installer->createEnvFile('127.0.0.1', 'u', 'p', 'newdb', 3306);
    $raw = $ok && is_file($site . '/.env') ? (string) file_get_contents($site . '/.env') : '';
    $values = $raw !== '' ? Installer::readEnvFile($site . '/.env') : null;
    $_SERVER = $baseServer;
    return [
        'url' => is_array($values) && isset($values['APP_CANONICAL_URL']) ? (string) $values['APP_CANONICAL_URL'] : null,
        // Every key the installer writes after the URL must still be readable.
        'loadable' => is_array($values) && isset($values['APP_CANONICAL_URL'], $values['DB_NAME']),
        'raw' => $raw,
    ];
};
$isPlainOrigin = static function (?string $url): bool {
    if ($url === null || preg_match('#^https?://[A-Za-z0-9.\-\[\]:]+$#D', $url) !== 1) {
        return false;
    }
    $parts = parse_url($url);
    return is_array($parts) && isset($parts['host']) && !isset($parts['path'], $parts['query'], $parts['fragment'], $parts['user']);
};

// ---------------------------------------------------------------------------
echo "A. Well-formed headers are honoured\n";
// ---------------------------------------------------------------------------
$r = $detect(['HTTP_HOST' => 'library.example.org', 'SERVER_PORT' => '80']);
$check($r['url'] === 'http://library.example.org', 'Host header, port 80 -> http://library.example.org (got ' . var_export($r['url'], true) . ')');

$r = $detect(['HTTP_HOST' => 'backend:8080', 'SERVER_PORT' => '8080', 'HTTP_X_FORWARDED_HOST' => 'library.example.org',
    'HTTP_X_FORWARDED_PROTO' => 'https', 'HTTP_X_FORWARDED_PORT' => '443']);
$check($r['url'] === 'https://library.example.org', 'reverse proxy headers -> https://library.example.org (got ' . var_export($r['url'], true) . ')');

$r = $detect(['HTTP_HOST' => 'library.example.org:8443', 'HTTPS' => 'on', 'SERVER_PORT' => '8443']);
$check($r['url'] === 'https://library.example.org:8443', 'explicit non-default port is kept (got ' . var_export($r['url'], true) . ')');

$r = $detect(['HTTP_HOST' => '[::1]:8081', 'SERVER_PORT' => '8081']);
$check($r['url'] === 'http://[::1]:8081', 'bracketed IPv6 literal with port (got ' . var_export($r['url'], true) . ')');

$r = $detect(['HTTP_HOST' => '127.0.0.1:8193', 'SERVER_PORT' => '8193']);
$check($r['url'] === 'http://127.0.0.1:8193', 'IPv4 with port (got ' . var_export($r['url'], true) . ')');

// ---------------------------------------------------------------------------
echo "B. A malformed X-Forwarded-Host is skipped, the Host header is used\n";
// ---------------------------------------------------------------------------
$malformed = [
    'whitespace'      => 'good.example bad',
    'path'            => 'evil.example/phish',
    'query'           => 'evil.example?x=1',
    'fragment'        => 'evil.example#frag',
    'userinfo'        => 'user@evil.example',
    'double quote'    => 'evil"example',
    'dollar'          => 'evil$HOME.example',
    'backslash'       => 'evil\\example',
    'port not a number' => 'evil.example:80a',
    'empty label start' => '-evil.example',
];
foreach ($malformed as $label => $value) {
    $r = $detect(['HTTP_HOST' => 'library.example.org', 'SERVER_PORT' => '80', 'HTTP_X_FORWARDED_HOST' => $value]);
    $check($r['loadable'], "{$label}: the .env is still loadable");
    $check($r['url'] === 'http://library.example.org', "{$label}: canonical URL comes from Host (got " . var_export($r['url'], true) . ')');
}

// ---------------------------------------------------------------------------
echo "C. Nothing usable: localhost; bad ports are dropped\n";
// ---------------------------------------------------------------------------
$r = $detect(['HTTP_HOST' => 'bad host/..', 'SERVER_NAME' => 'also bad', 'SERVER_PORT' => '80']);
$check($r['loadable'] && $r['url'] === 'http://localhost', 'malformed Host and SERVER_NAME -> http://localhost (got ' . var_export($r['url'], true) . ')');

$r = $detect(['HTTP_HOST' => 'library.example.org', 'SERVER_PORT' => '80', 'HTTP_X_FORWARDED_PORT' => '99999']);
$check($isPlainOrigin($r['url']) && $r['url'] === 'http://library.example.org', 'X-Forwarded-Port 99999 is ignored (got ' . var_export($r['url'], true) . ')');

$r = $detect(['HTTP_HOST' => 'library.example.org', 'SERVER_PORT' => '80', 'HTTP_X_FORWARDED_PORT' => '8443 x']);
$check($r['loadable'] && $r['url'] === 'http://library.example.org', 'X-Forwarded-Port with junk is ignored (got ' . var_export($r['url'], true) . ')');

$r = $detect(['HTTP_HOST' => 'library.example.org:0', 'SERVER_PORT' => '80']);
$check($r['url'] === 'http://library.example.org', 'port 0 in Host is dropped (got ' . var_export($r['url'], true) . ')');

$r = $detect(['HTTP_HOST' => 'library.example.org', 'SERVER_PORT' => '80', 'HTTP_X_FORWARDED_PROTO' => 'javascript']);
$check($r['url'] === 'http://library.example.org', 'an unknown forwarded scheme is http (got ' . var_export($r['url'], true) . ')');

// Cleanup
session_write_close();
$rm = static function (string $dir) use (&$rm): void {
    foreach (scandir($dir) ?: [] as $f) {
        if ($f === '.' || $f === '..') {
            continue;
        }
        $p = $dir . '/' . $f;
        is_dir($p) && !is_link($p) ? $rm($p) : unlink($p);
    }
    rmdir($dir);
};
if (is_dir($tmpRoot)) {
    $rm($tmpRoot);
}

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
