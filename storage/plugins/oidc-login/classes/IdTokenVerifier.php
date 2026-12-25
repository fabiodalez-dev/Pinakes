<?php
declare(strict_types=1);

namespace App\Plugins\OidcLogin;

/**
 * Checks an ID token: signature against the provider's published keys, then
 * the claims (OpenID Connect Core 1.0, section 3.1.3.7).
 *
 * The algorithm comes from the token header but only as an index into ALGS, a
 * list of asymmetric algorithms: "none" and the HMAC family are not in it, so
 * a public key can never be used as a shared secret. The key type must match
 * the algorithm. Keys come from the JWKS only: "jwk", "jku" and "x5u" in the
 * header are never read.
 */
final class IdTokenVerifier
{
    /** @var array<string, array{kty: string, digest: int, crv?: string, coord?: int}> */
    private const ALGS = [
        'RS256' => ['kty' => 'RSA', 'digest' => OPENSSL_ALGO_SHA256],
        'RS384' => ['kty' => 'RSA', 'digest' => OPENSSL_ALGO_SHA384],
        'RS512' => ['kty' => 'RSA', 'digest' => OPENSSL_ALGO_SHA512],
        'ES256' => ['kty' => 'EC', 'digest' => OPENSSL_ALGO_SHA256, 'crv' => 'P-256', 'coord' => 32],
        'ES384' => ['kty' => 'EC', 'digest' => OPENSSL_ALGO_SHA384, 'crv' => 'P-384', 'coord' => 48],
    ];

    /** SubjectPublicKeyInfo up to the uncompressed point, per curve. */
    private const EC_PREFIX = [
        'P-256' => '3059301306072a8648ce3d020106082a8648ce3d030107034200',
        'P-384' => '3076301006072a8648ce3d020106052b81040022036200',
    ];

    /** Tolerated difference between the two clocks, in seconds. */
    public const LEEWAY = 120;
    /** A token of the code flow is used at once: an older one is not ours. */
    private const MAX_AGE = 600;
    private const MAX_TOKEN_BYTES = 131072;
    private const MIN_RSA_BITS = 2048;

    /** @return list<string> */
    public static function supportedAlgorithms(): array
    {
        return array_keys(self::ALGS);
    }

    /**
     * @param callable(bool $refresh): array<int, mixed> $keys the provider's
     *        keys; called with true once, when the key the token names is not
     *        among the cached ones (the provider rotated them)
     * @return array<string, mixed> the claims
     */
    public static function verify(
        string $jwt,
        callable $keys,
        string $issuer,
        string $clientId,
        string $nonce,
        ?int $now = null
    ): array {
        [$header, $claims, $signature, $signed] = self::parse($jwt);

        $alg = $header['alg'] ?? null;
        if (!is_string($alg) || !isset(self::ALGS[$alg])) {
            throw self::refuse('algorithm not allowed: ' . (is_string($alg) ? substr($alg, 0, 20) : 'missing'));
        }
        if (array_key_exists('crit', $header)) {
            throw self::refuse('unknown critical header');
        }
        $kid = $header['kid'] ?? null;
        if ($kid !== null && !is_string($kid)) {
            throw self::refuse('malformed kid');
        }

        $jwk = self::selectKey($keys(false), $alg, $kid) ?? self::selectKey($keys(true), $alg, $kid);
        if ($jwk === null) {
            throw self::refuse('no usable key for this token');
        }
        if (!self::signatureIsValid($signed, $signature, $alg, $jwk)) {
            throw self::refuse('signature does not match');
        }

        self::checkClaims($claims, $issuer, $clientId, $nonce, $now ?? time());
        // The access token is used for the userinfo request: remember how to
        // tie it to this token.
        $claims['_alg'] = $alg;
        return $claims;
    }

    /** at_hash (section 3.1.3.6), checked whenever the provider sends it. */
    public static function accessTokenMatches(array $claims, string $accessToken): bool
    {
        if (!array_key_exists('at_hash', $claims)) {
            return true;
        }
        $alg = (string) ($claims['_alg'] ?? '');
        if (!is_string($claims['at_hash']) || !isset(self::ALGS[$alg])) {
            return false;
        }
        $hash = hash('sha' . substr($alg, 2), $accessToken, true);
        return hash_equals(self::base64UrlEncode(substr($hash, 0, intdiv(strlen($hash), 2))), $claims['at_hash']);
    }

    public static function base64UrlEncode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(mixed $value): ?string
    {
        if (!is_string($value) || $value === '' || preg_match('/^[A-Za-z0-9_-]+$/', $value) !== 1) {
            return null;
        }
        $decoded = base64_decode(strtr($value, '-_', '+/'), true);
        return $decoded === false ? null : $decoded;
    }

    /** @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: string, 3: string} */
    private static function parse(string $jwt): array
    {
        $parts = strlen($jwt) <= self::MAX_TOKEN_BYTES ? explode('.', $jwt) : [];
        if (count($parts) !== 3) {
            throw self::refuse('not a signed JWT');
        }
        $header = json_decode((string) self::base64UrlDecode($parts[0]), true, 16);
        $claims = json_decode((string) self::base64UrlDecode($parts[1]), true, 32);
        $signature = self::base64UrlDecode($parts[2]);
        if (!is_array($header) || !is_array($claims) || $signature === null) {
            throw self::refuse('not a signed JWT');
        }
        return [$header, $claims, $signature, $parts[0] . '.' . $parts[1]];
    }

    /**
     * The one key this token can have been signed with, or null. Without a
     * kid the choice must be unambiguous.
     *
     * @param array<int, mixed> $keys
     * @return array<string, mixed>|null
     */
    private static function selectKey(array $keys, string $alg, ?string $kid): ?array
    {
        $spec = self::ALGS[$alg];
        $found = [];
        foreach ($keys as $key) {
            if (!is_array($key)
                || ($key['kty'] ?? null) !== $spec['kty']
                || (isset($spec['crv']) && ($key['crv'] ?? null) !== $spec['crv'])
                || (isset($key['use']) && $key['use'] !== 'sig')
                || (isset($key['alg']) && $key['alg'] !== $alg)
                || (isset($key['key_ops']) && !(is_array($key['key_ops']) && in_array('verify', $key['key_ops'], true)))
                || ($kid !== null && ($key['kid'] ?? null) !== $kid)) {
                continue;
            }
            $found[] = $key;
        }
        return count($found) === 1 ? $found[0] : null;
    }

    /** @param array<string, mixed> $jwk */
    private static function signatureIsValid(string $signed, string $signature, string $alg, array $jwk): bool
    {
        $spec = self::ALGS[$alg];
        $pem = $spec['kty'] === 'RSA' ? self::rsaPem($jwk) : self::ecPem($jwk, $spec['crv'], $spec['coord']);
        $key = $pem !== null ? openssl_pkey_get_public($pem) : false;
        $details = $key !== false ? openssl_pkey_get_details($key) : false;
        if ($key === false || $details === false) {
            throw self::refuse('the provider key cannot be read');
        }
        if ($spec['kty'] === 'RSA') {
            if ($details['type'] !== OPENSSL_KEYTYPE_RSA || $details['bits'] < self::MIN_RSA_BITS) {
                throw self::refuse('the provider key is too short');
            }
        } else {
            $coord = $spec['coord'];
            if ($details['type'] !== OPENSSL_KEYTYPE_EC || strlen($signature) !== 2 * $coord) {
                return false;
            }
            // JWS carries R and S side by side; OpenSSL wants them in ASN.1.
            $signature = self::der("\x30", self::derInteger(substr($signature, 0, $coord)) . self::derInteger(substr($signature, $coord)));
        }
        return openssl_verify($signed, $signature, $key, $spec['digest']) === 1;
    }

    /** @param array<string, mixed> $jwk */
    private static function rsaPem(array $jwk): ?string
    {
        $n = self::base64UrlDecode($jwk['n'] ?? null);
        $e = self::base64UrlDecode($jwk['e'] ?? null);
        if ($n === null || $e === null) {
            return null;
        }
        $rsa = self::der("\x30", self::derInteger($n) . self::derInteger($e));
        $algorithm = hex2bin('300d06092a864886f70d0101010500');
        return self::pem(self::der("\x30", $algorithm . self::der("\x03", "\0" . $rsa)));
    }

    /** @param array<string, mixed> $jwk */
    private static function ecPem(array $jwk, string $curve, int $coord): ?string
    {
        $x = self::base64UrlDecode($jwk['x'] ?? null);
        $y = self::base64UrlDecode($jwk['y'] ?? null);
        if (!isset(self::EC_PREFIX[$curve]) || $x === null || $y === null || strlen($x) !== $coord || strlen($y) !== $coord) {
            return null;
        }
        return self::pem(hex2bin(self::EC_PREFIX[$curve]) . "\x04" . $x . $y);
    }

    private static function pem(string $der): string
    {
        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    private static function derInteger(string $bytes): string
    {
        $bytes = ltrim($bytes, "\0");
        if ($bytes === '' || (ord($bytes[0]) & 0x80) !== 0) {
            $bytes = "\0" . $bytes;
        }
        return self::der("\x02", $bytes);
    }

    private static function der(string $tag, string $content): string
    {
        $length = strlen($content);
        if ($length < 0x80) {
            return $tag . chr($length) . $content;
        }
        $encoded = ltrim(pack('N', $length), "\0");
        return $tag . chr(0x80 | strlen($encoded)) . $encoded . $content;
    }

    /** @param array<string, mixed> $claims */
    private static function checkClaims(array $claims, string $issuer, string $clientId, string $nonce, int $now): void
    {
        if ($issuer === '' || ($claims['iss'] ?? null) !== $issuer) {
            throw self::refuse('another issuer');
        }
        $audience = $claims['aud'] ?? null;
        $audience = is_string($audience) ? [$audience] : $audience;
        if ($clientId === '' || !is_array($audience) || !in_array($clientId, $audience, true)) {
            throw self::refuse('issued for another application');
        }
        if (array_key_exists('azp', $claims) ? $claims['azp'] !== $clientId : count($audience) > 1) {
            throw self::refuse('issued to another application');
        }
        if ($nonce === '' || !is_string($claims['nonce'] ?? null) || !hash_equals($nonce, $claims['nonce'])) {
            throw self::refuse('nonce does not match');
        }
        $exp = self::timestamp($claims, 'exp');
        $iat = self::timestamp($claims, 'iat');
        if ($exp === null || $exp <= $now - self::LEEWAY) {
            throw self::refuse('expired');
        }
        if ($iat === null || $iat > $now + self::LEEWAY || $iat < $now - self::MAX_AGE) {
            throw self::refuse('issued at an unlikely time (check the clocks of the two servers)');
        }
        if (array_key_exists('nbf', $claims)) {
            $nbf = self::timestamp($claims, 'nbf');
            if ($nbf === null || $nbf > $now + self::LEEWAY) {
                throw self::refuse('not valid yet');
            }
        }
        $subject = $claims['sub'] ?? null;
        if (!is_string($subject) || preg_match('/^[\x20-\x7E]{1,255}$/D', $subject) !== 1) {
            throw self::refuse('missing or malformed subject');
        }
    }

    /** @param array<string, mixed> $claims */
    private static function timestamp(array $claims, string $name): ?int
    {
        $value = $claims[$name] ?? null;
        return is_int($value) || (is_float($value) && $value > 0 && $value < 1e12) ? (int) $value : null;
    }

    private static function refuse(string $detail): OidcException
    {
        return new OidcException(OidcException::TOKEN, 'ID token refused: ' . $detail);
    }
}
