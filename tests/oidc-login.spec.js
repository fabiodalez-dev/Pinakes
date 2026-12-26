// @ts-check
/**
 * Sign in through an OpenID Connect provider (issue #98), the whole flow in a
 * browser against the made-up provider of tests/helpers/oidc-provider.js.
 *
 * Run: /tmp/run-e2e.sh tests/oidc-login.spec.js --config=tests/playwright.config.js --workers=1
 */
const { test, expect } = require('@playwright/test');
const { execFileSync } = require('node:child_process');
const crypto = require('node:crypto');
const { startProvider } = require('./helpers/oidc-provider');
const { dbQuery, ensurePluginActive } = require('./helpers/plugin-activation');
const { flushCache } = require('./helpers/flush-cache');

const BASE = process.env.E2E_BASE_URL || process.env.APP_URL || 'http://localhost:8081';
const ADMIN_EMAIL = process.env.E2E_ADMIN_EMAIL || '';
const ADMIN_PASS = process.env.E2E_ADMIN_PASS || '';
const PORT = Number(process.env.OIDC_PROVIDER_PORT || 8293);
const RUN = crypto.randomBytes(4).toString('hex');
const SECRET = `made-up+secret/${RUN}`;
const READER_PASS = `Reader-${RUN}-A1`;
const reader = `oidc-reader-${RUN}@example.test`;
const newcomer = `oidc-new-${RUN}@example.test`;

test.skip(!ADMIN_EMAIL || !ADMIN_PASS || !process.env.E2E_DB_USER || !process.env.E2E_DB_NAME, 'E2E credentials not configured');
test.describe.configure({ mode: 'serial' });

/** @type {Awaited<ReturnType<typeof startProvider>>} */
let provider;
/** @type {import('@playwright/test').BrowserContext} */
let adminContext;
/** @type {import('@playwright/test').Page} */
let admin;
let pluginId = 0;
let wasActive = false;
/** The settings the installation had: `(id, key, value, autoload)` rows, ready to be inserted again. */
let settingsBefore = '';

const userField = (email, field) => dbQuery(`SELECT ${field} FROM utenti WHERE email='${email}'`);
const button = (page) => page.getByTestId('oidc-login');
const alert = (page) => page.locator('.auth-alert--error');

async function passwordLogin(page, email, password) {
  await page.goto(`${BASE}/login`);
  await page.fill('#email', email);
  await page.fill('#password', password);
  await Promise.all([page.waitForURL((url) => !url.pathname.endsWith('/login') && !url.pathname.endsWith('/accedi')), page.locator('form button[type="submit"]').first().click()]);
}

/** From the login page to the provider and back. */
async function externalLogin(page, choice = '#approve', from = `${BASE}/login`) {
  await page.goto(from);
  await button(page).click();
  await page.locator(choice).click();
  await page.waitForURL((url) => url.origin === new URL(BASE).origin && !url.pathname.startsWith('/auth/'));
}

async function signedIn(page) {
  const response = await page.request.get(`${BASE}/api/profile/sessions`, { maxRedirects: 0 });
  return response.status() === 200;
}

/** Fill and save the plugin's settings page; unnamed switches are turned off. */
async function configure(change = {}, { submit = 'save_settings' } = {}) {
  await admin.goto(`${BASE}/admin/plugins/${pluginId}/settings`);
  const values = {
    issuer: provider.issuer, client_id: 'pinakes', client_secret: SECRET, groups_claim: 'groups',
    groups_standard: '', groups_premium: '', groups_staff: '', groups_admin: '',
    link_by_email: false, create_users: false, provider_logout: false, allow_admin: false, on_group_loss: 'revert',
    ...change,
  };
  for (const [name, value] of Object.entries(values)) {
    const field = admin.locator(`#${name}`);
    if (typeof value === 'boolean') await field.setChecked(value);
    else if (name === 'on_group_loss') await field.selectOption(value);
    else await field.fill(value);
  }
  await admin.locator(`button[name="${submit}"]`).click();
  await admin.waitForLoadState('domcontentloaded');
}

test.beforeAll(async ({ browser }) => {
  provider = await startProvider({ port: PORT, clientId: 'pinakes', clientSecret: SECRET });
  const hash = execFileSync('php', ['-r', 'echo password_hash($argv[1], PASSWORD_DEFAULT);', READER_PASS], { encoding: 'utf-8' });
  dbQuery(`INSERT INTO utenti (codice_tessera, nome, cognome, telefono, indirizzo, email, password, tipo_utente, stato, email_verificata)
           VALUES ('OI${RUN}', 'Olga', 'Reader', '000', 'Street 1', '${reader}', '${hash}', 'standard', 'attivo', 1)`);
  wasActive = dbQuery("SELECT is_active FROM plugins WHERE name='oidc-login'") === '1';
  settingsBefore = dbQuery(`SELECT CONCAT('(', s.plugin_id, ',', QUOTE(s.setting_key), ',', IF(s.setting_value IS NULL, 'NULL', CONCAT('CONVERT(0x', IF(s.setting_value = '', '00', HEX(s.setting_value)), ' USING utf8mb4)')), ',', s.autoload, ',NOW())')
    FROM plugin_settings s JOIN plugins p ON p.id=s.plugin_id WHERE p.name='oidc-login'`).split('\n').filter(Boolean).join(',').replaceAll('CONVERT(0x00 USING utf8mb4)', "''");
  adminContext = await browser.newContext();
  admin = await adminContext.newPage();
  await passwordLogin(admin, ADMIN_EMAIL, ADMIN_PASS);
});

test.afterAll(async () => {
  dbQuery(`DELETE FROM utenti WHERE email IN ('${reader}', '${newcomer}')`);
  if (pluginId > 0) {
    if (!wasActive) {
      await admin.goto(`${BASE}/admin/plugins`);
      const token = await admin.locator('meta[name="csrf-token"]').getAttribute('content');
      const response = await admin.request.post(`${BASE}/admin/plugins/${pluginId}/deactivate`, { headers: { 'X-CSRF-Token': token || '' } });
      expect((await response.json()).success).toBe(true);
    }
    dbQuery(`DELETE FROM plugin_settings WHERE plugin_id=${pluginId}`);
    if (settingsBefore) dbQuery(`INSERT INTO plugin_settings (plugin_id, setting_key, setting_value, autoload, created_at) VALUES ${settingsBefore}`);
  }
  await adminContext?.close();
  await provider?.stop();
});

test.beforeEach(() => {
  provider.reset();
  provider.person = { sub: `olga-${RUN}`, email: reader, email_verified: true, groups: [] };
});

test('off, or on without settings: the login page is the usual one', async ({ page }) => {
  if (!wasActive) {
    expect((await page.request.get(`${BASE}/auth/oidc/start`, { maxRedirects: 0 })).status()).toBe(404);
  }
  pluginId = await ensurePluginActive(admin, 'oidc-login', { base: BASE, smokePath: '/auth/oidc/start' });
  dbQuery(`DELETE FROM plugin_settings WHERE plugin_id=${pluginId}`);
  await page.goto(`${BASE}/login`);
  await expect(page.locator('#password')).toBeVisible();
  await expect(button(page)).toHaveCount(0);
});

test('settings: a wrong address is refused, the right one is tested, the secret is never shown', async () => {
  await configure({ issuer: 'http://idp.example/realm' });
  await expect(admin.getByRole('alert')).toBeVisible();
  await expect(admin.locator('#issuer')).toHaveValue('http://idp.example/realm');
  expect(dbQuery(`SELECT COUNT(*) FROM plugin_settings WHERE plugin_id=${pluginId}`)).toBe('0');

  await configure({}, { submit: 'test_connection' });
  await expect(admin.getByRole('status')).toBeVisible();
  await expect(admin.locator('#client_secret')).toHaveValue('');
  expect(await admin.content()).not.toContain(SECRET);
  expect(dbQuery(`SELECT setting_value FROM plugin_settings WHERE plugin_id=${pluginId} AND setting_key='client_secret'`)).not.toContain(SECRET);
  await admin.goto(`${BASE}/admin/plugins`);
  expect(await admin.content()).not.toContain(SECRET);

  // Another provider never receives the secret of this one.
  await configure({ issuer: `http://127.0.0.1:${PORT}/other`, client_secret: '' });
  await expect(admin.getByRole('alert')).toBeVisible();
  expect((await admin.request.get(`${BASE}/login`)).status()).toBe(200);
});

test('an identity nobody linked does not get in, although address and name match', async ({ page }) => {
  await externalLogin(page);
  await expect(alert(page)).toBeVisible();
  expect(page.url()).toContain('error=oidc_not_linked');
  expect(await signedIn(page)).toBe(false);
  const request = provider.lastAuthorization;
  expect(request?.get('response_type')).toBe('code');
  expect(request?.get('code_challenge_method')).toBe('S256');
  expect((request?.get('state') || '').length).toBeGreaterThan(40);
  expect((request?.get('nonce') || '').length).toBeGreaterThan(40);
});

test('the owner links the account from the profile, then signs in without password', async ({ page, context }) => {
  await passwordLogin(page, reader, READER_PASS);
  await page.goto(`${BASE}/profile`);
  const card = page.locator('#oidc-login');
  await card.locator('#oidc-current-password').fill('not-the-password');
  await card.locator('button[type="submit"]').click();
  await expect(card.getByRole('alert')).toHaveClass(/alert-error/);

  await card.locator('#oidc-current-password').fill(READER_PASS);
  await card.locator('button[type="submit"]').click();
  await page.locator('#approve').click();
  await expect(card.getByRole('alert')).toHaveClass(/alert-success/);
  expect(dbQuery(`SELECT linked_by FROM oidc_identities WHERE subject='olga-${RUN}'`)).toBe('owner');

  await context.clearCookies();
  await page.goto(`${BASE}/login?return_url=${encodeURIComponent('/profile')}`);
  const before = (await context.cookies()).find((c) => /sess/i.test(c.name))?.value;
  await button(page).click();
  await page.locator('#approve').click();
  await expect(page.locator('#oidc-login')).toBeVisible(); // the page asked for before signing in
  const cookies = await context.cookies(BASE);
  expect(cookies.find((c) => /sess/i.test(c.name))?.value).not.toBe(before);
  expect(cookies.filter((c) => /remember/i.test(c.name) && c.value !== '')).toHaveLength(0);
  expect(await signedIn(page)).toBe(true);
});

test('the answer of the provider works once, and only in the browser that asked', async ({ page, browser }) => {
  await page.goto(`${BASE}/login`);
  await button(page).click();
  const answer = (await page.locator('#approve').getAttribute('href')) || '';
  const thief = await browser.newContext();
  const stolen = await thief.request.get(answer, { maxRedirects: 0 });
  expect(stolen.headers().location).toContain('error=oidc_state');
  await thief.close();

  await page.goto(answer);
  expect(await signedIn(page)).toBe(true);
  const again = await page.request.get(answer, { maxRedirects: 0 });
  expect(again.headers().location).toContain('error=oidc_state');
});

for (const [label, spoil] of /** @type {[string, (p: any) => void][]} */ ([
  ['signed with another key', (p) => { p.signWith = 'rogue'; }],
  ['alg none', (p) => { p.signWith = 'none'; }],
  ['HMAC with the public key', (p) => { p.signWith = 'hmac'; }],
  ['wrong nonce', (p) => { p.tamper = (c) => { c.nonce = 'x'; }; }],
  ['another audience', (p) => { p.tamper = (c) => { c.aud = 'other'; }; }],
  ['expired', (p) => { p.tamper = (c) => { c.exp = c.iat - 600; }; }],
  ['userinfo about another person', (p) => { p.tamper = (c) => { c.sub = 'somebody'; }; }],
])) {
  test(`ID token refused: ${label}`, async ({ page }) => {
    spoil(provider);
    await externalLogin(page);
    expect(page.url()).toContain('error=oidc_token');
    await expect(alert(page)).toBeVisible();
    expect(await signedIn(page)).toBe(false);
  });
}

test('cancelled at the provider, or provider down: a message, and the password still works', async ({ page }) => {
  await externalLogin(page, '#deny');
  expect(page.url()).toContain('error=oidc_denied');
  await page.goto(`${BASE}/login`);
  await button(page).click();
  const answer = (await page.locator('#approve').getAttribute('href')) || '';
  provider.down = true;
  await page.goto(answer);
  expect(page.url()).toContain('error=oidc_provider');
  await expect(alert(page)).toBeVisible();
  await passwordLogin(page, reader, READER_PASS);
  expect(await signedIn(page)).toBe(true);
});

test('a return address outside the site is ignored', async ({ page }) => {
  for (const target of ['https://evil.example/', '//evil.example/', '/\\evil.example']) {
    await page.context().clearCookies();
    await page.goto(`${BASE}/auth/oidc/start?return_url=${encodeURIComponent(target)}`);
    await page.locator('#approve').click();
    await page.waitForLoadState('domcontentloaded');
    expect(new URL(page.url()).origin).toBe(new URL(BASE).origin);
    expect(await signedIn(page)).toBe(true);
  }
});

test('groups: residents become staff, and lose it with the group', async ({ page }) => {
  await configure({ groups_staff: 'residents', groups_premium: 'family', groups_admin: 'bosses' });
  provider.person.groups = ['residents', 'bosses', 'unknown'];
  await externalLogin(page);
  expect(new URL(page.url()).pathname).toContain('/admin/dashboard');
  expect(userField(reader, 'tipo_utente')).toBe('staff');

  await page.context().clearCookies();
  provider.person.groups = ['family'];
  await externalLogin(page);
  expect(new URL(page.url()).pathname).not.toContain('/admin');
  expect(userField(reader, 'tipo_utente')).toBe('premium');

  await page.context().clearCookies();
  provider.person.groups = [];
  await externalLogin(page);
  expect(userField(reader, 'tipo_utente')).toBe('standard');
});

test('groups: a type chosen in the user form stays; one from a group goes when its list is emptied', async ({ page }) => {
  const id = userField(reader, 'id');
  const choose = async (type) => {
    await admin.goto(`${BASE}/admin/users/edit/${id}`);
    await admin.locator('#tipo_utente').selectOption(type);
    await admin.locator('#user-form button[type="submit"]').click();
    await expect.poll(() => userField(reader, 'tipo_utente')).toBe(type);
  };
  const enter = async (groups) => {
    await page.context().clearCookies();
    provider.person.groups = groups;
    await externalLogin(page);
    return userField(reader, 'tipo_utente');
  };
  expect(await enter(['residents'])).toBe('staff');
  await choose('premium');
  await choose('staff');
  expect(await enter([])).toBe('staff');

  await choose('premium');
  expect(await enter(['residents'])).toBe('staff');
  await configure({ groups_premium: 'family' });
  expect(userField(reader, 'tipo_utente')).toBe('premium');
  await choose('standard');
});

test('groups: the user form shows the digital access that waits for the type of a reader', async ({ page }) => {
  const digital = () => userField(reader, 'accesso_digitale');
  dbQuery(`UPDATE utenti SET accesso_digitale=1 WHERE email='${reader}'`);
  await configure({ groups_staff: 'residents' });
  provider.person.groups = ['residents'];
  await externalLogin(page);
  expect([userField(reader, 'tipo_utente'), digital()]).toEqual(['staff', '0']);
  await admin.goto(`${BASE}/admin/users/edit/${userField(reader, 'id')}`);
  await expect(admin.locator('input[name="accesso_digitale"]')).toBeChecked();
  await admin.locator('#tipo_utente').selectOption('standard');
  await admin.locator('#user-form button[type="submit"]').click();
  await expect.poll(() => [userField(reader, 'tipo_utente'), digital()]).toEqual(['standard', '1']);
  dbQuery(`UPDATE utenti SET accesso_digitale=0 WHERE email='${reader}'`);
});

test('a suspended account is refused like with the password', async ({ page }) => {
  dbQuery(`UPDATE utenti SET stato='sospeso' WHERE email='${reader}'`);
  try {
    await externalLogin(page);
    expect(page.url()).toContain('error=account_suspended');
    expect(await signedIn(page)).toBe(false);
  } finally {
    dbQuery(`UPDATE utenti SET stato='attivo' WHERE email='${reader}'`);
  }
});

test('the address of an administrator opens nothing, even with linking by address on', async ({ page }) => {
  await configure({ link_by_email: true, create_users: true });
  provider.person = { sub: `intruder-${RUN}`, email: ADMIN_EMAIL, email_verified: true };
  await externalLogin(page);
  expect(page.url()).toContain('error=oidc_not_linked');
  expect(await signedIn(page)).toBe(false);
  expect(dbQuery(`SELECT COUNT(*) FROM oidc_identities WHERE subject='intruder-${RUN}'`)).toBe('0');
});

test('a new account: only with a verified address, and waiting for approval', async ({ page }) => {
  provider.person = { sub: `new-${RUN}`, email: newcomer, email_verified: false, given_name: 'Nova' };
  await externalLogin(page);
  expect(page.url()).toContain('error=oidc_email_unverified');
  expect(userField(newcomer, 'COUNT(*)')).toBe('0');

  provider.person.email_verified = true;
  await externalLogin(page);
  expect(userField(newcomer, "CONCAT(tipo_utente, ' ', nome)")).toBe('standard Nova');
  const approval = dbQuery("SELECT COALESCE((SELECT setting_value FROM system_settings WHERE category='registration' AND setting_key='require_admin_approval' LIMIT 1), '1')") !== '0';
  expect(userField(newcomer, 'stato')).toBe(approval ? 'sospeso' : 'attivo');
  expect(await signedIn(page)).toBe(!approval);
});

test('private mode does not lock the external sign-in out', async ({ page }) => {
  const read = "SELECT setting_value FROM system_settings WHERE category='advanced' AND setting_key='private_mode'";
  const old = dbQuery(read);
  dbQuery("INSERT INTO system_settings (category, setting_key, setting_value) VALUES ('advanced','private_mode','1') ON DUPLICATE KEY UPDATE setting_value='1'");
  await flushCache();
  try {
    const visitor = await page.request.get(`${BASE}/catalogo`, { maxRedirects: 0 });
    expect(visitor.headers().location).toContain('error=private_mode');
    await externalLogin(page);
    expect(await signedIn(page)).toBe(true);
  } finally {
    dbQuery(old === ''
      ? "DELETE FROM system_settings WHERE category='advanced' AND setting_key='private_mode'"
      : `UPDATE system_settings SET setting_value='${old}' WHERE category='advanced' AND setting_key='private_mode'`);
    await flushCache();
  }
});

test('sign-out: here only, or at the provider too', async ({ page }) => {
  const signOut = async () => {
    await page.goto(`${BASE}/profile`);
    await page.evaluate(() => /** @type {HTMLFormElement} */ (document.querySelector('form[action$="logout"], form[action*="logout"], form[action*="esci"]')).requestSubmit());
  };
  await configure();
  await externalLogin(page);
  await signOut();
  await expect(page.locator('#password')).toBeVisible();
  expect(provider.lastSignOut).toBeNull();

  await configure({ provider_logout: true });
  await externalLogin(page);
  await signOut();
  await expect(page.locator('#signed-out')).toBeVisible();
  expect(provider.lastSignOut?.get('client_id')).toBe('pinakes');
  expect((provider.lastSignOut?.get('id_token_hint') || '').split('.')).toHaveLength(3);
  expect(await signedIn(page)).toBe(false);
  await page.locator('#back').click();
  await expect(page.locator('#password')).toBeVisible();

  // The provider was changed meanwhile: its token goes nowhere else.
  provider.reset();
  await externalLogin(page);
  await configure({ provider_logout: true, client_id: 'pinakes-2' });
  await signOut();
  await expect(page.locator('#password')).toBeVisible();
  expect(provider.lastSignOut).toBeNull();
  await configure({ provider_logout: true });

  // A password sign-in has nothing to end at the provider.
  provider.reset();
  await passwordLogin(page, reader, READER_PASS);
  await signOut();
  await expect(page.locator('#password')).toBeVisible();
  expect(provider.lastSignOut).toBeNull();
});

test('a link by address on an account with powers: the profile lets its owner confirm it', async ({ page }) => {
  dbQuery(`UPDATE oidc_identities SET linked_by='email' WHERE subject='olga-${RUN}'`);
  dbQuery(`UPDATE utenti SET tipo_utente='staff' WHERE email='${reader}'`);
  await externalLogin(page);
  expect(page.url()).toContain('error=oidc_link_required');
  await passwordLogin(page, reader, READER_PASS);
  await page.goto(`${BASE}/profile`);
  await page.locator('#oidc-current-password').fill(READER_PASS);
  await page.locator('#oidc-login form[action$="/link"] button').click();
  await page.locator('#approve').click();
  await expect(page.locator('#oidc-login').getByRole('alert')).toHaveClass(/alert-success/);
  await expect(page.locator('#oidc-current-password')).toHaveCount(0);
  dbQuery(`UPDATE utenti SET tipo_utente='standard' WHERE email='${reader}'`);
  await page.context().clearCookies();
  await externalLogin(page);
  expect(await signedIn(page)).toBe(true);
});

test('a password reset offers to unlink the external identity, and does it only when asked', async ({ page }) => {
  const reset = async (unlink) => {
    const token = crypto.randomBytes(32).toString('hex');
    dbQuery(`UPDATE utenti SET token_reset_password=SHA2('${token}', 256), data_token_reset=UTC_TIMESTAMP() + INTERVAL 1 HOUR WHERE email='${reader}'`);
    await page.goto(`${BASE}/reset-password?token=${token}`);
    await page.locator('#password').fill(READER_PASS);
    await page.locator('#password_confirm').fill(READER_PASS);
    // By keyboard: the cookie banner may slide over the end of the form.
    if (unlink) await page.locator('#oidc_unlink').press('Space');
    await expect(page.locator('#oidc_unlink')).toBeChecked({ checked: unlink });
    await page.locator('#password_confirm').press('Enter');
    await page.waitForURL(/reset=1/);
    return dbQuery(`SELECT COUNT(*) FROM oidc_identities WHERE subject='olga-${RUN}'`);
  };
  const link = dbQuery(`SELECT CONCAT_WS(',', user_id, QUOTE(issuer), QUOTE(subject), "'owner'") FROM oidc_identities WHERE subject='olga-${RUN}'`);
  expect(await reset(false)).toBe('1');
  expect(await reset(true)).toBe('0');
  await externalLogin(page);
  expect(await signedIn(page)).toBe(false);
  dbQuery(`INSERT INTO oidc_identities (user_id, issuer, subject, linked_by) VALUES (${link})`);
});

test('what waits for the type of a reader can be changed in the user form', async () => {
  const id = dbQuery(`SELECT id FROM utenti WHERE email='${reader}'`);
  dbQuery(`UPDATE utenti SET tipo_utente='staff', accesso_digitale=0 WHERE id=${id}`);
  dbQuery(`INSERT INTO oidc_accounts (user_id, granted_role, own_role, own_digital) VALUES (${id}, 'staff', 'standard', 1) ON DUPLICATE KEY UPDATE granted_role='staff', own_role='standard', own_digital=1`);
  try {
    await admin.goto(`${BASE}/admin/users/edit/${id}`);
    const digital = admin.locator('input[name="accesso_digitale"]');
    await expect(digital).toBeChecked();
    await digital.uncheck();
    await Promise.all([admin.waitForNavigation(), digital.evaluate((box) => box.form.requestSubmit())]);
    expect(admin.url()).not.toContain('error=');
    expect(dbQuery(`SELECT CONCAT(u.tipo_utente, a.own_digital, a.granted_role) FROM utenti u JOIN oidc_accounts a ON a.user_id=u.id WHERE u.id=${id}`)).toBe('staff0staff');
    await admin.goto(`${BASE}/admin/users/edit/${id}`);
    await expect(digital).not.toBeChecked();
  } finally {
    dbQuery(`UPDATE utenti SET tipo_utente='standard' WHERE id=${id}`);
    dbQuery(`UPDATE oidc_accounts SET granted_role=NULL, own_role=NULL, own_digital=0 WHERE user_id=${id}`);
  }
});

// the plugin turned on or off from its own page
const turn = async (action) => {
  await admin.goto(`${BASE}/admin/plugins`);
  const csrf = await admin.locator('meta[name="csrf-token"]').getAttribute('content');
  const response = await admin.request.post(`${BASE}/admin/plugins/${pluginId}/${action}`, { headers: { 'X-CSRF-Token': csrf || '' } });
  expect((await response.json()).success).toBe(true);
};

test('a type changed by a librarian while the plugin is off is theirs', async () => {
  const id = dbQuery(`SELECT id FROM utenti WHERE email='${reader}'`);
  await turn('deactivate');
  try {
    dbQuery(`UPDATE utenti SET tipo_utente='staff' WHERE id=${id}`);
    dbQuery(`INSERT INTO oidc_accounts (user_id, granted_role, own_role) VALUES (${id}, 'staff', 'standard') ON DUPLICATE KEY UPDATE granted_role='staff', own_role='standard'`);
    for (const type of ['standard', 'staff']) {
      await admin.goto(`${BASE}/admin/users/edit/${id}`);
      const select = admin.locator('select[name="tipo_utente"]');
      await select.selectOption(type);
      await Promise.all([admin.waitForNavigation(), select.evaluate((s) => s.form.requestSubmit())]);
      expect(admin.url()).not.toContain('error=');
    }
    expect(dbQuery(`SELECT CONCAT(u.tipo_utente, IFNULL(a.granted_role, '-')) FROM utenti u JOIN oidc_accounts a ON a.user_id=u.id WHERE u.id=${id}`)).toBe('staff-');
  } finally {
    dbQuery(`UPDATE utenti SET tipo_utente='standard' WHERE id=${id}`);
    dbQuery(`UPDATE oidc_accounts SET granted_role=NULL, own_role=NULL WHERE user_id=${id}`);
    await turn('activate');
  }
});

test('a new password that is refused does not untick "unlink"', async ({ page }) => {
  const token = crypto.randomBytes(32).toString('hex');
  dbQuery(`UPDATE utenti SET token_reset_password=SHA2('${token}', 256), data_token_reset=UTC_TIMESTAMP() + INTERVAL 1 HOUR WHERE email='${reader}'`);
  const send = async (password, confirm) => {
    await page.locator('#password').fill(password);
    await page.locator('#password_confirm').fill(confirm);
    // As a browser without scripts would: the page's own checks do not run.
    await Promise.all([page.waitForNavigation(), page.locator('form.auth-form').evaluate((form) => form.submit())]);
  };
  await page.goto(`${BASE}/reset-password?token=${token}`);
  await send('all-lower-case', 'all-lower-case');
  expect(page.url()).toContain('error=password_needs_upper_lower_number');
  await expect(page.locator('#oidc_unlink')).not.toBeChecked();
  await page.locator('#oidc_unlink').press('Space');
  for (const [password, confirm, error] of [['Aa1', 'Aa1', 'password_too_short'], [READER_PASS, `${READER_PASS}x`, 'password_mismatch'], ['all-lower-case', 'all-lower-case', 'password_needs_upper_lower_number']]) {
    await send(password, confirm);
    expect(page.url()).toContain(`error=${error}`);
    await expect(page.locator('#oidc_unlink')).toBeChecked();
  }
  const link = dbQuery(`SELECT CONCAT_WS(',', user_id, QUOTE(issuer), QUOTE(subject), "'owner'") FROM oidc_identities WHERE subject='olga-${RUN}'`);
  await send(READER_PASS, READER_PASS);
  expect(page.url()).toContain('reset=1');
  expect(dbQuery(`SELECT COUNT(*) FROM oidc_identities WHERE subject='olga-${RUN}'`)).toBe('0');
  dbQuery(`INSERT INTO oidc_identities (user_id, issuer, subject, linked_by) VALUES (${link})`);
});

test('a password reset that cannot unlink any more changes nothing and says so', async ({ page }) => {
  const token = crypto.randomBytes(32).toString('hex');
  dbQuery(`UPDATE utenti SET token_reset_password=SHA2('${token}', 256), data_token_reset=UTC_TIMESTAMP() + INTERVAL 1 HOUR WHERE email='${reader}'`);
  const before = dbQuery(`SELECT password FROM utenti WHERE email='${reader}'`);
  await page.goto(`${BASE}/reset-password?token=${token}`);
  await page.locator('#password').fill(READER_PASS);
  await page.locator('#password_confirm').fill(READER_PASS);
  await page.locator('#oidc_unlink').press('Space');
  // The page was opened before the plugin was turned off: nobody answers.
  await page.locator('#oidc_unlink').evaluate((box) => { box.value = 'no-longer-there'; });
  await page.locator('#password_confirm').press('Enter');
  await page.waitForURL(/error=server/);
  expect(dbQuery(`SELECT password FROM utenti WHERE email='${reader}'`)).toBe(before);
  expect(dbQuery(`SELECT COUNT(*) FROM utenti WHERE email='${reader}' AND token_reset_password IS NOT NULL`)).toBe('1');
  dbQuery(`UPDATE utenti SET token_reset_password=NULL, data_token_reset=NULL WHERE email='${reader}'`);
});

test('a password reset while the plugin is off: turned on again, the link waits for its owner', async ({ page }) => {
  await externalLogin(page);
  expect(await signedIn(page)).toBe(true);
  await page.context().clearCookies();

  await turn('deactivate');
  try {
    const token = crypto.randomBytes(32).toString('hex');
    dbQuery(`UPDATE utenti SET token_reset_password=SHA2('${token}', 256), data_token_reset=UTC_TIMESTAMP() + INTERVAL 1 HOUR WHERE email='${reader}'`);
    await page.goto(`${BASE}/reset-password?token=${token}`);
    await expect(page.locator('#oidc_unlink')).toHaveCount(0);
    await page.locator('#password').fill(READER_PASS);
    await page.locator('#password_confirm').fill(READER_PASS);
    await page.locator('#password_confirm').press('Enter');
    await page.waitForURL(/reset=1/);
  } finally {
    await turn('activate');
  }

  await externalLogin(page);
  expect(page.url()).toContain('error=oidc_link_required');
  expect(await signedIn(page)).toBe(false);
  await passwordLogin(page, reader, READER_PASS);
  await page.goto(`${BASE}/profile`);
  await page.locator('#oidc-current-password').fill(READER_PASS);
  await page.locator('#oidc-login form[action$="/link"] button').click();
  await page.locator('#approve').click();
  await expect(page.locator('#oidc-login').getByRole('alert')).toHaveClass(/alert-success/);
  await page.context().clearCookies();
  await externalLogin(page);
  expect(await signedIn(page)).toBe(true);
});

test('the owner unlinks the account, and the address alone does not link it again', async ({ page }) => {
  await passwordLogin(page, reader, READER_PASS);
  await page.goto(`${BASE}/profile`);
  await page.locator('#oidc-login button[type="submit"]').click();
  await expect(page.locator('#oidc-login').getByRole('alert')).toHaveClass(/alert-success/);
  expect(dbQuery(`SELECT COUNT(*) FROM oidc_identities WHERE subject='olga-${RUN}'`)).toBe('0');

  await configure({ link_by_email: true });
  await page.context().clearCookies();
  await externalLogin(page);
  expect(page.url()).toContain('error=oidc_not_linked');
  expect(await signedIn(page)).toBe(false);
});
