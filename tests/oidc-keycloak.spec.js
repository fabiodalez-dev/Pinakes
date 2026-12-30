// @ts-check
/**
 * Sign in through a real Keycloak (issue #98). tests/oidc-login.spec.js covers
 * every branch with a made-up provider; this one checks that a product people
 * run agrees with us on discovery, PKCE, client authentication, claims, roles
 * read from userinfo, key rotation and sign-out.
 *
 * Needs OIDC_KEYCLOAK_URL and a Keycloak bootstrap administrator. The realm is
 * created and deleted here. CI starts the container in ci-deep-regression.yml.
 */
const { test, expect } = require('@playwright/test');
const { execFileSync } = require('node:child_process');
const crypto = require('node:crypto');
const { dbQuery, ensurePluginActive } = require('./helpers/plugin-activation');

const BASE = process.env.E2E_BASE_URL || process.env.APP_URL || 'http://localhost:8081';
const KEYCLOAK = (process.env.OIDC_KEYCLOAK_URL || '').replace(/\/$/, '');
const ADMIN_EMAIL = process.env.E2E_ADMIN_EMAIL || '';
const ADMIN_PASS = process.env.E2E_ADMIN_PASS || '';
const RUN = crypto.randomBytes(4).toString('hex');
const REALM = `pinakes-${RUN}`;
const SECRET = `s3cret+/${RUN}`;
const PASS = `Reader-${RUN}-A1`;
const reader = `kc-reader-${RUN}@example.test`;
const newcomer = `kc-new-${RUN}@example.test`;

test.skip(!KEYCLOAK, 'OIDC_KEYCLOAK_URL is not set: no Keycloak to talk to');
test.describe.configure({ mode: 'serial' });

/** @type {import('@playwright/test').BrowserContext} */
let adminContext;
/** @type {import('@playwright/test').Page} */
let admin;
let pluginId = 0;
let wasActive = false;

const userField = (email, field) => dbQuery(`SELECT ${field} FROM utenti WHERE email='${email}'`);

/** Keycloak's admin API; answers the parsed body, or null when there is none. */
async function keycloak(method, path, body) {
  const login = await fetch(`${KEYCLOAK}/realms/master/protocol/openid-connect/token`, {
    method: 'POST',
    body: new URLSearchParams({
      grant_type: 'password', client_id: 'admin-cli',
      username: process.env.KC_BOOTSTRAP_ADMIN_USERNAME || 'admin', password: process.env.KC_BOOTSTRAP_ADMIN_PASSWORD || 'admin',
    }),
  });
  expect(login.status, 'Keycloak administrator sign-in').toBe(200);
  const { access_token: token } = await login.json();
  const answer = await fetch(`${KEYCLOAK}/admin/realms${path}`, {
    method,
    headers: { Authorization: `Bearer ${token}`, 'Content-Type': 'application/json' },
    body: body === undefined ? undefined : JSON.stringify(body),
  });
  const text = await answer.text();
  expect(answer.ok, `${method} ${path}: ${answer.status} ${text}`).toBe(true);
  return text === '' ? null : JSON.parse(text);
}

const person = async (username) => (await keycloak('GET', `/${REALM}/users?exact=true&username=${username}`))[0];

async function setStaffRole(username, on) {
  const { id } = await person(username);
  const role = await keycloak('GET', `/${REALM}/roles/library-staff`);
  await keycloak(on ? 'POST' : 'DELETE', `/${REALM}/users/${id}/role-mappings/realm`, [role]);
}

async function passwordLogin(page, email, password) {
  await page.goto(`${BASE}/login`);
  await page.fill('#email', email);
  await page.fill('#password', password);
  await Promise.all([page.waitForURL((url) => !url.pathname.endsWith('/login') && !url.pathname.endsWith('/accedi')), page.locator('form button[type="submit"]').first().click()]);
}

/** Fill Keycloak's own sign-in page and come back to Pinakes. */
async function atKeycloak(page, username) {
  await page.waitForURL((url) => url.href.startsWith(`${KEYCLOAK}/realms/${REALM}/`));
  await page.locator('#username').fill(username);
  await page.locator('#password').fill(PASS);
  await page.locator('#kc-login').click();
  await page.waitForURL((url) => url.origin === new URL(BASE).origin && !url.pathname.startsWith('/auth/'));
}

async function externalLogin(page, username) {
  await page.context().clearCookies();
  await page.goto(`${BASE}/login`);
  await page.getByTestId('oidc-login').click();
  await atKeycloak(page, username);
}

async function signedIn(page) {
  return (await page.request.get(`${BASE}/api/profile/sessions`, { maxRedirects: 0 })).status() === 200;
}

async function configure(change = {}, submit = 'save_settings') {
  await admin.goto(`${BASE}/admin/plugins/${pluginId}/settings`);
  const values = {
    issuer: `${KEYCLOAK}/realms/${REALM}`, client_id: 'pinakes', client_secret: SECRET, groups_claim: 'realm_access.roles',
    groups_standard: '', groups_premium: '', groups_staff: 'library-staff', groups_admin: '',
    link_by_email: false, create_users: true, provider_logout: true, allow_admin: false,
    ...change,
  };
  for (const [name, value] of Object.entries(values)) {
    const field = admin.locator(`#${name}`);
    if (typeof value === 'boolean') await field.setChecked(value);
    else await field.fill(value);
  }
  await admin.locator('#on_group_loss').selectOption('revert');
  await admin.locator(`button[name="${submit}"]`).click();
  await admin.waitForLoadState('domcontentloaded');
}

test.beforeAll(async ({ browser }) => {
  const user = (username, email, emailVerified, firstName) => ({
    username, email, emailVerified, firstName, lastName: 'Keycloak', enabled: true,
    credentials: [{ type: 'password', value: PASS, temporary: false }],
  });
  await keycloak('POST', '', {
    realm: REALM, enabled: true, sslRequired: 'none',
    roles: { realm: [{ name: 'library-staff' }] },
    users: [user('olga', reader, true, 'Olga'), user('nova', newcomer, false, 'Nova')],
    clients: [{
      clientId: 'pinakes', secret: SECRET, publicClient: false, standardFlowEnabled: true, directAccessGrantsEnabled: false,
      redirectUris: [`${BASE}/auth/oidc/callback`],
      attributes: { 'pkce.code.challenge.method': 'S256', 'post.logout.redirect.uris': `${BASE}/login` },
      // What the plugin's README asks for: realm roles are in neither answer by default.
      protocolMappers: [{
        name: 'realm roles in userinfo', protocol: 'openid-connect', protocolMapper: 'oidc-usermodel-realm-role-mapper',
        config: { 'claim.name': 'realm_access.roles', 'jsonType.label': 'String', multivalued: 'true', 'userinfo.token.claim': 'true', 'id.token.claim': 'false', 'access.token.claim': 'false' },
      }],
    }],
  });
  const hash = execFileSync('php', ['-r', 'echo password_hash($argv[1], PASSWORD_DEFAULT);', PASS], { encoding: 'utf-8' });
  dbQuery(`INSERT INTO utenti (codice_tessera, nome, cognome, telefono, indirizzo, email, password, tipo_utente, stato, email_verificata)
           VALUES ('KC${RUN}', 'Olga', 'Reader', '000', 'Street 1', '${reader}', '${hash}', 'standard', 'attivo', 1)`);
  wasActive = dbQuery("SELECT is_active FROM plugins WHERE name='oidc-login'") === '1';
  adminContext = await browser.newContext();
  admin = await adminContext.newPage();
  await passwordLogin(admin, ADMIN_EMAIL, ADMIN_PASS);
  pluginId = await ensurePluginActive(admin, 'oidc-login', { base: BASE, smokePath: '/auth/oidc/start' });
});

test.afterAll(async () => {
  dbQuery(`DELETE FROM utenti WHERE email IN ('${reader}', '${newcomer}')`);
  if (pluginId > 0) {
    if (!wasActive) {
      const token = await admin.locator('meta[name="csrf-token"]').getAttribute('content');
      await admin.request.post(`${BASE}/admin/plugins/${pluginId}/deactivate`, { headers: { 'X-CSRF-Token': token || '' } });
    }
    dbQuery(`DELETE FROM plugin_settings WHERE plugin_id=${pluginId}`);
  }
  await adminContext?.close();
  await keycloak('DELETE', `/${REALM}`);
});

test('"Save and test" reads the discovery document and the keys of Keycloak', async () => {
  await configure({}, 'test_connection');
  await expect(admin.getByRole('status')).toBeVisible();
  await expect(admin.getByRole('alert')).toHaveCount(0);
});

test('the owner links the account, then signs in with Keycloak alone', async ({ page }) => {
  await passwordLogin(page, reader, PASS);
  await page.goto(`${BASE}/profile`);
  const card = page.locator('#oidc-login');
  await card.locator('#oidc-current-password').fill(PASS);
  await card.locator('button[type="submit"]').click();
  await atKeycloak(page, 'olga');
  await expect(card.getByRole('alert')).toHaveClass(/alert-success/);
  const { id } = await person('olga');
  expect(dbQuery(`SELECT CONCAT(subject, ' ', issuer) FROM oidc_identities i JOIN utenti u ON u.id = i.user_id WHERE u.email='${reader}'`)).toBe(`${id} ${KEYCLOAK}/realms/${REALM}`);

  await externalLogin(page, 'olga');
  expect(await signedIn(page)).toBe(true);
});

test('a realm role read from userinfo makes staff, and its loss takes it back', async ({ page }) => {
  await setStaffRole('olga', true);
  await externalLogin(page, 'olga');
  expect(userField(reader, 'tipo_utente')).toBe('staff');
  await setStaffRole('olga', false);
  await externalLogin(page, 'olga');
  expect(userField(reader, 'tipo_utente')).toBe('standard');
});

test('a new account needs the address verified by Keycloak', async ({ page }) => {
  await externalLogin(page, 'nova');
  expect(page.url()).toContain('error=oidc_email_unverified');
  expect(userField(newcomer, 'COUNT(*)')).toBe('0');
  const nova = await person('nova');
  await keycloak('PUT', `/${REALM}/users/${nova.id}`, { ...nova, emailVerified: true });
  await externalLogin(page, 'nova');
  expect(userField(newcomer, "CONCAT(nome, ' ', cognome, ' ', tipo_utente)")).toBe('Nova Keycloak standard');
});

test('keys rotated at Keycloak: the next sign-in reads the new ones', async ({ page }) => {
  const { id } = await keycloak('GET', `/${REALM}`);
  await keycloak('POST', `/${REALM}/components`, {
    name: 'rotated', providerId: 'rsa-generated', providerType: 'org.keycloak.keys.KeyProvider', parentId: id,
    config: { priority: ['500'], enabled: ['true'], active: ['true'], algorithm: ['RS256'], keySize: ['2048'] },
  });
  await externalLogin(page, 'olga');
  expect(await signedIn(page)).toBe(true);
});

test('sign-out ends the Keycloak session too, and comes back to the login page', async ({ page }) => {
  await externalLogin(page, 'olga');
  await page.goto(`${BASE}/profile`);
  await page.evaluate(() => /** @type {HTMLFormElement} */ (document.querySelector('form[action$="logout"], form[action*="logout"], form[action*="esci"]')).requestSubmit());
  await expect(page.getByTestId('oidc-login')).toBeVisible();
  expect(await signedIn(page)).toBe(false);
  await page.getByTestId('oidc-login').click();
  await expect(page.locator('#kc-login')).toBeVisible(); // asks for the password again
});
