<?php
declare(strict_types=1);

/**
 * OpenID Connect sign-in (issue #98): everything that is decided without a
 * database. ID token checks, single use of the state, addresses that may be
 * contacted, discovery, claims from userinfo, group mapping.
 *
 * The provider is made up: keys are generated here, answers are canned.
 */

require dirname(__DIR__) . '/vendor/autoload.php';
require dirname(__DIR__) . '/storage/plugins/oidc-login/wrapper.php';

use App\Plugins\OidcLogin\FlowStore;
use App\Plugins\OidcLogin\GroupRoles;
use App\Plugins\OidcLogin\IdTokenVerifier;
use App\Plugins\OidcLogin\OidcException;
use App\Plugins\OidcLogin\ProviderClient;
use App\Plugins\OidcLogin\UrlPolicy;

$passed = 0;
$failed = 0;
$check = static function (bool $ok, string $label, string $detail = '') use (&$passed, &$failed): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $label . ($ok || $detail === '' ? '' : "  [{$detail}]") . "\n";
    $ok ? $passed++ : $failed++;
};
/** The refusal must be the expected one, for the expected cause. */
$refused = static function (callable $work, string $reason, string $because, string $label) use ($check): void {
    try {
        $work();
        $check(false, $label, 'accepted');
    } catch (OidcException $e) {
        $check($e->reason === $reason && str_contains($e->getMessage(), $because), $label, $e->reason . ': ' . $e->getMessage());
    }
};

const ISSUER = 'https://idp.example/realm';
const CLIENT = 'pinakes';
const NONCE = 'nonce-of-this-sign-in';
const NOW = 1800000000;

$b64 = IdTokenVerifier::base64UrlEncode(...);
$rsa = static fn (int $bits = 2048): OpenSSLAsymmetricKey => openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => $bits]);
$ec = static fn (string $curve): OpenSSLAsymmetricKey => openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => $curve]);
$jwk = static function (OpenSSLAsymmetricKey $key, string $kid, array $extra = []) use ($b64): array {
    $d = openssl_pkey_get_details($key);
    if ($d['type'] === OPENSSL_KEYTYPE_RSA) {
        return $extra + ['kty' => 'RSA', 'kid' => $kid, 'use' => 'sig', 'n' => $b64($d['rsa']['n']), 'e' => $b64($d['rsa']['e'])];
    }
    $size = $d['ec']['curve_name'] === 'prime256v1' ? 32 : 48;
    return $extra + ['kty' => 'EC', 'kid' => $kid, 'use' => 'sig', 'crv' => $size === 32 ? 'P-256' : 'P-384',
        'x' => $b64(str_pad($d['ec']['x'], $size, "\0", STR_PAD_LEFT)), 'y' => $b64(str_pad($d['ec']['y'], $size, "\0", STR_PAD_LEFT))];
};
/** ASN.1 ECDSA signature to the R||S form of JWS. */
$rawSignature = static function (string $der, int $size): string {
    $at = ord($der[1]) === 0x81 ? 3 : 2;
    $out = '';
    for ($i = 0; $i < 2; $i++) {
        $length = ord($der[$at + 1]);
        $out .= str_pad(ltrim(substr($der, $at + 2, $length), "\0"), $size, "\0", STR_PAD_LEFT);
        $at += 2 + $length;
    }
    return $out;
};
$sign = static function (array $claims, OpenSSLAsymmetricKey $key, array $header = []) use ($b64, $rawSignature): string {
    $header += ['alg' => 'RS256', 'kid' => 'k1', 'typ' => 'JWT'];
    $signed = $b64(json_encode($header)) . '.' . $b64(json_encode($claims));
    openssl_sign($signed, $signature, $key, 'sha' . substr($header['alg'], 2));
    if ($header['alg'][0] === 'E') {
        $signature = $rawSignature($signature, $header['alg'] === 'ES256' ? 32 : 48);
    }
    return $signed . '.' . $b64($signature);
};
$claims = static fn (array $change = []): array => array_filter(array_merge([
    'iss' => ISSUER, 'aud' => CLIENT, 'sub' => 'person-1', 'nonce' => NONCE, 'iat' => NOW - 5, 'exp' => NOW + 300,
], $change), static fn (mixed $v): bool => $v !== null);

$k1 = $rsa();
$k2 = $rsa();
$p256 = $ec('prime256v1');
$p384 = $ec('secp384r1');
$jwks = [$jwk($k1, 'k1'), $jwk($p256, 'e1'), $jwk($p384, 'e3')];
$verify = static fn (string $jwt, ?array $keys = null): array => IdTokenVerifier::verify($jwt, static fn (bool $refresh): array => $keys ?? $jwks, ISSUER, CLIENT, NONCE, NOW);

echo "A. Tokens that are accepted\n";
foreach (['RS256', 'RS384', 'RS512'] as $alg) {
    $check($verify($sign($claims(), $k1, ['alg' => $alg]))['sub'] === 'person-1', "{$alg} signature");
}
$ok = 0;
for ($i = 0; $i < 40; $i++) { // R and S lose a leading zero once in a while
    $ok += $verify($sign($claims(['jti' => (string) $i]), $p256, ['alg' => 'ES256', 'kid' => 'e1']))['sub'] === 'person-1' ? 1 : 0;
}
$check($ok === 40, 'ES256 signature, 40 different ones', (string) $ok);
$check($verify($sign($claims(), $p384, ['alg' => 'ES384', 'kid' => 'e3']))['sub'] === 'person-1', 'ES384 signature');
$check($verify($sign($claims(['aud' => [CLIENT]]), $k1))['sub'] === 'person-1', 'audience as a list of one');
$check($verify($sign($claims(['aud' => [CLIENT, 'other'], 'azp' => CLIENT]), $k1))['sub'] === 'person-1', 'several audiences, issued to this application');
$check($verify($sign($claims(['exp' => NOW - 60]), $k1))['sub'] === 'person-1', 'expired by less than the tolerance between clocks');
$noKid = $b64(json_encode(['alg' => 'RS256'])) . '.' . $b64(json_encode($claims()));
openssl_sign($noKid, $s, $k1, 'sha256');
$check($verify($noKid . '.' . $b64($s))['sub'] === 'person-1', 'no kid, one suitable key only');
$asked = [];
$rotated = IdTokenVerifier::verify($sign($claims(), $k2, ['kid' => 'k2']), static function (bool $refresh) use (&$asked, $jwks, $jwk, $k2): array {
    $asked[] = $refresh;
    return $refresh ? [$jwk($k2, 'k2')] : $jwks;
}, ISSUER, CLIENT, NONCE, NOW);
$check($rotated['sub'] === 'person-1' && $asked === [false, true], 'a key published since is fetched, once');

echo "B. Signature refused\n";
$T = OidcException::TOKEN;
$refused(fn () => $verify($sign($claims(), $k2)), $T, 'signature', 'signed with another key under the right kid');
$parts = explode('.', $sign($claims(), $k1));
$refused(fn () => $verify($parts[0] . '.' . $b64(json_encode($claims(['sub' => 'somebody-else']))) . '.' . $parts[2]), $T, 'signature', 'claims changed after signing');
$refused(fn () => $verify($sign($claims(), $k1, ['kid' => 'unknown'])), $T, 'no usable key', 'key that the provider does not publish');
$unsigned = $b64(json_encode(['alg' => 'none'])) . '.' . $b64(json_encode($claims())) . '.';
$refused(fn () => $verify($unsigned), $T, 'not a signed JWT', 'alg none, empty signature');
foreach (['none', 'None', 'NONE'] as $none) {
    $refused(fn () => $verify($b64(json_encode(['alg' => $none, 'kid' => 'k1'])) . '.' . $b64(json_encode($claims())) . '.' . $b64('x')), $T, 'algorithm not allowed', "alg {$none} with a filler signature");
}
$publicPem = openssl_pkey_get_details($k1)['key'];
foreach (['HS256' => 'sha256', 'HS384' => 'sha384', 'HS512' => 'sha512'] as $alg => $hash) {
    $head = $b64(json_encode(['alg' => $alg, 'kid' => 'k1'])) . '.' . $b64(json_encode($claims()));
    $refused(fn () => $verify($head . '.' . $b64(hash_hmac($hash, $head, $publicPem, true))), $T, 'algorithm not allowed', "{$alg} keyed with the public key (algorithm confusion)");
}
$refused(fn () => $verify($sign($claims(), $k1), [['alg' => 'ES256'] + $jwk($k1, 'k1')]), $T, 'no usable key', 'the key is published for another algorithm');
$refused(fn () => $verify($sign($claims(), $k1), [['use' => 'enc'] + $jwk($k1, 'k1')]), $T, 'no usable key', 'the key is published for encryption');
$esHead = $b64(json_encode(['alg' => 'ES256', 'kid' => 'k1'])) . '.' . $b64(json_encode($claims()));
$refused(fn () => $verify($esHead . '.' . $b64(str_repeat('a', 64))), $T, 'no usable key', 'ES256 named with the kid of an RSA key');
$refused(fn () => $verify($b64(json_encode(['alg' => 'ES256', 'kid' => 'e1'])) . '.' . $b64(json_encode($claims())) . '.' . $b64(str_repeat("\0", 64))), $T, 'signature', 'ES256 with R = S = 0');
$weak = $rsa(1024);
$refused(fn () => $verify($sign($claims(), $weak), [$jwk($weak, 'k1')]), $T, 'too short', 'RSA key of 1024 bits');
$refused(fn () => $verify($sign($claims(), $k2, ['kid' => 'k2', 'jwk' => $jwk($k2, 'k2'), 'jku' => 'https://evil.example/jwks'])), $T, 'no usable key', 'key brought by the token itself');
$refused(fn () => $verify($sign($claims(), $k1, ['crit' => ['exp']])), $T, 'critical', 'critical header');
$refused(fn () => $verify($sign($claims(), $k1), [$jwk($k1, 'k1'), $jwk($k2, 'k1')]), $T, 'no usable key', 'two keys under one kid');
foreach (['', 'a.b', 'a.b.c', '..', str_repeat('A', 200000) . '.e30.e30'] as $i => $junk) {
    $refused(fn () => $verify($junk), $T, 'not a signed JWT', "junk instead of a token ({$i})");
}

echo "C. Claims refused\n";
$bad = [
    ['wrong nonce', ['nonce' => 'nonce-of-another-sign-in'], 'nonce'],
    ['missing nonce', ['nonce' => null], 'nonce'],
    ['nonce that is not text', ['nonce' => true], 'nonce'],
    ['another audience', ['aud' => 'another-app'], 'another application'],
    ['missing audience', ['aud' => null], 'another application'],
    ['several audiences without azp', ['aud' => [CLIENT, 'other']], 'another application'],
    ['azp of another application', ['aud' => [CLIENT, 'other'], 'azp' => 'other'], 'another application'],
    ['azp of another application, single audience', ['azp' => 'other'], 'another application'],
    ['another issuer', ['iss' => 'https://idp.example/other'], 'another issuer'],
    ['issuer with a slash more', ['iss' => ISSUER . '/'], 'another issuer'],
    ['expired', ['exp' => NOW - 121], 'expired'],
    ['missing expiry', ['exp' => null], 'expired'],
    ['expiry as text', ['exp' => (string) (NOW + 300)], 'expired'],
    ['missing issue time', ['iat' => null], 'unlikely time'],
    ['issued in the future', ['iat' => NOW + 300], 'unlikely time'],
    ['issued long ago', ['iat' => NOW - 3600], 'unlikely time'],
    ['not valid yet', ['nbf' => NOW + 300], 'not valid yet'],
    ['missing subject', ['sub' => null], 'subject'],
    ['empty subject', ['sub' => ''], 'subject'],
    ['numeric subject', ['sub' => 42], 'subject'],
    ['subject too long', ['sub' => str_repeat('a', 256)], 'subject'],
    ['subject with a line break', ['sub' => "person-1\n"], 'subject'],
];
foreach ($bad as [$label, $change, $because]) {
    $refused(fn () => $verify($sign($claims($change), $k1)), $T, $because, $label);
}

echo "D. State: one browser, one use, ten minutes\n";
$_SESSION = [];
$S = OidcException::STATE;
$flow = FlowStore::open(['mode' => 'login'], NOW);
$check($flow['challenge'] === $b64(hash('sha256', $flow['verifier'], true)) && strlen($flow['verifier']) >= 43, 'PKCE challenge is the SHA-256 of a long verifier');
$check(!str_contains(serialize($_SESSION), $flow['state']), 'the session does not hold the state itself');
$taken = FlowStore::take($flow['state'], NOW + 1);
$check($taken['nonce'] === $flow['nonce'] && $taken['verifier'] === $flow['verifier'] && $taken['context'] === ['mode' => 'login'], 'the answer gets its own nonce, verifier and context');
$refused(fn () => FlowStore::take($flow['state'], NOW + 2), $S, 'already used', 'replayed state');
$refused(fn () => FlowStore::take('invented', NOW), $S, 'unknown', 'state never issued');
$refused(fn () => FlowStore::take(null, NOW), $S, 'unknown', 'missing state');
$refused(fn () => FlowStore::take([$flow['state']], NOW), $S, 'unknown', 'state sent as a list');
$late = FlowStore::open([], NOW);
$refused(fn () => FlowStore::take($late['state'], NOW + FlowStore::TTL), $S, 'too long', 'state older than ten minutes');
$refused(fn () => FlowStore::take($late['state'], NOW), $S, 'already used', 'an expired state is used up too');
$victim = FlowStore::open([], NOW);
$mine = $_SESSION;
$_SESSION = [];
$refused(fn () => FlowStore::take($victim['state'], NOW), $S, 'unknown', 'state of another browser');
$_SESSION = $mine;
$first = FlowStore::open([], NOW);
for ($i = 0; $i < 5; $i++) {
    $last = FlowStore::open([], NOW);
}
$refused(fn () => FlowStore::take($first['state'], NOW), $S, 'unknown', 'only the last five sign-ins stay open');
$check(FlowStore::take($last['state'], NOW)['nonce'] === $last['nonce'], 'the newest one works');

echo "E. Addresses\n";
$allowed = ['https://idp.example', 'https://idp.example:8443/realms/x', 'https://192.168.1.20/idp', 'https://keycloak/realms/x'];
foreach ($allowed as $url) {
    $check(UrlPolicy::allows($url, false), "allowed: {$url}");
}
$never = ['http://idp.example', 'ftp://idp.example', '//idp.example', 'idp.example', '', null, ['https://idp.example'],
    'https://user:pass@idp.example', 'https://idp.example/#x', "https://idp.example/\r\nX: y", 'https://idp.example\\@evil.example',
    'https://169.254.169.254/latest', 'https://[fe80::1]/', 'https://[::ffff:169.254.169.254]/', 'https://2130706433/', 'https://127.1/',
    'https://0x7f.0.0.1/', 'https://idp.example/' . str_repeat('a', 2100), 'javascript:alert(1)'];
foreach ($never as $url) {
    $check(!UrlPolicy::allows($url, false) && !UrlPolicy::allows($url, true), 'refused: ' . substr(json_encode($url), 0, 60));
}
foreach (['http://localhost:8293', 'http://127.0.0.1:8293', 'https://localhost', 'https://[::1]/', 'https://[::ffff:127.0.0.1]/', 'https://sub.localhost/', 'https://localhost./'] as $url) {
    $check(!UrlPolicy::allows($url, false) && UrlPolicy::allows($url, true), "only when the application is local: {$url}");
}

echo "F. The provider's answers\n";
$P = OidcException::PROVIDER;
$document = ['issuer' => ISSUER, 'authorization_endpoint' => ISSUER . '/auth', 'token_endpoint' => ISSUER . '/token', 'jwks_uri' => ISSUER . '/jwks', 'userinfo_endpoint' => ISSUER . '/me', 'end_session_endpoint' => ISSUER . '/bye'];
$sent = [];
$provider = static function (array $answers, string $issuer = ISSUER, string $secret = 's3cret/+:') use (&$sent, $document, $jwks): ProviderClient {
    $sent = [];
    $answers += [ISSUER . '/.well-known/openid-configuration' => $document, ISSUER . '/jwks' => ['keys' => $jwks]];
    return new ProviderClient($issuer, CLIENT, $secret, false, static function (string $method, string $url, array $headers, ?array $form) use (&$sent, $answers): array {
        $sent[] = compact('method', 'url', 'headers', 'form');
        $answer = $answers[$url] ?? null;
        return is_array($answer) && isset($answer['status'])
            ? $answer
            : ['ok' => $answer !== null, 'status' => $answer !== null ? 200 : 0, 'body' => (string) json_encode($answer)];
    }, false);
};
$wellKnown = ISSUER . '/.well-known/openid-configuration';
$check($provider([])->discovery()['token_endpoint'] === ISSUER . '/token', 'discovery document read');
$check($provider([], ISSUER . '/')->discovery()['issuer'] === ISSUER, 'a slash too many in the settings is forgiven');
$check(ProviderClient::issuerFromInput(' ' . $wellKnown . ' ') === ISSUER, 'the address of the document itself may be pasted');
$refused(fn () => $provider([$wellKnown => ['issuer' => 'https://evil.example'] + $document])->discovery(), $P, 'another issuer', 'document of another issuer');
$refused(fn () => $provider([$wellKnown => ['token_endpoint' => 'http://idp.example/token'] + $document])->discovery(), $P, 'token_endpoint', 'token endpoint without https');
$refused(fn () => $provider([$wellKnown => ['jwks_uri' => 'https://localhost/jwks'] + $document])->discovery(), $P, 'jwks_uri', 'keys on the local host of a public application');
$refused(fn () => $provider([$wellKnown => ['ok' => true, 'status' => 302, 'body' => json_encode($document)]])->discovery(), $P, 'HTTP 302', 'redirect instead of an answer');
$refused(fn () => $provider([$wellKnown => ['ok' => true, 'status' => 200, 'body' => json_encode($document + ['x' => str_repeat('a', 300000)])]])->discovery(), $P, 'nothing usable', 'answer too large');
$refused(fn () => $provider([$wellKnown => ['ok' => true, 'status' => 200, 'body' => '<html>']])->discovery(), $P, 'JSON', 'answer that is not JSON');
$refused(fn () => $provider([ISSUER . '/jwks' => ['x' => 1]])->keys(), $P, 'key set', 'key set without keys');
$client = $provider([ISSUER . '/token' => ['id_token' => 'x', 'access_token' => 'y']]);
$client->exchange('the-code', 'the-verifier', 'https://library.example/auth/oidc/callback');
$request = end($sent);
$check($request['form']['code_verifier'] === 'the-verifier' && !isset($request['form']['client_secret']) && $request['headers']['Authorization'] === 'Basic ' . base64_encode('pinakes:s3cret%2F%2B%3A'), 'secret sent as Basic, encoded; verifier sent');
$client = $provider([$wellKnown => $document + ['token_endpoint_auth_methods_supported' => ['client_secret_post']], ISSUER . '/token' => ['id_token' => 'x']]);
$client->exchange('c', 'v', 'r');
$check(end($sent)['form']['client_secret'] === 's3cret/+:' && !isset(end($sent)['headers']['Authorization']), 'secret in the form when the provider wants it there');
$client = $provider([ISSUER . '/token' => ['id_token' => 'x']], ISSUER, '');
$client->exchange('c', 'v', 'r');
$check(end($sent)['form']['client_id'] === CLIENT && !isset(end($sent)['headers']['Authorization']), 'public client: PKCE alone');
$refused(fn () => $provider([ISSUER . '/token' => ['access_token' => 'y']])->exchange('c', 'v', 'r'), $P, 'no ID token', 'token answer without an ID token');
parse_str((string) parse_url($provider([])->authorizationUrl(['state' => 'S', 'nonce' => 'N', 'challenge' => 'C'], 'https://library.example/cb', 'openid email'), PHP_URL_QUERY), $q);
$check($q === ['response_type' => 'code', 'client_id' => CLIENT, 'redirect_uri' => 'https://library.example/cb', 'scope' => 'openid email', 'state' => 'S', 'nonce' => 'N', 'code_challenge' => 'C', 'code_challenge_method' => 'S256'], 'authorization request');

echo "G. Claims completed by userinfo\n";
$tokens = static fn (array $change = []): array => ['id_token' => $sign($claims($change), $k1), 'access_token' => 'access'];
$me = static fn (array $info): array => [ISSUER . '/me' => $info];
$got = $provider($me(['sub' => 'person-1', 'email' => 'a@example.invalid', 'email_verified' => true, 'groups' => ['family']]))->claims($tokens(), NONCE, 'groups', NOW);
$check($got['email'] === 'a@example.invalid' && $got['email_verified'] === true && $got['groups'] === ['family'], 'address and groups taken from userinfo');
$got = $provider($me(['sub' => 'person-1', 'email' => 'boss@example.invalid', 'email_verified' => true]))->claims($tokens(['email' => 'a@example.invalid', 'email_verified' => false]), NONCE, 'groups', NOW);
$check($got['email'] === 'a@example.invalid' && $got['email_verified'] === false, 'the ID token wins over userinfo');
$got = $provider($me(['sub' => 'person-1', 'email' => 'other@example.invalid']))->claims($tokens(['email_verified' => true]), NONCE, '', NOW);
$check($got['email'] === 'other@example.invalid' && $got['email_verified'] === false, '"verified" of one answer never covers the address of the other');
$refused(fn () => $provider($me(['sub' => 'person-2', 'email' => 'x@example.invalid']))->claims($tokens(), NONCE, '', NOW), $T, 'another person', 'userinfo about somebody else');
$refused(fn () => $provider([])->claims($tokens(), NONCE, 'groups', NOW), $P, 'nothing usable', 'userinfo that fails is not read as "no groups"');
$refused(fn () => $provider($me(['sub' => 'person-1']))->claims($tokens(['at_hash' => 'wrong']), NONCE, '', NOW), $T, 'access token', 'access token of another ID token');
$atHash = $b64(substr(hash('sha256', 'access', true), 0, 16));
$check($provider($me(['sub' => 'person-1', 'email' => 'a@example.invalid', 'email_verified' => true]))->claims($tokens(['at_hash' => $atHash]), NONCE, '', NOW)['email_verified'] === true, 'at_hash that matches');

$got = $provider($me(['sub' => 'person-1', 'realm_access' => ['roles' => ['librarians']]]))->claims($tokens(['email' => 'a@example.invalid', 'email_verified' => true, 'realm_access' => ['other' => 'kept']]), NONCE, 'realm_access.roles', NOW);
$check(GroupRoles::fromClaims($got, 'realm_access.roles') === ['librarians'] && $got['realm_access'] === ['other' => 'kept'], 'nested groups of userinfo are not hidden by the same root in the ID token');
$got = $provider($me(['sub' => 'person-1', 'realm_access' => ['roles' => ['bosses']]]))->claims($tokens(['realm_access' => ['roles' => ['family']]]), NONCE, 'realm_access.roles', NOW);
$check(GroupRoles::fromClaims($got, 'realm_access.roles') === ['family'], 'nor do they replace those of the ID token');

echo "H. Groups\n";
$check(GroupRoles::fromClaims(['groups' => ['a', 1, '', 'b']], 'groups') === ['a', 'b'], 'list of names');
$check(GroupRoles::fromClaims(['groups' => ['displayName' => 'librarians']], 'groups') === [], 'object properties cannot grant group roles');
$check(GroupRoles::fromClaims(['groups' => 'a'], 'groups') === ['a'], 'a single name');
$check(GroupRoles::fromClaims(['realm_access' => ['roles' => ['x']]], 'realm_access.roles') === ['x'], 'nested claim');
$check(GroupRoles::fromClaims([], 'groups') === null && GroupRoles::fromClaims(['groups' => []], 'groups') === [], 'absent is not the same as empty');
$map = ['premium' => ['family'], 'staff' => ['residents'], 'admin' => ['bosses']];
// current, granted, own, groups, admin switch, revert => role, granted, own
$cases = [
    ['listed group raises', ['standard', null, null], ['family'], false, true, ['premium', 'premium', 'standard']],
    ['groups not listed do nothing', ['standard', null, null], ['others', 'Family'], false, true, ['standard', null, null]],
    ['the highest type wins', ['standard', null, null], ['family', 'residents'], false, true, ['staff', 'staff', 'standard']],
    ['admin needs its switch', ['standard', null, null], ['bosses'], false, true, ['standard', null, null]],
    ['admin with its switch', ['standard', null, null], ['bosses'], true, true, ['admin', 'admin', 'standard']],
    ['a type set by hand is not lowered', ['staff', null, null], ['family'], false, true, ['staff', null, null]],
    ['an administrator set by hand is not lowered', ['admin', null, null], [], true, true, ['admin', null, null]],
    ['group gone, setting "revert"', ['staff', 'staff', 'standard'], [], false, true, ['standard', null, null]],
    ['group gone, another one is left', ['staff', 'staff', 'standard'], ['family'], false, true, ['premium', 'premium', 'standard']],
    ['group gone, the librarian had made them premium', ['staff', 'staff', 'premium'], [], false, true, ['premium', null, null]],
    ['the same, with a group for that very type: theirs, not the group\'s', ['staff', 'staff', 'premium'], ['family'], false, true, ['premium', null, null]],
    ['staff made administrator by a group goes back to staff', ['admin', 'admin', 'staff'], ['family'], true, true, ['staff', null, null]],
    ['raised twice: the first type is the one remembered', ['premium', 'premium', 'standard'], ['residents'], false, true, ['staff', 'staff', 'standard']],
    ['group gone, setting "keep"', ['staff', 'staff', 'standard'], [], false, false, ['staff', 'staff', 'standard']],
    ['switch for admin turned off later', ['admin', 'admin', 'standard'], ['bosses'], false, true, ['standard', null, null]],
    ['type changed by hand since: the grant is forgotten', ['premium', 'staff', 'standard'], [], false, true, ['premium', null, null]],
];
foreach ($cases as [$label, [$current, $granted, $own], $groups, $allowAdmin, $revert, $expected]) {
    $check(array_values(GroupRoles::decide($current, $granted, $own, $groups, $map, $allowAdmin, $revert)) === $expected, $label);
}

$pending = FlowStore::open([], NOW);
FlowStore::clear();
$refused(fn () => FlowStore::take($pending['state'], NOW), $S, 'unknown', 'clearing sign-in invalidates outstanding tabs');
$check(IdTokenVerifier::supportedAlgorithms() === ['RS256', 'RS384', 'RS512', 'ES256', 'ES384'], 'provider negotiation lists the supported algorithms');
$logout = $provider([])->endSessionUrl('https://library.invalid/login', 'hint');
parse_str((string) parse_url((string) $logout, PHP_URL_QUERY), $logoutQuery);
$check(str_starts_with((string) $logout, ISSUER . '/bye?') && ($logoutQuery['id_token_hint'] ?? '') === 'hint'
    && $logoutQuery['post_logout_redirect_uri'] === 'https://library.invalid/login', 'sign-out returns to the library');
$check(!str_contains((string) $provider([])->endSessionUrl('https://library.invalid/login', str_repeat('x', 4097)), 'id_token_hint'), 'long token omitted from sign-out URL');
echo "\nPassed: {$passed}  Failed: {$failed}\n";
exit($failed === 0 ? 0 : 1);
