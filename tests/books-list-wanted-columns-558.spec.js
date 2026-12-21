// @ts-check
// #558: in the admin books list a wanted title (requested, no copies yet)
// looked like any other book. It now carries a badge, the filter bar can keep
// only wanted titles or only the books the library holds, and the "Columns"
// menu chooses which columns the table shows, Copies and Series included. The
// choice stays in the browser across visits.
//
// Also covered: the Status filter finds reserved and unavailable books (its
// "Reserved" entry sent a value no stored status had), and the phone layout
// keeps the title column whatever columns the menu hid (it counted columns by
// position, and a hidden column shifts every position after it).
//
// Run: /tmp/run-e2e.sh tests/books-list-wanted-columns-558.spec.js --config=tests/playwright.config.js --workers=1
const { test, expect } = require('@playwright/test');
const F = require('./helpers/circulation-fixtures');

test.skip(!F.CONFIGURED, 'E2E credentials not configured');
test.use({ viewport: { width: 1440, height: 900 } });

const TAG = `ZQ558${String(Date.now()).slice(-6)}`;
const PREFS_KEY = 'pinakes_books_columns';
const hasWantedColumn = () => F.dbInt("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'libri' AND COLUMN_NAME = 'is_desiderata'") === 1;

const books = {};

/** One book row straight in the database; the list reads it as any other. */
function seed(key, cols) {
  const title = `${TAG} ${key}`;
  const all = { titolo: title, search_index: title, ...cols };
  const names = Object.keys(all);
  F.dbQuery(`INSERT INTO libri (${names.join(',')}, created_at, updated_at) VALUES (${names.map((n) => F.sqlStr(all[n])).join(',')}, NOW(), NOW())`);
  books[key] = { id: F.dbInt(`SELECT id FROM libri WHERE titolo=${F.sqlStr(title)} AND deleted_at IS NULL ORDER BY id DESC LIMIT 1`), title };
}

const rows = (page) => page.locator('#libri-table tbody tr');
const rowOf = (page, key) => rows(page).filter({ hasText: books[key].title });

/** Types in the search box, as a user does, and waits for the four seeded books. */
async function openListOn(page, expected = 4) {
  await page.goto(F.BASE + '/admin/books');
  await expect(rows(page).first()).toBeVisible({ timeout: 15000 });
  await page.locator('#search_text').fill(TAG);
  await expect(rows(page)).toHaveCount(expected, { timeout: 15000 });
}

/** The titles in the order the table shows them. */
async function shownOrder(page) {
  return rows(page).evaluateAll((trs) => trs.map((tr) => (tr.querySelector('td.pk-col-info a')?.textContent || '').trim()));
}

async function openColumnsMenu(page) {
  const menu = page.locator('#columns-menu');
  if (await menu.isHidden()) await page.locator('.columns-btn').click();
  await expect(menu).toBeVisible();
  return menu;
}

test.describe.serial('#558 books list: wanted titles and column choice', () => {
  test.beforeAll(() => {
    const wanted = hasWantedColumn() ? { is_desiderata: 1 } : {};
    seed('wanted', { copie_totali: 0, copie_disponibili: 0, stato: 'non_disponibile', ...wanted });
    seed('held-no-copies', { copie_totali: 0, copie_disponibili: 0, stato: 'non_disponibile' });
    seed('reserved', { copie_totali: 3, copie_disponibili: 2, stato: 'prenotato', collana: `${TAG} Series`, numero_serie: '10' });
    seed('second', { copie_totali: 1, copie_disponibili: 1, stato: 'disponibile', collana: `${TAG} Series`, numero_serie: '2' });
  });

  test.afterAll(() => {
    const ids = Object.values(books).map((b) => b.id).filter(Boolean);
    // CI-SOFT-DELETE-EXEMPT: fixture cleanup removes its own rows, soft-deleted ones included.
    if (ids.length) F.dbQuery(`DELETE FROM libri WHERE id IN (${ids.join(',')})`);
  });

  test.beforeEach(async ({ page }) => {
    F.clearRateLimits();
    await F.loginAsAdmin(page);
    // Each test starts from the default columns and no saved table state.
    await page.evaluate(() => {
      try {
        Object.keys(localStorage).filter((k) => k === 'pinakes_books_columns' || k.startsWith('DataTables_libri-table')).forEach((k) => localStorage.removeItem(k));
      } catch { /* storage blocked: nothing saved either */ }
    });
  });

  test('a wanted title carries a badge, and the filter keeps wanted titles or held books', async ({ page }) => {
    test.skip(!hasWantedColumn(), 'needs the desiderata plugin column');
    await openListOn(page);

    // Only the wanted title is badged; the book held without copies is not.
    await expect(rowOf(page, 'wanted').locator('.pk-wanted-badge')).toBeVisible();
    await expect(rows(page).locator('.pk-wanted-badge')).toHaveCount(1);

    const filter = page.locator('#desiderata_filter');
    await filter.selectOption('wanted');
    await expect(rows(page)).toHaveCount(1, { timeout: 15000 });
    await expect(rowOf(page, 'wanted')).toHaveCount(1);
    // The choice shows as an active filter that can be removed.
    const chip = page.locator('#active-filters [data-clear="desiderata_filter"]');
    await expect(chip).toBeVisible();

    await filter.selectOption('catalogue');
    await expect(rows(page)).toHaveCount(3, { timeout: 15000 });
    await expect(rowOf(page, 'wanted')).toHaveCount(0);
    await expect(rowOf(page, 'held-no-copies')).toHaveCount(1);

    await page.locator('#active-filters [data-clear="desiderata_filter"]').click();
    await expect(filter).toHaveValue('');
    await expect(rows(page)).toHaveCount(4, { timeout: 15000 });

    // The grid view badges it too.
    await page.locator('#view-grid').click();
    await expect(page.locator('#grid-container .pk-wanted-badge')).toHaveCount(1);
    await expect(page.locator('#grid-container').getByText(books.wanted.title)).toBeVisible();
    await page.locator('#view-table').click();
  });

  test('the Copies column shows available out of total, and sorts', async ({ page }) => {
    await openListOn(page);
    await expect(rowOf(page, 'reserved').locator('td.pk-col-copies')).toHaveText('2 / 3');
    await expect(rowOf(page, 'wanted').locator('td.pk-col-copies')).toHaveText('0 / 0');

    // Sorting by Copies, with columns before it hidden: the server must sort
    // by the column the user clicked, not by a shifted position.
    const menu = await openColumnsMenu(page);
    await menu.locator('[data-column-toggle="cover"]').uncheck();
    await menu.locator('[data-column-toggle="genre"]').uncheck();
    // Escape, with focus still on a box, closes the menu and nothing else:
    // the page-wide Escape shortcut must not clear the search typed above.
    await page.keyboard.press('Escape');
    await expect(page.locator('#columns-menu')).toBeHidden();
    await expect(page.locator('.columns-btn')).toBeFocused();
    await expect(page.locator('#search_text')).toHaveValue(TAG);
    await expect(rows(page)).toHaveCount(4, { timeout: 15000 });

    const copiesHeader = page.locator('#libri-table thead th.pk-col-copies');
    await copiesHeader.click();
    await expect.poll(async () => (await shownOrder(page)).slice(-1)[0], { timeout: 15000 }).toBe(books.reserved.title);
    await copiesHeader.click();
    await expect.poll(async () => (await shownOrder(page))[0], { timeout: 15000 }).toBe(books.reserved.title);
  });

  test('the Columns menu hides and shows columns, and the choice stays after a reload', async ({ page }) => {
    await openListOn(page);
    // Defaults: Series is off, the other columns are on.
    await expect(page.locator('#libri-table thead th.pk-col-series')).toHaveCount(0);
    await expect(page.locator('#libri-table thead th.pk-col-genre')).toHaveCount(1);

    let menu = await openColumnsMenu(page);
    await expect(menu.locator('[data-column-toggle="series"]')).not.toBeChecked();
    await expect(menu.locator('[data-column-toggle="genre"]')).toBeChecked();

    await menu.locator('[data-column-toggle="genre"]').uncheck();
    await menu.locator('[data-column-toggle="year"]').uncheck();
    await menu.locator('[data-column-toggle="series"]').check();
    // A click inside the menu leaves it open.
    await expect(menu).toBeVisible();

    await expect(page.locator('#libri-table thead th.pk-col-genre')).toHaveCount(0);
    await expect(page.locator('#libri-table thead th.pk-col-year')).toHaveCount(0);
    await expect(rowOf(page, 'reserved').locator('td.pk-col-series')).toContainText(`${TAG} Series`);
    await expect(rowOf(page, 'reserved').locator('td.pk-col-series')).toContainText('10');
    await expect(rowOf(page, 'wanted').locator('td.pk-col-series')).toHaveText('-');

    // Back the next day: the saved table state lasts one day, the column
    // choice does not depend on it.
    await page.evaluate(() => {
      Object.keys(localStorage).filter((k) => k.startsWith('DataTables_libri-table')).forEach((k) => localStorage.removeItem(k));
    });
    await page.reload();
    await page.locator('#search_text').fill(TAG);
    await expect(rows(page)).toHaveCount(4, { timeout: 15000 });
    await expect(page.locator('#libri-table thead th.pk-col-genre')).toHaveCount(0);
    await expect(page.locator('#libri-table thead th.pk-col-year')).toHaveCount(0);
    await expect(page.locator('#libri-table thead th.pk-col-series')).toHaveCount(1);
    menu = await openColumnsMenu(page);
    await expect(menu.locator('[data-column-toggle="genre"]')).not.toBeChecked();
    await expect(menu.locator('[data-column-toggle="series"]')).toBeChecked();

    // "Default columns" puts everything back and forgets the choice.
    await page.locator('#columns-reset').click();
    await expect(page.locator('#libri-table thead th.pk-col-genre')).toHaveCount(1);
    await expect(page.locator('#libri-table thead th.pk-col-year')).toHaveCount(1);
    await expect(page.locator('#libri-table thead th.pk-col-series')).toHaveCount(0);
    await expect(menu.locator('[data-column-toggle="genre"]')).toBeChecked();
    await expect(menu.locator('[data-column-toggle="series"]')).not.toBeChecked();
    expect(await page.evaluate((k) => localStorage.getItem(k), PREFS_KEY)).toBeNull();
  });

  test('the Status filter finds reserved and unavailable books', async ({ page }) => {
    await openListOn(page);
    const status = page.locator('#stato_filter');

    await status.selectOption('prenotato');
    await expect(rows(page)).toHaveCount(1, { timeout: 15000 });
    await expect(rowOf(page, 'reserved')).toHaveCount(1);
    // The chip names the status as the menu does.
    const chipText = await page.locator('#active-filters').innerText();
    const optionText = await status.locator('option[value="prenotato"]').innerText();
    expect(chipText).toContain(optionText.trim());

    await status.selectOption('non_disponibile');
    await expect(rows(page)).toHaveCount(2, { timeout: 15000 });
    await expect(rowOf(page, 'wanted')).toHaveCount(1);
    await expect(rowOf(page, 'held-no-copies')).toHaveCount(1);
  });

  test('on a phone the title column stays wide whatever the menu hid', async ({ page }) => {
    // The choice made on a wide screen: Status and Cover off.
    await page.evaluate((k) => localStorage.setItem(k, JSON.stringify({ status: false, cover: false })), PREFS_KEY);
    await page.setViewportSize({ width: 390, height: 844 });
    await openListOn(page);

    const width = 390;
    const info = rowOf(page, 'reserved').locator('td.pk-col-info');
    await expect(info).toBeVisible();
    const box = await info.boundingBox();
    expect(box && box.width).toBeGreaterThan(width * 0.45);
    // The narrow phone set: no media, genre, position, year, copies or series cell shows.
    for (const col of ['media', 'genre', 'position', 'year', 'copies', 'series']) {
      const cells = rowOf(page, 'reserved').locator(`td.pk-col-${col}`);
      if (await cells.count()) await expect(cells).toBeHidden();
    }
    // The row actions stay inside the table.
    const actions = await rowOf(page, 'reserved').locator('td.pk-col-actions').boundingBox();
    expect(actions && actions.x + actions.width).toBeLessThanOrEqual(width);
  });
});
