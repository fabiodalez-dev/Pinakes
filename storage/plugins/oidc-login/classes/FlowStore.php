<?php
declare(strict_types=1);

namespace App\Plugins\OidcLogin;

/**
 * The sign-ins this browser has started and not finished, kept in its session.
 *
 * The state sent to the provider is the only key to an entry, so an answer is
 * accepted only by the browser that asked, once, within TTL seconds. The entry
 * is removed before anything in the answer is looked at.
 */
final class FlowStore
{
    private const SESSION_KEY = 'oidc_flows';
    public const TTL = 600;
    /** Tabs a person may have open on the sign-in at the same time. */
    private const MAX_PENDING = 5;

    /**
     * @param array<string, mixed> $context what the callback needs back
     * @return array{state: string, nonce: string, verifier: string, challenge: string}
     */
    public static function open(array $context, ?int $now = null): array
    {
        $now ??= time();
        $state = IdTokenVerifier::base64UrlEncode(random_bytes(32));
        $nonce = IdTokenVerifier::base64UrlEncode(random_bytes(32));
        $verifier = IdTokenVerifier::base64UrlEncode(random_bytes(48));

        $flows = array_filter(self::all(), static fn (array $flow): bool => $flow['created'] > $now - self::TTL);
        $flows[hash('sha256', $state)] = ['nonce' => $nonce, 'verifier' => $verifier, 'created' => $now, 'context' => $context];
        $_SESSION[self::SESSION_KEY] = array_slice($flows, -self::MAX_PENDING, null, true);

        return [
            'state' => $state,
            'nonce' => $nonce,
            'verifier' => $verifier,
            'challenge' => IdTokenVerifier::base64UrlEncode(hash('sha256', $verifier, true)),
        ];
    }

    /** @return array{nonce: string, verifier: string, created: int, context: array<string, mixed>} */
    public static function take(mixed $state, ?int $now = null): array
    {
        $flows = self::all();
        $key = is_string($state) ? hash('sha256', $state) : '';
        $flow = $flows[$key] ?? null;
        unset($_SESSION[self::SESSION_KEY][$key]);
        if ($flow === null) {
            throw new OidcException(OidcException::STATE, 'unknown or already used state');
        }
        if ($flow['created'] <= ($now ?? time()) - self::TTL) {
            throw new OidcException(OidcException::STATE, 'the sign-in took too long');
        }
        return $flow;
    }

    public static function clear(): void
    {
        unset($_SESSION[self::SESSION_KEY]);
    }

    /** @return array<string, array{nonce: string, verifier: string, created: int, context: array<string, mixed>}> */
    private static function all(): array
    {
        $flows = $_SESSION[self::SESSION_KEY] ?? [];
        return is_array($flows) ? $flows : [];
    }
}
