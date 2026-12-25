// @ts-check
'use strict';

/**
 * A made-up OpenID Connect provider for tests/oidc-login.spec.js, in the spec's
 * own process: discovery, keys, authorization page, token exchange (checks the
 * client secret, the redirect URI and the PKCE verifier; a code works once),
 * userinfo and sign-out.
 *
 * `provider.person` is who signs in next; `provider.tamper(claims, header)` may
 * spoil the ID token, `provider.signWith` picks the key.
 */
const http = require('node:http');
const crypto = require('node:crypto');

const b64 = (value) => Buffer.from(value).toString('base64url');

/** @param {{port: number, clientId: string, clientSecret: string}} options */
async function startProvider({ port, clientId, clientSecret }) {
  const issuer = `http://127.0.0.1:${port}/realm`;
  const good = crypto.generateKeyPairSync('rsa', { modulusLength: 2048 });
  const rogue = crypto.generateKeyPairSync('rsa', { modulusLength: 2048 });
  /** @type {Map<string, URLSearchParams>} */
  const codes = new Map();
  const provider = {
    issuer,
    person: /** @type {Record<string, unknown>} */ ({}),
    tamper: /** @type {((claims: any, header: any) => void) | null} */ (null),
    signWith: /** @type {'good'|'rogue'|'none'|'hmac'} */ ('good'),
    down: false,
    /** @type {URLSearchParams|null} */ lastAuthorization: null,
    /** @type {URLSearchParams|null} */ lastSignOut: null,
    reset() { this.tamper = null; this.signWith = 'good'; this.down = false; this.lastSignOut = null; },
    /** @returns {Promise<void>} */
    stop: () => new Promise((resolve) => { server.closeAllConnections(); server.close(() => resolve()); }),
  };

  function idToken(request) {
    const now = Math.floor(Date.now() / 1000);
    const claims = { iss: issuer, aud: clientId, iat: now, exp: now + 300, nonce: request.get('nonce'), sub: provider.person.sub };
    const header = { alg: 'RS256', kid: 'k1', typ: 'JWT' };
    if (provider.tamper) provider.tamper(claims, header);
    if (provider.signWith === 'none') header.alg = 'none';
    if (provider.signWith === 'hmac') header.alg = 'HS256';
    const signed = `${b64(JSON.stringify(header))}.${b64(JSON.stringify(claims))}`;
    if (provider.signWith === 'none') return `${signed}.`;
    if (provider.signWith === 'hmac') {
      return `${signed}.${crypto.createHmac('sha256', good.publicKey.export({ type: 'spki', format: 'pem' })).update(signed).digest('base64url')}`;
    }
    const key = provider.signWith === 'rogue' ? rogue : good;
    return `${signed}.${crypto.sign('sha256', Buffer.from(signed), key.privateKey).toString('base64url')}`;
  }

  const server = http.createServer(async (req, res) => {
    const url = new URL(req.url || '/', issuer);
    const json = (status, body) => { res.writeHead(status, { 'Content-Type': 'application/json' }); res.end(JSON.stringify(body)); };
    const html = (body) => { res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' }); res.end(`<!DOCTYPE html><title>Made-up provider</title>${body}`); };
    let raw = '';
    for await (const chunk of req) raw += chunk;
    if (provider.down) return json(503, {});

    switch (url.pathname) {
      case '/realm/.well-known/openid-configuration':
        return json(200, {
          issuer,
          authorization_endpoint: `${issuer}/authorize`,
          token_endpoint: `${issuer}/token`,
          jwks_uri: `${issuer}/jwks`,
          userinfo_endpoint: `${issuer}/userinfo`,
          end_session_endpoint: `${issuer}/sign-out`,
          id_token_signing_alg_values_supported: ['RS256'],
        });
      case '/realm/jwks':
        return json(200, { keys: [{ ...good.publicKey.export({ format: 'jwk' }), kid: 'k1', use: 'sig', alg: 'RS256' }] });
      case '/realm/authorize': {
        provider.lastAuthorization = url.searchParams;
        const back = new URL(url.searchParams.get('redirect_uri') || '');
        const code = crypto.randomBytes(16).toString('hex');
        codes.set(code, url.searchParams);
        const state = url.searchParams.get('state') || '';
        const link = (id, text, extra) => {
          const target = new URL(back);
          for (const [k, v] of Object.entries({ ...extra, state })) target.searchParams.set(k, v);
          return `<p><a id="${id}" href="${target.href.replaceAll('&', '&amp;')}">${text}</a></p>`;
        };
        return html(link('approve', 'Approve', { code }) + link('deny', 'Deny', { error: 'access_denied' }));
      }
      case '/realm/token': {
        const form = new URLSearchParams(raw);
        const request = codes.get(form.get('code') || '');
        codes.delete(form.get('code') || '');
        const basic = `Basic ${Buffer.from(`${encodeURIComponent(clientId)}:${encodeURIComponent(clientSecret)}`).toString('base64')}`;
        const challenge = crypto.createHash('sha256').update(form.get('code_verifier') || '').digest('base64url');
        if (req.headers.authorization !== basic) return json(401, { error: 'invalid_client' });
        if (!request || request.get('redirect_uri') !== form.get('redirect_uri') || request.get('code_challenge_method') !== 'S256' || request.get('code_challenge') !== challenge) {
          return json(400, { error: 'invalid_grant' });
        }
        return json(200, { token_type: 'Bearer', access_token: 'made-up-access-token', id_token: idToken(request) });
      }
      case '/realm/userinfo':
        return req.headers.authorization === 'Bearer made-up-access-token' ? json(200, provider.person) : json(401, {});
      case '/realm/sign-out':
        provider.lastSignOut = url.searchParams;
        return html(`<p id="signed-out">Signed out</p><p><a id="back" href="${url.searchParams.get('post_logout_redirect_uri')}">Back</a></p>`);
      default:
        return json(404, {});
    }
  });
  await new Promise((resolve, reject) => { server.once('error', reject); server.listen(port, '127.0.0.1', () => resolve(undefined)); });
  return provider;
}

module.exports = { startProvider };
