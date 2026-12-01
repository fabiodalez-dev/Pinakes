<?php
declare(strict_types=1);

/**
 * HttpsEnforceMiddleware: the loopback (dev) exemption covers a DIRECT local
 * client only, never a request forwarded by a reverse proxy on the same host.
 *
 * Behind a same-host proxy every TCP peer is 127.0.0.1, so a pure
 * "REMOTE_ADDR is loopback" exemption let plain-http API traffic (bearer
 * tokens in cleartext) through, even when the proxy itself said the client
 * used http. What the client sees is asserted: 200 with the handler reached,
 * or 426 https_required with the handler never reached.
 *
 *   1. Direct loopback client, plain http, no forwarding header: allowed.
 *   2. Loopback + X-Forwarded-Proto: http: 426, also when 127.0.0.1 is trusted.
 *   3. Loopback + X-Forwarded-Proto: https, nothing trusted: allowed (existing
 *      same-host TLS proxy installs keep working after the upgrade).
 *   4. Loopback, forwarded (X-Forwarded-For / X-Real-IP / X-Forwarded-Host)
 *      with no protocol: 426.
 *   5. RFC 7239 Forwarded proto=https allowed, proto=http 426.
 *   6. Chained X-Forwarded-Proto: the first entry decides.
 *   7. Non-loopback peers behave as before (spoofed header refused, trusted
 *      proxy honoured, Host: localhost is no bypass).
 *
 * No database: the trusted-proxy setting cache is pre-filled with '' and the
 * trust list is driven through $_ENV['TRUSTED_PROXIES'].
 *
 * Run: php tests/mobile-api-https-enforce.unit.php
 */

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
require_once $root . '/storage/plugins/mobile-api/src/Support/ProxyTrust.php';
require_once $root . '/storage/plugins/mobile-api/src/Support/ResponseEnvelope.php';
require_once $root . '/storage/plugins/mobile-api/src/Support/HttpsEnforceMiddleware.php';

use App\Plugins\MobileApi\Support\HttpsEnforceMiddleware;
use App\Plugins\MobileApi\Support\ProxyTrust;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

// Never reach a database for the admin setting: the cache holds '' (no
// trusted_proxies configured in the settings UI).
$cache = new ReflectionProperty(ProxyTrust::class, 'settingCache');
$cache->setValue(null, '');

$passed = 0;
$failed = 0;
$check = static function (bool $ok, string $label) use (&$passed, &$failed): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $label . PHP_EOL;
    $ok ? $passed++ : $failed++;
};

$handler = new class implements RequestHandlerInterface {
    public bool $reached = false;
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->reached = true;
        return new Response(200);
    }
};

/**
 * @param array<string, string> $headers
 * @return array{status: int, reached: bool, code: ?string}
 */
$run = static function (string $remote, array $headers = [], string $url = 'http://library.example/api/v1/health', ?string $trusted = null) use ($handler): array {
    if ($trusted === null) {
        unset($_ENV['TRUSTED_PROXIES']);
        putenv('TRUSTED_PROXIES');
    } else {
        $_ENV['TRUSTED_PROXIES'] = $trusted;
    }
    $request = (new ServerRequestFactory())->createServerRequest('GET', $url, ['REMOTE_ADDR' => $remote]);
    foreach ($headers as $name => $value) {
        $request = $request->withHeader($name, $value);
    }
    $handler->reached = false;
    $response = (new HttpsEnforceMiddleware())->process($request, $handler);
    $response->getBody()->rewind();
    $body = json_decode((string) $response->getBody(), true);
    unset($_ENV['TRUSTED_PROXIES']);
    return [
        'status' => $response->getStatusCode(),
        'reached' => $handler->reached,
        'code' => is_array($body) ? ($body['error']['code'] ?? null) : null,
    ];
};
$allowed = static fn (array $r): bool => $r['status'] === 200 && $r['reached'];
$refused = static fn (array $r): bool => $r['status'] === 426 && !$r['reached'] && $r['code'] === 'https_required';

echo "1. Direct loopback client\n";
$check($allowed($run('127.0.0.1')), '127.0.0.1 over plain http, no forwarding header: allowed (dev exemption)');
$check($allowed($run('::1')), '::1 over plain http, no forwarding header: allowed');

echo "2. Same-host proxy says http\n";
$check($refused($run('127.0.0.1', ['X-Forwarded-Proto' => 'http'])), 'loopback + X-Forwarded-Proto: http is refused (426)');
$check($refused($run('127.0.0.1', ['X-Forwarded-Proto' => 'http'], 'http://library.example/api/v1/health', '127.0.0.1')), 'also when 127.0.0.1 is a trusted proxy');

echo "3. Same-host proxy says https\n";
$check($allowed($run('127.0.0.1', ['X-Forwarded-Proto' => 'https', 'X-Forwarded-For' => '203.0.113.9'])), 'loopback + X-Forwarded-Proto: https with no trusted_proxies: allowed');

echo "4. Forwarded without any protocol\n";
$check($refused($run('127.0.0.1', ['X-Forwarded-For' => '203.0.113.9'])), 'X-Forwarded-For only: refused');
$check($refused($run('127.0.0.1', ['X-Real-IP' => '203.0.113.9'])), 'X-Real-IP only: refused');
$check($refused($run('::1', ['X-Forwarded-Host' => 'library.example'])), 'X-Forwarded-Host only (::1): refused');

echo "5. RFC 7239 Forwarded\n";
$check($allowed($run('127.0.0.1', ['Forwarded' => 'for=203.0.113.9;proto=https'])), 'Forwarded proto=https: allowed');
$check($allowed($run('127.0.0.1', ['Forwarded' => 'for="[2001:db8::1]";Proto="HTTPS";host=library.example'])), 'quoted, mixed-case Proto="HTTPS": allowed');
$check($refused($run('127.0.0.1', ['Forwarded' => 'for=203.0.113.9;proto=http'])), 'Forwarded proto=http: refused');
$check($refused($run('127.0.0.1', ['Forwarded' => 'for=203.0.113.9, for=198.51.100.1;proto=https'])), 'proto only on a later element does not count: refused');

echo "6. Chained X-Forwarded-Proto\n";
$check($allowed($run('127.0.0.1', ['X-Forwarded-Proto' => 'https, http'])), "'https, http': allowed (first entry decides)");
$check($refused($run('127.0.0.1', ['X-Forwarded-Proto' => 'http, https'])), "'http, https': refused");

echo "7. Non-loopback peers (unchanged)\n";
$check($refused($run('203.0.113.5')), 'remote peer over plain http: refused');
$check($allowed($run('203.0.113.5', [], 'https://library.example/api/v1/health')), 'remote peer over https: allowed');
$check($refused($run('203.0.113.5', ['X-Forwarded-Proto' => 'https'])), 'untrusted remote peer spoofing X-Forwarded-Proto: https: refused');
$check($allowed($run('203.0.113.5', ['X-Forwarded-Proto' => 'https'], 'http://library.example/api/v1/health', '203.0.113.5')), 'trusted remote proxy with X-Forwarded-Proto: https: allowed');
$check($refused($run('203.0.113.5', ['Host' => 'localhost'], 'http://localhost/api/v1/health')), 'Host: localhost from a remote peer over http: refused');

echo PHP_EOL . ($failed === 0 ? "ALL {$passed} PASS" : "{$failed} FAIL, {$passed} PASS") . PHP_EOL;
exit($failed === 0 ? 0 : 1);
