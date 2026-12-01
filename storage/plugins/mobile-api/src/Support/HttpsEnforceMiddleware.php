<?php

declare(strict_types=1);

namespace App\Plugins\MobileApi\Support;

use App\Plugins\MobileApi\Support\ProxyTrust;
use App\Plugins\MobileApi\Support\ResponseEnvelope;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;
use Slim\Psr7\Response as SlimResponse;

/**
 * Enforce HTTPS on the whole /api/v1 group.
 *
 * Spec: "HTTPS enforced; reject `http` except `localhost`/loopback (dev)."
 * The /health endpoint itself still works over http on loopback so the app can
 * complete onboarding in dev; it advertises the https status in its own payload.
 *
 * Detection order (proxy-aware): X-Forwarded-Proto, then the PSR-7 URI scheme,
 * then HTTPS server var. The dev exemption is decided from the actual TCP peer
 * (REMOTE_ADDR), NOT the Host header — a remote attacker setting `Host: localhost`
 * must not be able to bypass HTTPS and send a bearer token over cleartext.
 *
 * The exemption covers a DIRECT loopback client only (curl, an emulator, the
 * E2E suites talking to Apache on 127.0.0.1). Behind a reverse proxy on the
 * same host every peer is 127.0.0.1 too, so a loopback request that carries
 * forwarding headers is treated as forwarded: it passes only when the proxy
 * declares the client protocol as https (X-Forwarded-Proto or RFC 7239
 * Forwarded proto=). A loopback peer is a local process by definition, so its
 * header is read without requiring it in trusted_proxies — that is what keeps
 * existing same-host TLS proxies working, while an explicit `http`, or a
 * forwarded request with no protocol at all, now gets the 426.
 *
 * Known residuals (deployment requirements, not checks this class can make):
 *  1. A same-host proxy that adds no forwarding header at all is
 *     indistinguishable from a local client and still passes.
 *  2. On a loopback peer the declared protocol is trusted as written, so the
 *     same-host proxy MUST set (overwrite) X-Forwarded-Proto itself — e.g.
 *     nginx `proxy_set_header X-Forwarded-Proto $scheme;` or Apache
 *     `RequestHeader set X-Forwarded-Proto "https"` on the TLS vhost.
 *     X-Forwarded-Proto is read first and Forwarded proto= only when it is
 *     absent, so a proxy that sets only Forwarded must also strip (unset) the
 *     client's X-Forwarded-Proto.
 *     A proxy that passes the client's header through, or appends to it (the
 *     FIRST entry decides), lets a plain-http client claim https. ProxyTrust is
 *     deliberately not required here: a loopback peer is a local process, and
 *     requiring trusted_proxies would break existing same-host TLS proxies on
 *     upgrade.
 */
final class HttpsEnforceMiddleware implements MiddlewareInterface
{
    public function process(Request $request, RequestHandler $handler): ResponseInterface
    {
        if ($this->isLoopback($request)) {
            // A direct local client (no forwarding evidence) keeps the dev
            // exemption. A request forwarded by a local proxy must have been
            // https on the client side, as declared by that proxy, which must
            // overwrite the protocol header (see the class docblock, residual 2).
            if (!$this->isForwarded($request) || $this->forwardedProto($request) === 'https') {
                return $handler->handle($request);
            }
        } elseif ($this->isSecure($request)) {
            return $handler->handle($request);
        }

        $response = new SlimResponse();

        return ResponseEnvelope::error(
            $response,
            'https_required',
            __('Questa API richiede una connessione HTTPS.'),
            426
        );
    }

    private function isSecure(Request $request): bool
    {
        // Only honour X-Forwarded-Proto from a configured trusted proxy
        // (TRUSTED_PROXIES). Otherwise a remote client could send plain HTTP with
        // `X-Forwarded-Proto: https` and bypass HTTPS enforcement entirely,
        // leaking the bearer token over cleartext.
        if (ProxyTrust::isTrustedProxy($request)) {
            $forwarded = $request->getHeaderLine('X-Forwarded-Proto');
            if ($forwarded !== '') {
                // May be a comma-separated list when chained proxies are involved.
                $first = strtolower(trim(explode(',', $forwarded)[0]));
                if ($first === 'https') {
                    return true;
                }
                if ($first === 'http') {
                    return false;
                }
            }
        }

        $scheme = strtolower($request->getUri()->getScheme());
        if ($scheme === 'https') {
            return true;
        }
        if ($scheme === 'http') {
            return false;
        }

        $server = $request->getServerParams();
        $https  = strtolower((string) ($server['HTTPS'] ?? ''));

        return $https !== '' && $https !== 'off';
    }

    /**
     * Whether the request carries any header a reverse proxy adds when it
     * forwards a client request.
     */
    private function isForwarded(Request $request): bool
    {
        foreach (['X-Forwarded-For', 'X-Forwarded-Proto', 'X-Forwarded-Host', 'X-Real-IP', 'Forwarded'] as $header) {
            if (trim($request->getHeaderLine($header)) !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * The client protocol declared by the nearest proxy: the first entry of
     * X-Forwarded-Proto, else the proto= of the first RFC 7239 Forwarded
     * element; null when neither says.
     *
     * The Forwarded header is split on commas and semicolons only outside
     * quoted-strings (backslash escapes honoured), so `ext="x,y";proto=https`
     * keeps its proto and `ext="x;proto=https";proto=http` reads http. The
     * proto value may be a token or a quoted-string. A malformed first element
     * (unterminated quoted-string, proto repeated, empty or not a scheme)
     * yields null.
     */
    private function forwardedProto(Request $request): ?string
    {
        $xfp = $request->getHeaderLine('X-Forwarded-Proto');
        if (trim($xfp) !== '') {
            $first = strtolower(trim(explode(',', $xfp)[0]));
            return $first !== '' ? $first : null;
        }

        $forwarded = $request->getHeaderLine('Forwarded');
        if (trim($forwarded) === '') {
            return null;
        }

        $pairs = $this->firstForwardedPairs($forwarded);
        if ($pairs === null) {
            return null;
        }

        $proto = null;
        foreach ($pairs as $pair) {
            $eq = strpos($pair, '=');
            if ($eq === false) {
                continue;
            }
            if (strtolower(trim(substr($pair, 0, $eq))) !== 'proto') {
                continue;
            }
            if ($proto !== null) {
                // RFC 7239 section 4: a parameter MUST NOT occur more than once per element.
                return null;
            }
            $value = trim(substr($pair, $eq + 1));
            if (str_starts_with($value, '"')) {
                if (preg_match('/^"((?:[^"\\\\]|\\\\.)*)"$/s', $value, $m) !== 1) {
                    return null;
                }
                $value = (string) preg_replace('/\\\\(.)/s', '$1', $m[1]);
            }
            if (preg_match('/^[A-Za-z][A-Za-z0-9+.\-]*$/', $value) !== 1) {
                return null;
            }
            $proto = strtolower($value);
        }

        return $proto;
    }

    /**
     * The raw name=value pairs of the first element of an RFC 7239 Forwarded
     * header. Commas end the element and semicolons end a pair only outside
     * quoted-strings; inside one a backslash takes the next byte literally.
     * Null when the first element ends inside an unterminated quoted-string.
     *
     * @return list<string>|null
     */
    private function firstForwardedPairs(string $header): ?array
    {
        $pairs = [];
        $buffer = '';
        $inQuotes = false;
        $escaped = false;
        $length = strlen($header);

        for ($i = 0; $i < $length; $i++) {
            $char = $header[$i];
            if ($inQuotes) {
                $buffer .= $char;
                if ($escaped) {
                    $escaped = false;
                } elseif ($char === '\\') {
                    $escaped = true;
                } elseif ($char === '"') {
                    $inQuotes = false;
                }
                continue;
            }
            if ($char === '"') {
                $inQuotes = true;
                $buffer .= $char;
            } elseif ($char === ';') {
                $pairs[] = $buffer;
                $buffer = '';
            } elseif ($char === ',') {
                $pairs[] = $buffer;
                return $pairs;
            } else {
                $buffer .= $char;
            }
        }

        if ($inQuotes || $escaped) {
            return null;
        }
        $pairs[] = $buffer;

        return $pairs;
    }

    private function isLoopback(Request $request): bool
    {
        // Decide the dev exemption from the genuine TCP peer (REMOTE_ADDR), never
        // the client-controllable Host header: otherwise `Host: localhost` from a
        // remote client would bypass HTTPS and leak the bearer token in cleartext.
        $server = $request->getServerParams();
        $remote = strtolower(trim((string) ($server['REMOTE_ADDR'] ?? '')));
        if ($remote === '') {
            return false;
        }

        if ($remote === '::1' || $remote === '[::1]') {
            return true;
        }

        // 127.0.0.0/8
        return preg_match('/^127\.\d{1,3}\.\d{1,3}\.\d{1,3}$/', $remote) === 1;
    }
}
