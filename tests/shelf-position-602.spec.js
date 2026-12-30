// @ts-check
/** The position field of the book form, when another book takes the number (#602). */
const { test, expect: base } = require('@playwright/test');
const { dbQuery } = require('./helpers/plugin-activation');

// The book form is heavy: a throttled local run needs more than the usual wait.
const expect = base.configure({ timeout: 60_000 });
const BASE = process.env.E2E_BASE_URL || process.env.APP_URL || 'http://localhost:8081';
const RUN = Date.now().toString(36).slice(-6).toUpperCase();
const TITLE = `ZZ Position ${RUN}`;
let shelf = 0;
let level = 0;

const position = (title) => dbQuery(`SELECT posizione_progressiva FROM libri WHERE titolo='${title}' AND deleted_at IS NULL`);
const take = (title, number) => dbQuery(`INSERT INTO libri (titolo, copie_totali, copie_disponibili, scaffale_id, mensola_id, posizione_progressiva) VALUES ('${title}', 1, 1, ${shelf}, ${level}, ${number})`);

test.beforeAll(() => {
  dbQuery(`INSERT INTO scaffali (codice, nome, lettera, ordine) VALUES ('Z${RUN}', 'Position test', 'Z', 0)`);
  shelf = Number(dbQuery(`SELECT id FROM scaffali WHERE codice='Z${RUN}'`));
  dbQuery(`INSERT INTO mensole (scaffale_id, numero_livello, ordine) VALUES (${shelf}, 1, 1)`);
  level = Number(dbQuery(`SELECT id FROM mensole WHERE scaffale_id=${shelf}`));
});

test.afterAll(() => {
  const books = `SELECT id FROM (SELECT id FROM libri WHERE titolo LIKE '${TITLE}%') x`;
  dbQuery(`DELETE FROM copie WHERE libro_id IN (${books})`);
  dbQuery(`DELETE FROM libri WHERE titolo LIKE '${TITLE}%'`);
  dbQuery(`DELETE FROM mensole WHERE scaffale_id=${shelf}`);
  dbQuery(`DELETE FROM scaffali WHERE id=${shelf}`);
});

test('a suggested number moves on, a typed one is refused and the form keeps what was written', async ({ page }) => {
  await page.goto(`${BASE}/admin/dashboard`);
  if (await page.locator('input[name="password"]').isVisible()) {
    await page.fill('input[name="email"]', process.env.E2E_ADMIN_EMAIL || '');
    await page.fill('input[name="password"]', process.env.E2E_ADMIN_PASS || '');
    await Promise.all([page.waitForURL(/\/admin\//), page.locator('button[type="submit"]').first().click()]);
  }
  const field = page.locator('#posizione_progressiva_input');
  const open = async (title) => {
    await page.goto(`${BASE}/admin/books/create`);
    await page.fill('#titolo', title);
    await page.selectOption('#scaffale_id', String(shelf));
    await page.selectOption('#mensola_select', String(level));
  };
  const save = async () => {
    await page.locator('#bookForm button[type="submit"]').first().click();
    await expect(page.locator('.swal2-popup.swal2-icon-question')).toBeVisible();
    await page.locator('.swal2-confirm').click();
  };

  await open(`${TITLE} suggested`);
  await expect(field).toHaveValue('1');
  take(`${TITLE} faster`, 1); // another operator, while this form is open
  await save();
  await expect.poll(() => position(`${TITLE} suggested`)).toBe('2');
  // The row exists before the browser has moved on to the book: opening the next form now would abort one of the two.
  await page.waitForURL((url) => !url.pathname.endsWith('/create'), { timeout: 60000 });

  await open(`${TITLE} typed`);
  await expect(field).toHaveValue('3');
  await field.fill('1');
  await save();
  await expect(page.locator('.swal2-popup')).toContainText(`${TITLE} faster`);
  expect(position(`${TITLE} typed`)).toBe('');
  await page.locator('.swal2-confirm').click();
  await expect(page.locator('.swal2-popup')).toHaveCount(0);
  await expect(page.locator('#titolo')).toHaveValue(`${TITLE} typed`);
  await field.fill('7');
  await save();
  await expect.poll(() => position(`${TITLE} typed`)).toBe('7');
});
