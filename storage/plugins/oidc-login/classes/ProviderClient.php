<?php
declare(strict_types=1);

namespace App\Plugins\OidcLogin;

use App\Support\HttpClient;
use App\Support\QueryCache;

/**
 * The requests to the provider: discovery document, keys, token exchange,
 * userinfo. Nothing it answers is trusted beyond what is checked here and in
 * IdTokenVerifier; no redirect is followed; size and time are bounded.
 */
final class ProviderClient
{
    private const MAX_BYTES = 262144;
    private const TIMEOUT = 8;
    private const CONNECT_TIMEOUT = 4;
    private const CACHE_TTL = 600;

    /** @var callable(string, string, array<string, string>, ?array<string, string>): array{ok: bool, status: int, body: string} */
    private $transport;

    /**
     * @param string $issuer as the administrator wrote it, see issuerFromInput()
     * @param (callable(string, string, array<string, string>, ?array<string, string>): array{ok: bool, status: int, body: string})|null $transport
     *        method, address, headers, form fields. Injectable for the tests,
     *        which also turns the cache off.
     */
    public function __construct(
        private readonly string $issuer,
        private readonly string $clientId,
        private readonly string $clientSecret,
        private readonly bool $appIsLocal,
        ?callable $transport = null,
        private readonly bool $useCache = true
    ) {
        $this->transport = $transport ?? self::send(...);
    }

    /** People paste the address of the discovery document: keep the issuer. */
    public static function issuerFromInput(string $value): string
    {
        $value = trim($value);
        $suffix = '/.well-known/openid-configuration';
        return str_ends_with($value, $suffix) ? substr($value, 0, -strlen($suffix)) : $value;
    }

    /**
     * The discovery document, checked. Its "issuer" must be the configured
     * one (a final slash aside, which is easily mistyped) and is the exact
     * value tokens and account links are compared with.
     *
     * @return array<string, mixed>
     */
    public function discovery(bool $refresh = false): array
    {
        $document = $this->cachedJson('discovery', rtrim($this->issuer, '/') . '/.well-known/openid-configuration', $refresh);
        $issuer = $document['issuer'] ?? null;
        if (!is_string($issuer) || strlen($issuer) > 255 || rtrim($issuer, '/') !== rtrim($this->issuer, '/')) {
            throw self::fail('the discovery document names another issuer');
        }
        foreach (['authorization_endpoint', 'token_endpoint', 'jwks_uri'] as $endpoint) {
            if (!UrlPolicy::allows($document[$endpoint] ?? null, $this->appIsLocal)) {
                throw self::fail('the discovery document has no usable ' . $endpoint);
            }
        }
        foreach (['userinfo_endpoint', 'end_session_endpoint'] as $endpoint) {
            if (!UrlPolicy::allows($document[$endpoint] ?? null, $this->appIsLocal)) {
                unset($document[$endpoint]);
            }
        }
        return $document;
    }

    /** @return array<int, mixed> */
    public function keys(bool $refresh = false): array
    {
        $document = $this->cachedJson('jwks', (string) $this->discovery()['jwks_uri'], $refresh);
        if (!is_array($document['keys'] ?? null)) {
            throw self::fail('the key set cannot be read');
        }
        return array_values($document['keys']);
    }

    /** @param array{state: string, nonce: string, challenge: string} $flow */
    public function authorizationUrl(array $flow, string $redirectUri, string $scopes): string
    {
        return self::withQuery((string) $this->discovery()['authorization_endpoint'], [
            'response_type' => 'code',
            'client_id' => $this->clientId,
            'redirect_uri' => $redirectUri,
            'scope' => $scopes,
            'state' => $flow['state'],
            'nonce' => $flow['nonce'],
            'code_challenge' => $flow['challenge'],
            'code_challenge_method' => 'S256',
        ]);
    }

    /**
     * Exchange the code.
     *
     * @return array{id_token: string, access_token: string}
     */
    public function exchange(string $code, string $verifier, string $redirectUri): array
    {
        $discovery = $this->discovery();
        $form = [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $redirectUri,
            'code_verifier' => $verifier,
        ];
        $headers = ['Accept' => 'application/json'];
        $methods = $discovery['token_endpoint_auth_methods_supported'] ?? ['client_secret_basic'];
        $methods = is_array($methods) ? $methods : [];
        if ($this->clientSecret === '') {
            $form['client_id'] = $this->clientId; // public client: PKCE alone
        } elseif (in_array('client_secret_basic', $methods, true)) {
            $headers['Authorization'] = 'Basic ' . base64_encode(urlencode($this->clientId) . ':' . urlencode($this->clientSecret));
        } elseif (in_array('client_secret_post', $methods, true)) {
            $form['client_id'] = $this->clientId;
            $form['client_secret'] = $this->clientSecret;
        } else {
            throw self::fail('the provider accepts neither client_secret_basic nor client_secret_post');
        }
        $tokens = $this->json('POST', (string) $discovery['token_endpoint'], $headers, $form);
        if (!is_string($tokens['id_token'] ?? null)) {
            throw self::fail('the token answer has no ID token');
        }
        $accessToken = $tokens['access_token'] ?? '';
        return ['id_token' => $tokens['id_token'], 'access_token' => is_string($accessToken) ? $accessToken : ''];
    }

    /**
     * The verified claims, completed from the userinfo endpoint when one of
     * $needed is missing from the ID token (many providers put groups and
     * e-mail only there).
     *
     * The address and the flag that vouches for it are taken together from the
     * same source: a "verified" from one answer never covers an address that
     * came from the other.
     *
     * @param array{id_token: string, access_token: string} $tokens
     * @param string $groupsClaim '' when groups are not used
     * @return array<string, mixed>
     */
    public function claims(array $tokens, string $nonce, string $groupsClaim, ?int $now = null): array
    {
        $discovery = $this->discovery();
        $claims = IdTokenVerifier::verify($tokens['id_token'], $this->keys(...), (string) $discovery['issuer'], $this->clientId, $nonce, $now);

        $emailMissing = !isset($claims['email'], $claims['email_verified']);
        $groupsMissing = $groupsClaim !== '' && GroupRoles::fromClaims($claims, $groupsClaim) === null;
        if ((!$emailMissing && !$groupsMissing) || !isset($discovery['userinfo_endpoint']) || $tokens['access_token'] === '') {
            return $claims;
        }
        if (!IdTokenVerifier::accessTokenMatches($claims, $tokens['access_token'])) {
            throw new OidcException(OidcException::TOKEN, 'the access token does not belong to the ID token');
        }
        if (preg_match('/^[\x21-\x7E]+$/D', $tokens['access_token']) !== 1) {
            throw self::fail('malformed access token');
        }
        // A failure here is an error, not "no groups": reading it as an empty
        // answer would take a type away because of a network fault.
        $info = $this->json('GET', (string) $discovery['userinfo_endpoint'], [
            'Accept' => 'application/json',
            'Authorization' => 'Bearer ' . $tokens['access_token'],
        ]);
        if (($info['sub'] ?? null) !== $claims['sub']) {
            throw new OidcException(OidcException::TOKEN, 'the userinfo answer is about another person');
        }
        if ($emailMissing && isset($info['email'])) {
            $claims['email'] = $info['email'];
            $claims['email_verified'] = $info['email_verified'] ?? false;
        }
        unset($info['email'], $info['email_verified']);
        if ($groupsMissing) {
            // Under its whole name: with "realm_access.roles" the ID token may
            // have a "realm_access" of its own, which would hide this one.
            $groups = GroupRoles::fromClaims($info, $groupsClaim);
            if ($groups !== null) {
                $claims[$groupsClaim] = $groups;
            }
        }
        return $claims + $info;
    }

    /** The provider's sign-out page, or null when it has none. */
    public function endSessionUrl(string $returnTo, string $idToken): ?string
    {
        $endpoint = $this->discovery()['end_session_endpoint'] ?? null;
        if (!is_string($endpoint)) {
            return null;
        }
        $query = ['client_id' => $this->clientId, 'post_logout_redirect_uri' => $returnTo];
        // A token with a long list of groups would not fit in an address.
        if ($idToken !== '' && strlen($idToken) <= 4096) {
            $query['id_token_hint'] = $idToken;
        }
        return self::withQuery($endpoint, $query);
    }

    /** @param array<string, string> $query */
    private static function withQuery(string $url, array $query): string
    {
        return $url . (str_contains($url, '?') ? '&' : '?') . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    /** @return array<string, mixed> */
    private function cachedJson(string $kind, string $url, bool $refresh): array
    {
        $key = 'oidc_login_' . $kind . '_' . hash('sha256', $url);
        $cached = $this->useCache && !$refresh ? QueryCache::get($key) : null;
        if (is_array($cached)) {
            return $cached;
        }
        $document = $this->json('GET', $url, ['Accept' => 'application/json']);
        if ($this->useCache) {
            QueryCache::set($key, $document, self::CACHE_TTL);
        }
        return $document;
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, string>|null $form
     * @return array<string, mixed>
     */
    private function json(string $method, string $url, array $headers, ?array $form = null): array
    {
        if (!UrlPolicy::allows($url, $this->appIsLocal)) {
            throw self::fail('address not allowed');
        }
        $answer = ($this->transport)($method, $url, $headers, $form);
        $where = $method . ' ' . strtok($url, '?');
        if (!$answer['ok'] || strlen($answer['body']) > self::MAX_BYTES) {
            throw self::fail($where . ' answered nothing usable');
        }
        if ($answer['status'] !== 200) {
            throw self::fail($where . ' answered HTTP ' . $answer['status']);
        }
        $decoded = json_decode($answer['body'], true, 32);
        if (!is_array($decoded)) {
            throw self::fail($where . ' did not answer with JSON');
        }
        return $decoded;
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, string>|null $form
     * @return array{ok: bool, status: int, body: string}
     */
    private static function send(string $method, string $url, array $headers, ?array $form): array
    {
        $options = [
            'timeout' => self::TIMEOUT,
            'connect_timeout' => self::CONNECT_TIMEOUT,
            'max_redirects' => 0,
            'max_bytes' => self::MAX_BYTES,
            'https_only' => str_starts_with(strtolower($url), 'https:'),
            'user_agent' => 'Pinakes OpenID Connect client',
        ];
        return $method === 'POST'
            ? HttpClient::post($url, $form ?? [], $headers, $options)
            : HttpClient::get($url, $headers, $options);
    }

    private static function fail(string $detail): OidcException
    {
        return new OidcException(OidcException::PROVIDER, $detail);
    }
}
