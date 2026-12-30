// Multi-language installation verification test.
// Driven by env var E2E_LOCALE (it_IT|en_US|de_DE|fr_FR|da_DK|ru_RU). Expects a fresh sandbox
// with empty DB and no .installed marker. Validates:
//   1. Installer wizard accepts the requested locale
//   2. Post-install DB seeds match the chosen locale (`generi` table)
//   3. utenti.locale row matches the chosen locale
//   4. Public registrations inherit the installation locale
//   5. First login renders the correct locale (URL + UI strings)

const { test, expect } = require('@playwright/test');
const { execFileSync } = require('child_process');

const BASE = process.env.E2E_BASE_URL || 'http://localhost:8082';
const ADMIN_EMAIL = process.env.E2E_ADMIN_EMAIL || '';
const ADMIN_PASS  = process.env.E2E_ADMIN_PASS  || '';
const DB_HOST = process.env.E2E_DB_HOST   || 'localhost';
const DB_PORT = process.env.E2E_DB_PORT   || '';
const DB_USER = process.env.E2E_DB_USER   || '';
const DB_PASS = process.env.E2E_DB_PASS   || '';
const DB_NAME = process.env.E2E_DB_NAME   || '';
const DB_SOCKET = process.env.E2E_DB_SOCKET || '';
const LOCALE = process.env.E2E_LOCALE || 'it_IT';

// Hard skip when E2E env is incomplete — without these vars the wizard would
// silently fail at the DB-config step (or worse, write to the wrong DB).
// Per CR R6 review: refuse to run rather than produce a misleading green/red.
test.skip(
  !ADMIN_EMAIL || !ADMIN_PASS || !DB_USER || !DB_NAME,
  'multilang-install-i18n requires E2E_ADMIN_EMAIL, E2E_ADMIN_PASS, E2E_DB_USER, E2E_DB_NAME',
);

test.skip(
  process.env.E2E_RUN_INSTALLER_SPECS !== '1',
  'Installer E2E requires a fresh install sandbox; set E2E_RUN_INSTALLER_SPECS=1 to run it',
);

// Expected seed values for the `generi` table (top-5 IDs).
// Source: installer/database/data_<locale>.sql
const SEED_EXPECTATIONS = {
  it_IT: { 1: 'Prosa',  2: 'Poesia',  3: 'Teatro',  4: 'Narrativa', 5: 'Divulgativa' },
  en_US: { 1: 'Prose',  2: 'Poetry',  3: 'Theatre', 4: 'Narrative', 5: 'Non-fiction' },
  de_DE: { 1: 'Prosa',  2: 'Lyrik',   3: 'Theater', 4: 'Erzählung', 5: 'Sachbuch' },
  fr_FR: { 1: 'Prose',  2: 'Poésie',  3: 'Théâtre', 4: 'Récit', 5: 'Essai' },
  da_DK: { 1: 'Prosa',  2: 'Poesi',   3: 'Teater', 4: 'Skønlitteratur', 5: 'Faglitteratur' },
  ru_RU: { 1: 'Проза', 2: 'Поэзия', 3: 'Театр', 4: 'Повествование', 5: 'Нон-фикшн' },
};

// Expected URL slugs for the locale-routed login route.
// Source: locale/routes_<locale>.json (key: "login")
const LOGIN_SLUGS = {
  it_IT: 'accedi',
  en_US: 'login',
  de_DE: 'anmelden',
  fr_FR: 'connexion',
  da_DK: 'log-ind',
  ru_RU: 'vhod',
};
const REGISTER_SLUGS = {
  it_IT: 'registrati',
  en_US: 'register',
  de_DE: 'registrieren',
  fr_FR: 'inscription',
  da_DK: 'registrer',
  ru_RU: 'registraciya',
};
const LOGIN_URL_PATTERNS = {
  it_IT: /\/accedi/,
  en_US: /\/login/,
  de_DE: /\/anmelden/,
  fr_FR: /\/connexion/,
  da_DK: /\/log-ind/,
  ru_RU: /\/vhod/,
};

const NOT_LOGIN_URL_PATTERNS = {
  it_IT: [/\/login(?!\w)/, /\/anmelden/, /\/connexion/, /\/log-ind/],
  en_US: [/\/accedi/, /\/anmelden/, /\/connexion/, /\/log-ind/],
  de_DE: [/\/accedi/, /\/login(?!\w)/, /\/connexion/, /\/log-ind/],
  fr_FR: [/\/accedi/, /\/login(?!\w)/, /\/anmelden/, /\/log-ind/],
  da_DK: [/\/accedi/, /\/login(?!\w)/, /\/anmelden/, /\/connexion/],
  ru_RU: [/\/accedi/, /\/login(?!\w)/, /\/anmelden/, /\/connexion/, /\/log-ind/],
};

// UI string fingerprints to differentiate locales on dashboard / login pages.
// Use \b word boundaries everywhere to avoid false-positives on substring
// matches inside HTML attributes, JS identifiers, or unrelated text.
const UI_FINGERPRINTS = {
  it_IT: { positive: /\bAccedi\b|\bEsci\b|\bProfilo\b|Indirizzo email/i, negative: /\bSign in\b|\bAnmelden\b|\bAbmelden\b/i },
  en_US: { positive: /\bSign in\b|\bLogin\b|\bLogout\b|\bProfile\b/i, negative: /\bAnmelden\b|\bAbmelden\b|\bEsci\b/i },
  de_DE: { positive: /\bAnmelden\b|\bAbmelden\b|\bProfil\b|E-?Mail/i, negative: /\bSign in\b|\bAccedi\b|\bEsci\b/i },
  fr_FR: { positive: /\bConnexion\b|\bDéconnexion\b|\bProfil\b|E-?mail/i, negative: /\bSign in\b|\bAnmelden\b|\bAccedi\b/i },
  da_DK: { positive: /\bLog ind\b|\bLog ud\b|\bProfil\b|E-?mail/i, negative: /\bSign in\b|\bAnmelden\b|\bAccedi\b/i },
  ru_RU: { positive: /Войти|Профиль|Библиотек|Регистрация|Панель/i, negative: /\bAnmelden\b|\bAccedi\b|\bLog ind\b/i },
};

function dbQuery(sql) {
  const args = ['-N', '-B', '-e', sql];
  if (DB_HOST) args.push('-h', DB_HOST);
  if (DB_HOST && DB_PORT) args.push('-P', DB_PORT);
  if (DB_SOCKET) args.push('-S', DB_SOCKET);
  args.push('-u', DB_USER);
  if (DB_PASS !== '') args.push(`-p${DB_PASS}`);
  args.push(DB_NAME);
  return execFileSync('mysql', args, { encoding: 'utf-8', timeout: 10000 }).trim();
}

/**
 * Keep a picture of the screen. In Russian also read all of it: a line of
 * words in Latin letters is a string nobody translated. The last test reports
 * them all together: a failure here would skip the screens that follow.
 */
const untranslated = {};
// Names stay as they are: keys, identifiers, services, plugins, themes and languages.
const NAMES = new Set(`Ctrl|ISSN|LCCN|BCID|OCLC|LibraryThing|GitHub|Facebook|Twitter|Instagram|LinkedIn|Bluesky|Telegram|ZipArchive|PHPMailer
Personal Access Token (classic)|ghp_xxxxxxxxxxxxxxxxxxxx|smtp.example.com|your-api-key-here|z-lib.example.org:8443
API Book Scraper|BIBFRAME 2.0 + RDA Registry Linked Data|Deezer (via Music Scraper)|Dewey Classification Editor|Mobile API
Music Scraper (Discogs, MusicBrainz, Deezer)|MusicBrainz (via Music Scraper)|NCIP 2.0 Server|ResourceSync
SRU Server & Clients (SBN, UNIMARC)|VIAF Authority Control
Burgundy|Coral Warm|Forest Green|Minimal|Navy Classic|Ocean Blue|Slate Gray|Sunset Orange|Teal Professional
Dansk|Danish|Deutsch|German|English|Français|French|Italiano|Italian|Russian`.split(/[|\n]/));
async function checkScreen(target, name) {
  await test.info().attach(`${LOCALE}-${name}.png`, { body: await target.screenshot({ fullPage: true }), contentType: 'image/png' });
  if (LOCALE !== 'ru_RU') return;
  // Tables fill in after the page has loaded: read them complete, not halfway.
  await target.waitForLoadState('networkidle', { timeout: 20000 }).catch(() => {});
  const lines = await target.evaluate(() => {
    const root = /** @type {HTMLElement} */ (document.body.cloneNode(true));
    // The names of the languages, text marked as English, the visitor's own data and code stay as they are.
    root.querySelectorAll('script, style, noscript, template, code, pre, .language-option, .language-grid, body [lang="en"]').forEach((e) => e.remove());
    document.body.append(root);
    const text = root.innerText.split('\n');
    root.querySelectorAll('[placeholder], [title], [aria-label], [alt]').forEach((e) => {
      for (const name of ['placeholder', 'title', 'aria-label', 'alt']) text.push(e.getAttribute(name) || '');
    });
    root.remove();
    return text.map((line) => line.trim());
  });
  const own = /https?:\/\/|@|\/|Pinakes|Fabio|Dalez|MySQL|MariaDB|Apache|GoodLib|Open Library|Google Books/;
  const left = [...new Set(lines)].filter((line) => !/[а-яё]/i.test(line) && !own.test(line) && !NAMES.has(line) && !line.startsWith('<meta ') && !/^\([a-z0-9, -]+\)$/.test(line) && /[a-zàèéìòù]{3,}[^a-z]+[a-zàèéìòù]{3,}|^[A-Z]?[a-zàèéìòù]{4,}$/i.test(line));
  // A translated name with an English ending ("Название: Activate to sort") has Cyrillic in it too.
  left.push(...new Set(lines.filter((line) => /[а-яё][^:]*: (?:[a-z]+ ){2,}[a-z]+$/i.test(line) && !own.test(line))));
  if (left.length) untranslated[name] = left;
}

const seedExpect = SEED_EXPECTATIONS[LOCALE];
const loginPattern = LOGIN_URL_PATTERNS[LOCALE];
const wrongLoginPatterns = NOT_LOGIN_URL_PATTERNS[LOCALE];
const uiFingerprint = UI_FINGERPRINTS[LOCALE];

if (!seedExpect || !loginPattern || !uiFingerprint) {
  throw new Error(`Unsupported E2E_LOCALE=${LOCALE} — must be one of it_IT/en_US/de_DE/fr_FR/da_DK/ru_RU`);
}

let appReady = false;

test.describe.serial(`multilang install — ${LOCALE}`, () => {
  let context;
  let page;

  test.beforeAll(async ({ browser }) => {
    context = await browser.newContext();
    page = await context.newPage();
  });
  test.afterAll(async () => { await context?.close(); });

  test(`Installer step 0: select ${LOCALE}`, async () => {
    await page.goto(`${BASE}/installer/?step=0`);
    await page.locator(`input[name="language"][value="${LOCALE}"]`).check();
    await page.locator('button[type="submit"]').click();
    await page.waitForURL(/step=1/);
  });

  test('Installer step 1: requirements pass', async () => {
    await expect(page.locator('li.not-met')).toHaveCount(0);
    await checkScreen(page, 'installer-1-requirements');
    await page.locator('button[type="submit"].btn-primary').click();
    await page.waitForURL(/step=2/);
  });

  test('Installer step 2: DB config', async () => {
    await checkScreen(page, 'installer-2-database');
    await page.fill('#db_host', DB_HOST);
    await page.fill('#db_username', DB_USER);
    await page.fill('#db_password', DB_PASS);
    await page.fill('#db_database', DB_NAME);
    if (DB_SOCKET) await page.fill('#db_socket', DB_SOCKET);
    await page.click('#test-connection-btn');
    await page.waitForFunction(
      () => {
        const el = document.getElementById('connection-result');
        return el && el.style.display !== 'none' && el.textContent.trim().length > 0;
      },
      { timeout: 60000 },
    );
    const cls = await page.locator('#connection-result').getAttribute('class');
    expect(cls).toContain('alert-success');
    await checkScreen(page, 'installer-2-connected');
    await page.click('#continue-btn');
    await page.waitForURL(/step=[34]/, { timeout: 60000 });
  });

  test('Installer step 3: schema import', async () => {
    if (page.url().includes('step=4')) return;
    await page.waitForURL(/step=4/, { timeout: 60000 });
  });

  test('Installer step 4: admin user', async () => {
    await checkScreen(page, 'installer-4-administrator');
    await page.fill('input[name="nome"]', 'Fabio');
    await page.fill('input[name="cognome"]', 'Dalez');
    await page.fill('input[name="email"]', ADMIN_EMAIL);
    await page.fill('#password', ADMIN_PASS);
    await page.fill('#password_confirm', ADMIN_PASS);
    await page.locator('button[type="submit"].btn-primary').click();
    await page.waitForURL(/step=5/, { timeout: 60000 });
  });

  test('Installer step 5: app name', async () => {
    await checkScreen(page, 'installer-5-name');
    await page.fill('input[name="app_name"]', 'Pinakes');
    await page.locator('button[type="submit"].btn-primary').click();
    await page.waitForURL(/step=6/, { timeout: 60000 });
  });

  test('Installer step 6: email config', async () => {
    await checkScreen(page, 'installer-6-email');
    await page.selectOption('#email_driver', 'mail');
    await page.fill('input[name="from_email"]', 'noreply@example.com');
    await page.fill('input[name="from_name"]', 'Pinakes');
    await page.locator('button[type="submit"].btn-primary').click();
    await page.waitForURL(/step=7/, { timeout: 60000 });
  });

  test('Installer step 7: completion', async () => {
    await expect(page.locator('.alert-success').first()).toBeVisible({ timeout: 60000 });
    await checkScreen(page, 'installer-7-done');
    await page.locator('a.btn-primary').click();
    await page.waitForURL(url => !url.toString().includes('installer'), { timeout: 60000 });
    appReady = true;
  });

  test('DB verification: seeds match locale', async () => {
    test.skip(!appReady, 'Install did not complete');
    const out = dbQuery('SELECT id, nome FROM generi WHERE id IN (1,2,3,4,5) ORDER BY id');
    const seenById = {};
    for (const line of out.split('\n').filter(Boolean)) {
      const [id, ...rest] = line.split('\t');
      seenById[id] = rest.join('\t');
    }
    console.log(`[seed-check ${LOCALE}] generi rows:`, Object.entries(seenById).map(([k, v]) => `${k}=${v}`).join(', '));
    for (const [id, expected] of Object.entries(seedExpect)) {
      expect(seenById[id], `generi.id=${id} should be "${expected}" for locale ${LOCALE}, got "${seenById[id]}"`).toBe(expected);
    }
  });

  test('DB verification: utenti.locale matches chosen locale', async () => {
    test.skip(!appReady, 'Install did not complete');
    // ADMIN_EMAIL is supplied via env; sanitize for SQL by stripping anything outside [A-Za-z0-9._@+-]
    const safeEmail = ADMIN_EMAIL.replace(/[^A-Za-z0-9._@+\-]/g, '');
    expect(safeEmail).toBe(ADMIN_EMAIL); // refuse if env is suspicious
    const out = dbQuery(`SELECT email, locale FROM utenti WHERE email = '${safeEmail}' LIMIT 1`);
    console.log(`[locale-check ${LOCALE}] admin user row:`, out);
    expect(out.length).toBeGreaterThan(0);
    const [, locale] = out.split('\t');
    expect(locale).toBe(LOCALE);
  });

  test(`Public registration inherits installation locale ${LOCALE}`, async () => {
    test.skip(!appReady, 'Install did not complete');
    const fresh = await page.context().browser().newContext();
    const registrationPage = await fresh.newPage();
    const email = `locale-${LOCALE.toLowerCase()}@example.test`;
    const safeEmail = email.replace(/[^A-Za-z0-9._@+\-]/g, '');
    expect(safeEmail).toBe(email);
    try {
      await registrationPage.goto(`${BASE}/${REGISTER_SLUGS[LOCALE]}`);
      await checkScreen(registrationPage, 'register');
      await registrationPage.fill('input[name="nome"]', 'Locale');
      await registrationPage.fill('input[name="cognome"]', 'Installation');
      await registrationPage.fill('input[name="email"]', email);
      await registrationPage.fill('input[name="telefono"]', '3331234567');
      await registrationPage.fill('textarea[name="indirizzo"]', 'Test address 1');
      await registrationPage.fill('input[name="password"]', 'LocaleTest123!');
      await registrationPage.fill('input[name="password_confirm"]', 'LocaleTest123!');
      await registrationPage.locator('input[name="privacy_acceptance"]').check();
      await registrationPage.locator('button[type="submit"]').click();
      await registrationPage.waitForURL(url => !url.pathname.endsWith(`/${REGISTER_SLUGS[LOCALE]}`), { timeout: 60000 });

      const locale = dbQuery(`SELECT locale FROM utenti WHERE email = '${safeEmail}' LIMIT 1`);
      expect(locale).toBe(LOCALE);
    } finally {
      try {
        dbQuery(`DELETE FROM utenti WHERE email = '${safeEmail}'`);
      } finally {
        await fresh.close();
      }
    }
  });

  test(`Locale-routed login URL responds 200 (${LOCALE})`, async () => {
    test.skip(!appReady, 'Install did not complete');
    const loginSlug = LOGIN_SLUGS[LOCALE];
    // Use a fresh anonymous context to test the public login URL
    const fresh = await page.context().browser().newContext();
    const p2 = await fresh.newPage();
    try {
      const loginResp = await p2.goto(`${BASE}/${loginSlug}`);
      const loginStatus = loginResp ? loginResp.status() : null;
      console.log(`[diag ${LOCALE}] /${loginSlug} status:`, loginStatus, 'landed at:', p2.url());
      expect(loginStatus, `/${loginSlug} should respond 200 in locale ${LOCALE}`).toBe(200);
      expect(p2.url(), `URL after navigating to /${loginSlug} should match ${loginPattern}`).toMatch(loginPattern);

      const stripScripts = (html) => html.replace(/<script[\s\S]*?<\/script>/gi, '');
      const loginHtml = stripScripts(await p2.content());
      const loginPositive = uiFingerprint.positive.test(loginHtml);
      const loginNegative = uiFingerprint.negative.test(loginHtml);
      console.log(`[diag ${LOCALE}] login page positive:`, loginPositive, 'wrong-locale-leakage:', loginNegative);

      expect(loginPositive, `login page should show ${LOCALE} fingerprint`).toBeTruthy();
      expect(loginNegative, `login page should NOT contain wrong-locale leakage`).toBeFalsy();
      await checkScreen(p2, 'login');
      await p2.goto(`${BASE}/`);
      await checkScreen(p2, 'home');
    } finally {
      await fresh.close();
    }
  });

  test(`Authenticated dashboard renders in ${LOCALE}`, async () => {
    test.skip(!appReady, 'Install did not complete');
    // A login redirect also ends in HTTP 200. Verify the destination after
    // signing in when the installer and the app use separate sessions.
    let resp = await page.goto(`${BASE}/admin/dashboard`);
    if (loginPattern.test(new URL(page.url()).pathname)) {
      await page.fill('input[name="email"]', ADMIN_EMAIL);
      await page.fill('input[name="password"]', ADMIN_PASS);
      await page.click('button[type="submit"]');
      await page.waitForURL(/\/admin\//);
      resp = await page.goto(`${BASE}/admin/dashboard`);
    }
    expect(new URL(page.url()).pathname).toBe('/admin/dashboard');
    const status = resp ? resp.status() : null;
    console.log(`[diag ${LOCALE}] /admin/dashboard status:`, status, 'landed at:', page.url());
    expect(status, '/admin/dashboard should respond 200').toBe(200);

    const stripScripts = (html) => html.replace(/<script[\s\S]*?<\/script>/gi, '');
    const dashHtml = stripScripts(await page.content());
    const dashPositive = uiFingerprint.positive.test(dashHtml);
    const dashNegative = uiFingerprint.negative.test(dashHtml);
    console.log(`[diag ${LOCALE}] dashboard positive:`, dashPositive, 'wrong-locale-leakage:', dashNegative);
    if (dashNegative) {
      const leaks = dashHtml.match(new RegExp(uiFingerprint.negative.source, 'gi')) || [];
      const uniqueLeaks = [...new Set(leaks.map(s => s.toLowerCase()))];
      console.log(`[diag ${LOCALE}] LEAKED TERMS:`, uniqueLeaks.join(', '));
      for (const term of uniqueLeaks) {
        const idx = dashHtml.toLowerCase().indexOf(term.toLowerCase());
        if (idx >= 0) {
          const ctx = dashHtml.slice(Math.max(0, idx - 80), Math.min(dashHtml.length, idx + 80));
          console.log(`[diag ${LOCALE}] ${term} context:`, ctx.replace(/\s+/g, ' '));
        }
      }
    }

    expect(dashPositive, `dashboard should show ${LOCALE} fingerprint`).toBeTruthy();
    expect(dashNegative, `dashboard should NOT contain wrong-locale leakage`).toBeFalsy();
    await checkScreen(page, 'dashboard');
  });

  for (const path of ['books', 'books/create', 'authors', 'publishers', 'genres', 'series', 'placement', 'loans', 'reservations', 'desk', 'users', 'suppliers', 'reviews', 'statistics', 'calendar', 'inventory', 'settings', 'themes', 'plugins', 'languages', 'updates']) {
    test(`Admin screen ${path} in ${LOCALE}`, async () => {
      test.skip(!appReady, 'Install did not complete');
      const answer = await page.goto(`${BASE}/admin/${path}`);
      expect(answer?.status()).toBe(200);
      await checkScreen(page, `admin-${path.replace('/', '-')}`);
    });
  }

  test(`No screen shows an untranslated line (${LOCALE})`, () => {
    test.skip(!appReady, 'Install did not complete');
    expect(untranslated).toEqual({});
  });
});
