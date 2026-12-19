// The CMS as an administrator uses it: the index, the homepage sections, the
// content pages and the events.
//
// The bug this suite starts from: switching a homepage section off and pressing
// Save turned it straight back on. The section's visibility lives on the page
// twice — the toggle in the ordering list, which writes immediately, and the
// "Visibile" checkbox inside the section's own card, which is written on
// submit — and the two did not talk to each other, so the form re-sent the
// value the page had been loaded with.
const { test, expect } = require('@playwright/test');
const { execFileSync } = require('child_process');

const BASE = process.env.E2E_BASE_URL || process.env.APP_URL || 'http://localhost:8081';
const marker = `ZZCMS${Date.now()}`;

function db(sql) {
  const args = ['-u', process.env.E2E_DB_USER, process.env.E2E_DB_NAME, '-N', '-B', '-e', sql];
  if (process.env.E2E_DB_SOCKET) args.unshift('-S', process.env.E2E_DB_SOCKET);
  return execFileSync('mysql', args, { encoding: 'utf8', env: { ...process.env, MYSQL_PWD: process.env.E2E_DB_PASS } }).trim();
}

async function login(page) {
  await page.goto(BASE + '/admin/dashboard');
  if (await page.locator('input[name=email]').isVisible()) {
    await page.locator('input[name=email]').fill(process.env.E2E_ADMIN_EMAIL);
    await page.locator('input[name=password]').fill(process.env.E2E_ADMIN_PASS);
    await page.locator('button[type=submit]').click();
    await page.waitForURL(u => !u.pathname.includes('accedi') && !u.pathname.includes('login'));
  }
}

const listToggle = (key) => `[data-section-key="${key}"] input[type=checkbox]`;
const sectionActive = (key) => db(`SELECT is_active FROM home_content WHERE section_key='${key}'`);

// Flips a toggle in the ordering list and waits for the write it sends. A
// fixed pause used to stand in for that wait, and on a busy CI runner the
// request could still be in flight when the test read the database. A toggle
// already in the wanted state sends nothing, so it is left alone instead of
// waiting for a response that never comes.
async function setListToggle(page, key, on) {
  const toggle = page.locator(listToggle(key));
  if ((await toggle.isChecked()) === on) return;
  const written = page.waitForResponse(r =>
    r.url().includes('/admin/cms/home/toggle-visibility') && r.request().method() === 'POST');
  await (on ? toggle.check() : toggle.uncheck());
  const response = await written;
  expect(response.ok(), `toggle ${key} write`).toBe(true);
}

// Everything this suite changes is put back, so it can run on a working
// installation without leaving the homepage rearranged.
let originalState = {};
// Captured inside the test that edits it, restored in afterAll: a failing
// assertion must not leave the marker in the page title for the next run.
let originalPageTitle = null;

test.describe.serial('CMS admin', () => {
  test.beforeAll(() => {
    // Every variable this suite needs, checked together: a missing password
    // used to get past the guard and fail several steps later as a timeout.
    const required = ['E2E_ADMIN_EMAIL', 'E2E_ADMIN_PASS', 'E2E_DB_USER', 'E2E_DB_NAME', 'E2E_DB_PASS'];
    const missing = required.filter(name => !process.env[name]);
    if (missing.length) throw new Error(`Run with /tmp/run-e2e.sh — missing: ${missing.join(', ')}`);
    const rows = db('SELECT section_key, is_active, display_order FROM home_content').split('\n').filter(Boolean);
    originalState = Object.fromEntries(rows.map(r => {
      const [key, active, order] = r.split('\t');
      return [key, { active, order }];
    }));
  });

  test.afterAll(() => {
    try {
      for (const [key, v] of Object.entries(originalState)) {
        db(`UPDATE home_content SET is_active=${Number(v.active)}, display_order=${Number(v.order)} WHERE section_key='${key}'`);
      }
      db(`DELETE FROM events WHERE title LIKE '${marker}%'`);
      if (originalPageTitle !== null) {
        db(`UPDATE cms_pages SET title='${originalPageTitle.replace(/'/g, "''")}' WHERE slug='chi-siamo' AND locale='it_IT'`);
      }
    } catch (e) { console.error('Scoped cleanup failed:', e.message); }
  });

  test('the CMS index lists everything that can be edited', async ({ page }) => {
    await login(page);
    const response = await page.goto(BASE + '/admin/cms');
    // Used to be a 404: the three entry points existed only as buttons inside
    // the settings page, so the address they all shorten to led nowhere.
    expect(response.status()).toBe(200);

    const links = await page.locator('a[href*="/admin/cms/"]').evaluateAll(as => as.map(a => a.getAttribute('href')));
    expect(links.some(h => h.endsWith('/admin/cms/home'))).toBe(true);
    expect(links.some(h => h.endsWith('/admin/cms/events'))).toBe(true);

    // Every page in the database is reachable from here, including the ones no
    // menu links to.
    const slugs = db("SELECT slug FROM cms_pages WHERE locale='it_IT'").split('\n').filter(Boolean);
    expect(slugs.length).toBeGreaterThan(0);
    for (const slug of slugs) {
      expect(links.some(h => h.endsWith('/admin/cms/' + slug)), `${slug} is linked`).toBe(true);
    }
  });

  test('a section switched off in the list stays off when the page is saved', async ({ page }) => {
    await login(page);
    await page.goto(BASE + '/admin/cms/home');
    await setListToggle(page, 'features_title', true);
    await page.reload();

    // Switch it off in the ordering list…
    await setListToggle(page, 'features_title', false);
    expect(sectionActive('features_title'), 'the toggle writes immediately').toBe('0');
    // …the card's own checkbox must follow, or the form will re-send "on".
    await expect(page.locator('#features_visible')).not.toBeChecked();

    await page.locator('button[type=submit]').first().click();
    await page.waitForLoadState('networkidle');
    expect(sectionActive('features_title'), 'saving must not resurrect the section').toBe('0');
    await expect(page.locator('#features_visible')).not.toBeChecked();
  });

  test('and disappears from the public homepage', async ({ page, browser }) => {
    await login(page);
    const anonymous = await browser.newContext();
    const reader = await anonymous.newPage();

    await reader.goto(BASE + '/');
    await expect(reader.locator('[data-section="features_title"]')).toHaveCount(0);

    // Back on: the section returns, so the switch works in both directions.
    await page.goto(BASE + '/admin/cms/home');
    await page.locator('#features_visible').check();
    await expect(page.locator(listToggle('features_title'))).toBeChecked();
    await page.locator('button[type=submit]').first().click();
    await page.waitForLoadState('networkidle');
    expect(sectionActive('features_title')).toBe('1');

    await reader.goto(BASE + '/');
    await expect(reader.locator('[data-section="features_title"]')).toHaveCount(1);
    await anonymous.close();
  });

  test('a feature card switched off leaves no placeholder behind', async ({ page, browser }) => {
    await login(page);
    await page.goto(BASE + '/admin/cms/home');
    for (const key of ['feature_1', 'feature_2', 'feature_3', 'feature_4']) {
      await setListToggle(page, key, true);
    }
    await page.locator('#features_visible').check();
    await page.locator('button[type=submit]').first().click();
    await page.waitForLoadState('networkidle');

    const anonymous = await browser.newContext();
    const reader = await anonymous.newPage();
    await reader.goto(BASE + '/?cb=' + Date.now());
    const before = await reader.locator('[data-section="features_title"] .feature-card').count();
    expect(before).toBe(4);

    // Switching a card off is what an administrator does when they do not want
    // it. The section used to draw it anyway, from the template's own defaults:
    // a live library published four cards reading "Feature 1" to "Feature 4",
    // a star icon each and no text.
    await page.goto(BASE + '/admin/cms/home');
    await setListToggle(page, 'feature_1', false);

    await reader.goto(BASE + '/?cb=' + Date.now());
    await expect(reader.locator('[data-section="features_title"] .feature-card')).toHaveCount(3);
    await expect(reader.locator('[data-section="features_title"]')).not.toContainText('Feature 1');

    // With every card off, the empty grid is not drawn at all.
    await page.goto(BASE + '/admin/cms/home');
    for (const key of ['feature_2', 'feature_3', 'feature_4']) {
      await setListToggle(page, key, false);
    }
    await reader.goto(BASE + '/?cb=' + Date.now());
    await expect(reader.locator('[data-section="features_title"]')).toHaveCount(1);
    await expect(reader.locator('[data-section="features_title"] .feature-grid')).toHaveCount(0);

    // Put the cards back.
    await page.goto(BASE + '/admin/cms/home');
    for (const key of ['feature_1', 'feature_2', 'feature_3', 'feature_4']) {
      await setListToggle(page, key, true);
    }
    await reader.goto(BASE + '/?cb=' + Date.now());
    await expect(reader.locator('[data-section="features_title"] .feature-card')).toHaveCount(4);
    await anonymous.close();
  });

  test('an invalid field saves nothing and says so', async ({ page }) => {
    await login(page);
    await page.goto(BASE + '/admin/cms/home');
    const before = sectionActive('features_title');

    await page.locator('input[name="hero[button_link]"]').fill('non un url valido');
    await page.locator('#features_visible').uncheck();
    await page.locator('button[type=submit]').first().click();
    await page.waitForLoadState('networkidle');

    // Every section is written only when there are no errors, so one bad field
    // discards the whole submission. The message has to admit that much.
    const body = await page.locator('body').innerText();
    expect(body).toContain('Nessuna modifica è stata salvata');
    expect(body).toContain('link del pulsante non è valido');
    expect(body).not.toContain('<br>');
    expect(sectionActive('features_title'), 'nothing was written').toBe(before);
  });

  test('section order can be rearranged and survives a reload', async ({ page }) => {
    await login(page);
    await page.goto(BASE + '/admin/cms/home');
    const csrf = await page.locator('meta[name="csrf-token"]').getAttribute('content');
    const id = db("SELECT id FROM home_content WHERE section_key='cta'");
    const currentOrder = Number(db("SELECT display_order FROM home_content WHERE section_key='cta'"));

    const resp = await page.request.post(BASE + '/admin/cms/home/reorder', {
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
      data: { order: [{ id: Number(id), display_order: currentOrder + 1 }] },
    });
    expect(resp.status()).toBeLessThan(400);
    expect(Number(db("SELECT display_order FROM home_content WHERE section_key='cta'"))).toBe(currentOrder + 1);
  });

  test('a content page saves, and shows its title in the hero with the text below it', async ({ page, browser }) => {
    await login(page);
    await page.goto(BASE + '/admin/cms/chi-siamo');
    const titleInput = page.locator('input[name=title]').first();
    const original = await titleInput.inputValue();
    originalPageTitle = original;
    await titleInput.fill(`${original} ${marker}`);
    await page.locator('button[type=submit]').first().click();
    await page.waitForLoadState('networkidle');
    await expect(page.locator('input[name=title]').first()).toHaveValue(new RegExp(marker));

    // The saved title is the page's hero heading, and the text follows the
    // hero rather than sharing a column with it.
    const anonymous = await browser.newContext();
    const reader = await anonymous.newPage();
    await reader.setViewportSize({ width: 1280, height: 900 });
    await reader.goto(BASE + '/chi-siamo');
    const heading = reader.locator('h1.catalog-title');
    const content = reader.locator('.static-content').first();
    await expect(heading).toBeVisible();
    await expect(heading).toContainText(marker);
    await expect(content).toBeVisible();
    const heroBox = await reader.locator('.catalog-header').boundingBox();
    const contentBox = await content.boundingBox();
    expect(contentBox.y).toBeGreaterThanOrEqual(heroBox.y + heroBox.height);
    expect(contentBox.x).toBeGreaterThanOrEqual(0);
    expect(contentBox.x + contentBox.width).toBeLessThanOrEqual(1280);
    await anonymous.close();

    // Put the title back.
    await page.goto(BASE + '/admin/cms/chi-siamo');
    await page.locator('input[name=title]').first().fill(original);
    await page.locator('button[type=submit]').first().click();
    await page.waitForLoadState('networkidle');
  });

  test('events can be created, edited and deleted', async ({ page }) => {
    await login(page);
    await page.goto(BASE + '/admin/cms/events/create');
    await page.locator('input[name=title]').fill(`${marker} Evento`);
    // The date field is driven by Flatpickr, so its own input is hidden: set it
    // the way the main suite does rather than typing into a picker.
    await page.locator('input[name=event_date]').evaluate((el, d) => {
      el.value = d;
      el.dispatchEvent(new Event('change', { bubbles: true }));
    }, '2027-03-15');
    await page.locator('button[type=submit]').first().click();
    await page.waitForLoadState('networkidle');
    const id = db(`SELECT id FROM events WHERE title='${marker} Evento'`);
    expect(id, 'the event was created').not.toBe('');

    await page.goto(BASE + `/admin/cms/events/edit/${id}`);
    await page.locator('input[name=title]').fill(`${marker} Evento modificato`);
    await page.locator('button[type=submit]').first().click();
    await page.waitForLoadState('networkidle');
    expect(db(`SELECT title FROM events WHERE id=${id}`)).toBe(`${marker} Evento modificato`);

    const csrf = await page.locator('meta[name="csrf-token"]').getAttribute('content');
    const del = await page.request.post(BASE + `/admin/cms/events/delete/${id}`, {
      form: { csrf_token: csrf },
    });
    expect(del.status()).toBeLessThan(400);
    expect(db(`SELECT COUNT(*) FROM events WHERE id=${id}`)).toBe('0');
  });
});
