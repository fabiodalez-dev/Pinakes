// @ts-check
// Issue #569: a visitor types in "Search author…" and finds an author who
// comes after the hundred the sidebar shows. Seeds 121 authors under their own
// publisher, so the counts do not depend on what the catalogue already holds.
const { test, expect } = require('@playwright/test');
const F = require('./helpers/circulation-fixtures');
const { flushCache } = require('./helpers/flush-cache');

test.describe.configure({ mode: 'serial' });
test.skip(!process.env.E2E_DB_USER || !process.env.E2E_DB_NAME, 'E2E database not configured');

const mark = 'zq' + Date.now().toString(36);
const house = `Casa ${mark}`;
const second = `Seconda ${mark}`;
const last = `Quirino Zuccà ${mark}`;
// The list filters itself while one types: what the failure leaves can only be
// looked at once the page has said it dealt with it.
const searchFailed = (page) => page.waitForEvent('console', (m) => m.text().startsWith('Error searching authors'));

function cleanUp() {
  F.dbQuery(`
    DELETE la FROM libri_autori la JOIN libri l ON l.id = la.libro_id WHERE l.titolo LIKE '%${mark}';
    DELETE FROM libri WHERE titolo LIKE '%${mark}';
    DELETE FROM autori WHERE nome LIKE '%${mark}';
    DELETE FROM editori WHERE nome IN ('${house}', '${second}');`);
}

test.beforeAll(async () => {
  cleanUp();
  const names = Array.from({ length: 120 }, (_, i) => `Aaron ${String(i + 1).padStart(3, '0')} ${mark}`).concat(last);
  F.dbQuery(`
    INSERT INTO editori (nome) VALUES ('${house}');
    SET @house = LAST_INSERT_ID();
    INSERT INTO autori (nome) VALUES ${names.map((n) => `(${F.sqlStr(n)})`).join(',')};
    INSERT INTO libri (titolo, editore_id, copie_totali, copie_disponibili)
      SELECT CONCAT('Libro di ', nome), @house, 1, 1 FROM autori WHERE nome LIKE '%${mark}';
    UPDATE libri SET anno_pubblicazione = IF(titolo LIKE '%Quirino%' OR titolo LIKE '%Aaron 00%', 1950, 2001) WHERE titolo LIKE '%${mark}';
    INSERT INTO libri_autori (libro_id, autore_id, ruolo)
      SELECT l.id, a.id, 'principale' FROM libri l JOIN autori a ON l.titolo = CONCAT('Libro di ', a.nome) WHERE a.nome LIKE '%${mark}';
    INSERT INTO editori (nome) VALUES ('${second}');
    SET @second = LAST_INSERT_ID();
    INSERT INTO libri (titolo, editore_id, copie_totali, copie_disponibili)
      SELECT CONCAT('Altro di ', nome), @second, 1, 1 FROM autori WHERE nome LIKE 'Aaron 0%${mark}' OR nome LIKE 'Aaron 100%${mark}' OR nome = ${F.sqlStr(last)};
    INSERT INTO libri_autori (libro_id, autore_id, ruolo)
      SELECT l.id, a.id, 'principale' FROM libri l JOIN autori a ON l.titolo = CONCAT('Altro di ', a.nome) WHERE a.nome LIKE '%${mark}';`);
  await flushCache();
});
test.afterAll(async () => { cleanUp(); await flushCache(); });

test('the box finds an author the sidebar does not show, and the facet says how many there are', async ({ page }) => {
  const errors = [];
  page.on('pageerror', (e) => errors.push(e.message));
  await page.goto(`${F.BASE}/catalogo?editore=${encodeURIComponent(house)}`);
  const list = page.locator('#authors-filter');
  const box = page.locator('#author-filter-search');
  const total = page.locator('[data-pk-count-of="authors-filter"]');
  const shown = list.locator('.filter-option:visible');

  await expect(shown).toHaveCount(100);
  await expect(total).toContainText('100');
  await expect(total).toContainText('121');
  await expect(list).not.toContainText(last);

  // Without the accent and in the other order: the server's answer is shown whole.
  await box.pressSequentially('zucca quirino');
  await expect(shown).toHaveCount(1);
  await expect(shown).toContainText(last);
  await expect(total).not.toContainText('121');

  // Emptied, the box gives the first hundred back.
  await box.fill('');
  await expect(shown).toHaveCount(100);
  await expect(total).toContainText('121');

  // A name nobody has leaves an empty list, not the previous one.
  await box.fill('nessuno-si-chiama-cosi');
  await expect(shown).toHaveCount(0);

  await box.fill('quirino');
  await expect(shown).toHaveCount(1);
  await shown.click();
  await expect(page.locator('#total-count')).toHaveText('1');
  await expect(page.locator('#books-grid')).toContainText(`Libro di ${last}`);
  await expect(list.locator('.facet-collapsed-label')).toContainText(last);
  await expect(page).toHaveURL(/autore_id=\d+/);
  expect(errors).toEqual([]);
});

test('when the search does not answer, the names on the page can still be filtered', async ({ page }) => {
  await page.route(/facet=autori/, (route) => route.abort());
  await page.goto(`${F.BASE}/catalogo?editore=${encodeURIComponent(house)}`);
  const failed = searchFailed(page);
  await page.locator('#author-filter-search').fill('aaron 007');
  await failed;
  await expect(page.locator('#authors-filter .filter-option:visible')).toHaveCount(1);
  await expect(page.locator('#authors-filter .filter-option:visible')).toContainText('Aaron 007');
  await expect(page.locator('[data-pk-count-of="authors-filter"]')).toHaveText(/^\s*1\D+121\D*$/);
});

test('a list that comes without its total is not taken for the whole one', async ({ page }) => {
  // The count failed, or the answer was kept in the cache by the version before this one.
  await page.goto(`${F.BASE}/catalogo?editore=${encodeURIComponent(house)}`);
  await page.route((url) => /catalog/.test(url.pathname) && !url.searchParams.has('facet'), async (route) => {
    const response = await route.fetch();
    const json = await response.json();
    delete json.filter_options.autori_total;
    await route.fulfill({ response, json });
  });
  const updated = page.waitForResponse(/anno_max=2005/);
  await page.evaluate(() => window.updateFilter('anno_max', 2005));
  await updated;
  const counter = page.locator('[data-pk-count-of="authors-filter"]');
  await expect(counter).toContainText('100');
  await expect(counter).not.toContainText('121');
  const shown = page.locator('#authors-filter .filter-option:visible');
  await page.locator('#author-filter-search').fill('quirino');
  await expect(shown).toHaveCount(1);
  await expect(shown).toContainText(last);
});

// The books do not answer, so nothing comes after the change of filter to put a wrong list right.
const noBooks = (page) => page.route((url) => /catalog/.test(url.pathname) && !url.searchParams.has('facet'),
  (route) => (route.request().resourceType() === 'fetch' ? route.abort() : route.continue()));

test('authors found under other filters do not stay after a filter changes', async ({ page }) => {
  await page.goto(`${F.BASE}/catalogo?editore=${encodeURIComponent(house)}`);
  const shown = page.locator('#authors-filter .filter-option:visible');
  await page.locator('#author-filter-search').fill('quirino');
  await expect(shown).toContainText([last]);
  await noBooks(page);
  const failed = page.waitForEvent('console', (m) => m.text().startsWith('Error loading books'));
  // The slider of the years: the one filter that does not draw the lists again by itself.
  await page.locator('#year-min').evaluate((el) => { el.value = '2000'; el.dispatchEvent(new Event('input', { bubbles: true })); el.dispatchEvent(new Event('change', { bubbles: true })); });
  await failed;
  await expect(shown).toHaveCount(0); // Quirino's book is of 1950, and is not among the names on the page
});

test('an answer that arrives after a filter changed is thrown away', async ({ page }) => {
  await page.goto(`${F.BASE}/catalogo?editore=${encodeURIComponent(house)}`);
  await noBooks(page);
  let release;
  const held = new Promise((r) => { release = r; });
  await page.route(/facet=autori/, async (route) => { await held; await route.continue(); });
  const asked = page.waitForRequest(/facet=autori/);
  await page.locator('#author-filter-search').fill('quirino');
  await asked;
  await page.evaluate(() => window.updateFilter('anno_min', 2000));
  const answered = page.waitForResponse(/facet=autori/);
  release();
  await (await answered).finished();
  await page.evaluate(() => new Promise((r) => setTimeout(r, 0)));
  await expect(page.locator('#authors-filter .filter-option:visible')).toHaveCount(0);
});

test('an address that carries the search of the box still brings the books', async ({ page }) => {
  await page.goto(`${F.BASE}/catalogo?editore=${encodeURIComponent(house)}&facet=autori&facet_q=quirino`);
  await page.evaluate(() => window.updateFilter('anno_max', 1960));
  await expect(page.locator('#total-count')).toHaveText('10');
  await expect(page.locator('#books-grid')).toContainText(last);
});

test('an answer that is not a list of authors counts as a failure', async ({ page }) => {
  // What a server still on the version before this one answers: the page of books.
  const errors = [];
  page.on('pageerror', (e) => errors.push(e.message));
  await page.route(/facet=autori/, (route) => route.fulfill({ json: { html: '', pagination: {}, filter_options: {} } }));
  await page.goto(`${F.BASE}/catalogo?editore=${encodeURIComponent(house)}`);
  const failed = searchFailed(page);
  await page.locator('#author-filter-search').fill('aaron 007');
  await failed;
  const shown = page.locator('#authors-filter .filter-option:visible');
  await expect(shown).toHaveCount(1);
  await page.locator('#author-filter-search').fill('');
  await expect(shown).toHaveCount(100);
  expect(errors).toEqual([]);
});

test('a chosen author without books under the other filters does not hide that the list is cut', async ({ page }) => {
  // 101 authors under the second publisher; the chosen one is not among them.
  const chosen = F.dbQuery(`SELECT id FROM autori WHERE nome = 'Aaron 120 ${mark}'`).trim();
  await page.goto(`${F.BASE}/catalogo?editore=${encodeURIComponent(second)}&autore_id=${chosen}`);
  await page.locator('#authors-filter .facet-change-link').click();
  const shown = page.locator('#authors-filter .filter-option:visible');
  await expect(shown).toHaveCount(100);
  await page.locator('#author-filter-search').fill('quirino');
  await expect(shown).toHaveCount(1);
  await expect(shown).toContainText(last);
});

test('a search that fails after a good one goes back to the names on the page', async ({ page }) => {
  await page.goto(`${F.BASE}/catalogo?editore=${encodeURIComponent(house)}`);
  const shown = page.locator('#authors-filter .filter-option:visible');
  await page.locator('#author-filter-search').fill('quirino');
  await expect(shown).toContainText([last]);
  await page.route(/facet=autori/, (route) => route.abort());
  const failed = searchFailed(page);
  await page.locator('#author-filter-search').fill('aaron 007');
  await failed;
  await expect(shown).toHaveCount(1);
  await expect(shown).toContainText('Aaron 007');
});

test('the same words find the same author when the filters leave a short list', async ({ page }) => {
  await page.goto(`${F.BASE}/catalogo?editore=${encodeURIComponent(house)}`);
  const shown = page.locator('#authors-filter .filter-option:visible');
  await page.locator('#author-filter-search').fill('zucca quirino');
  await expect(shown).toHaveCount(1);
  await page.evaluate(() => window.updateFilter('anno_max', 1960)); // ten authors: no request any more
  await expect(page.locator('#total-count')).toHaveText('10');
  await expect(shown).toHaveCount(1);
  await expect(shown).toContainText(last);
});
