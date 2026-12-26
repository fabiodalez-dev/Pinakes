// @ts-check
// Multi-volume sets sold with one ISBN (#427), as a librarian and a reader meet
// them: the second volume gets the ISBN of the first, the warning offers to save
// it as another volume, both have their own copies, the ISBN finds both in the
// admin list and in the public search, and each page links to the other volume.
//
// Run: /tmp/run-e2e.sh tests/shared-isbn-427.spec.js --config=tests/playwright.config.js --workers=1
const { test, expect } = require('@playwright/test');
const F = require('./helpers/circulation-fixtures');

test.skip(!F.CONFIGURED, 'E2E credentials not configured');
test.describe.configure({ mode: 'serial' });

const TAG = `SET427${String(Date.now()).slice(-7)}`;
const isbn13 = (() => {
  const twelve = `9790${String(Date.now()).slice(-8)}`;
  const sum = [...twelve].reduce((s, d, i) => s + Number(d) * (i % 2 ? 3 : 1), 0);
  return twelve + String((10 - (sum % 10)) % 10);
})();
const titleOf = (n) => `${TAG} Volume ${n}`;
const idOf = (n) => F.dbInt(`SELECT id FROM libri WHERE titolo=${F.sqlStr(titleOf(n))} AND deleted_at IS NULL`);

test.afterAll(() => {
  const ids = F.dbQuery(`SELECT id FROM libri WHERE titolo LIKE ${F.sqlStr(TAG + '%')}`).split('\n').map(Number);
  F.deleteTitles(ids);
});

/** Fill the new-book form and press save, confirming the question it asks. */
async function submitNewBook(page, n) {
  await page.goto(`${F.BASE}/admin/books/create`);
  await page.fill('#bookForm input[name="titolo"]', titleOf(n));
  await page.fill('#bookForm input[name="isbn13"]', isbn13);
  await page.locator('#bookForm button[type="submit"]').first().click();
  await page.locator('.swal2-confirm').click();
}

test('the warning offers to save another volume of the set', async ({ page }) => {
  await F.loginAsAdmin(page);
  await submitNewBook(page, 1);
  await page.waitForURL(/\/admin\/books\/\d+/); // an ordinary book: saved, no question about sets
  expect(idOf(1)).toBeGreaterThan(0);

  await submitNewBook(page, 2);
  const asVolume = page.locator('#duplicateAsVolume');
  await expect(asVolume).toBeVisible();
  await expect(page.locator('.swal2-popup')).toContainText(titleOf(1));
  await expect(page.locator('.swal2-confirm')).toBeVisible(); // "Aumenta Copie" is still there
  await asVolume.click();
  await page.waitForURL(/\/admin\/books\/\d+/);
  expect(idOf(2)).toBeGreaterThan(0);

  const [own, shared] = F.dbQuery(`SELECT IFNULL(isbn13,'-'), IFNULL(isbn_set,'-') FROM libri WHERE id=${idOf(2)} AND deleted_at IS NULL`).split('\t');
  expect([own, shared]).toEqual(['-', isbn13]);
  expect(F.dbQuery(`SELECT isbn13 FROM libri WHERE id=${idOf(1)} AND deleted_at IS NULL`)).toBe(isbn13);
  for (const n of [1, 2]) {
    expect(F.dbInt(`SELECT COUNT(*) FROM copie WHERE libro_id=${idOf(n)}`), `copies of volume ${n}`).toBe(1);
  }
});

test('the ISBN finds both volumes in the admin list and each record names the other', async ({ page }) => {
  await F.loginAsAdmin(page);
  await page.goto(`${F.BASE}/admin/books`);
  await page.fill('#search_isbn', isbn13);
  await expect(page.locator('tbody')).toContainText(titleOf(1));
  await expect(page.locator('tbody')).toContainText(titleOf(2));

  await page.goto(`${F.BASE}/admin/books/${idOf(1)}`);
  await expect(page.locator(`[data-set-volume="${idOf(2)}"]`)).toContainText(titleOf(2));
  await page.goto(`${F.BASE}/admin/books/${idOf(2)}`);
  await expect(page.locator('[data-isbn-set]')).toHaveText(isbn13);
  await expect(page.locator(`[data-set-volume="${idOf(1)}"]`)).toContainText(titleOf(1));
});

test('editing a volume keeps the ISBN of the set and asks nothing', async ({ page }) => {
  await F.loginAsAdmin(page);
  await page.goto(`${F.BASE}/admin/books/edit/${idOf(2)}`);
  await expect(page.locator('#isbn_set')).toHaveValue(isbn13);
  await page.fill('#bookForm input[name="sottotitolo"]', 'edited');
  await page.locator('#bookForm button[type="submit"]').first().click();
  await page.locator('.swal2-confirm').click();
  await page.waitForURL(new RegExp(`/admin/books/${idOf(2)}(\\D|$)`));
  expect(F.dbQuery(`SELECT IFNULL(sottotitolo,'') FROM libri WHERE id=${idOf(2)} AND deleted_at IS NULL`)).toBe('edited');
  expect(F.dbQuery(`SELECT isbn_set FROM libri WHERE id=${idOf(2)} AND deleted_at IS NULL`)).toBe(isbn13);
});

test('a reader searching the ISBN finds both and goes from one to the other', async ({ page }) => {
  await page.goto(`${F.BASE}/catalogo?q=${isbn13}`);
  await expect(page.locator('body')).toContainText(titleOf(1));
  await page.getByRole('link', { name: titleOf(2) }).first().click();
  await expect(page.locator('[data-isbn-set]')).toHaveText(isbn13);
  await page.locator('#book-set-section').getByRole('link', { name: titleOf(1) }).first().click();
  await expect(page.getByRole('heading', { level: 1, name: titleOf(1) })).toBeVisible();
});
