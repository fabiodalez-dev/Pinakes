// @ts-check
// Issue #555 — a Staff operator lending a book to themselves, as the people involved
// do it. The Staff operator signs in and is refused at the loan desk; the administrator
// ticks "Loans on own account" on the Staff row of /admin/roles; the Staff operator
// then finds the "Me" button and records the loan; the administrator unticks it and
// the refusal is back. A custom role ticked without "Loans management" is refused by
// the roles page. The database only prepares the accounts and the book, and checks
// the result.
const { test, expect } = require('@playwright/test');
const { execFileSync } = require('child_process');

const BASE = process.env.E2E_BASE_URL || 'http://localhost:8081';
test.skip(!process.env.E2E_DB_NAME, 'E2E database required');

function db(sql) {
  const args = ['-u', process.env.E2E_DB_USER || 'root', process.env.E2E_DB_NAME || '', '-N', '-B', '-e', sql];
  if (process.env.E2E_DB_HOST) {
    args.unshift('-h', process.env.E2E_DB_HOST, '-P', process.env.E2E_DB_PORT || '3306');
  } else if (process.env.E2E_DB_SOCKET) args.unshift('-S', process.env.E2E_DB_SOCKET);
  return execFileSync('mysql', args, { encoding: 'utf8', env: { ...process.env, MYSQL_PWD: process.env.E2E_DB_PASS || '' } }).trim();
}

async function signIn(page, email, password) {
  await page.context().clearCookies();
  await page.goto(`${BASE}/admin/dashboard`);
  await page.locator('input[name=email]').fill(email);
  await page.locator('input[name=password]').fill(password);
  await page.locator('button[type=submit]').click();
  await page.waitForURL(u => u.pathname.includes('/admin'), { timeout: 20000 });
}

async function openLoanForm(page) {
  await page.goto(`${BASE}/admin/loans/create`);
  await expect(page.locator('#utente_search')).toBeVisible();
}

async function chooseBook(page, inventory, bookId) {
  await page.fill('#copy_code', inventory);
  await expect.poll(async () => page.locator('#libro_id').inputValue(), { timeout: 8000 }).toBe(String(bookId));
  // No PDF receipt download in the middle of the test.
  await page.locator('#scarica_pdf').uncheck();
}

async function submitLoan(page) {
  await Promise.all([
    page.waitForURL(u => u.toString().includes('created=1') || u.toString().includes('error='), { timeout: 20000 }),
    page.click('form[action$="/admin/loans/create"] button[type="submit"]:not([name="save_and_new"])'),
  ]);
}

const staffOption = () => db("SELECT setting_value FROM system_settings WHERE category='loans' AND setting_key='staff_self_circulation'");

async function setStaffOption(page, on) {
  await page.goto(`${BASE}/admin/roles`);
  const box = page.locator('input[type=checkbox][name=staff_self_circulation]');
  await expect(box).toBeVisible();
  if (on) await box.check(); else await box.uncheck();
  await Promise.all([
    page.waitForURL(u => u.pathname.endsWith('/admin/roles'), { timeout: 20000 }),
    page.locator('.roles-page button[type=submit]').click(),
  ]);
  await expect(page.locator('input[type=checkbox][name=staff_self_circulation]')).toBeChecked({ checked: on });
}

test.describe.serial('Loans on own account (#555)', () => {
  const RUN = Date.now();
  const tag = `selfcirc555${RUN}`;
  const password = `Pk555-${RUN}-x`;
  const people = {};
  const books = [];
  let savedOption = '';

  test.beforeAll(() => {
    savedOption = staffOption();
    db("DELETE FROM system_settings WHERE category='loans' AND setting_key='staff_self_circulation'");
    const hash = execFileSync('php', ['-r', 'echo password_hash($argv[1], PASSWORD_DEFAULT);', password], { encoding: 'utf8' });
    for (const [who, type] of [['admin', 'admin'], ['staff', 'staff']]) {
      const email = `${who}-${tag}@example.test`;
      const id = Number(db(`INSERT INTO utenti (codice_tessera, nome, cognome, email, password, stato, tipo_utente, email_verificata, privacy_accettata) VALUES ('S${who.slice(0, 2)}${RUN % 100000000}', '${who}', 'Selfcirc', '${email}', '${hash}', 'attivo', '${type}', 1, 1); SELECT LAST_INSERT_ID();`));
      people[who] = { id, email };
    }
    for (const n of [1, 2]) {
      const id = Number(db(`INSERT INTO libri (titolo, copie_totali, copie_disponibili, stato, created_at, updated_at) VALUES ('${tag}-${n}', 1, 1, 'disponibile', NOW(), NOW()); SELECT LAST_INSERT_ID();`));
      const inventory = `SC${RUN % 1000000}-${n}`;
      db(`INSERT INTO copie (libro_id, numero_inventario, stato) VALUES (${id}, '${inventory}', 'disponibile')`);
      books.push({ id, inventory });
    }
  });

  test.afterAll(() => {
    const ids = books.map(b => b.id).join(',') || '0';
    const users = Object.values(people).map(p => p.id).join(',') || '0';
    db(`DELETE FROM prestiti WHERE libro_id IN (${ids}) OR utente_id IN (${users})`);
    db(`DELETE FROM copie WHERE libro_id IN (${ids})`);
    db(`DELETE FROM libri WHERE id IN (${ids})`);
    db(`DELETE FROM utenti WHERE id IN (${users})`);
    db(`DELETE FROM ruoli WHERE nome LIKE '${tag}%'`);
    db("DELETE FROM system_settings WHERE category='loans' AND setting_key='staff_self_circulation'");
    if (savedOption !== '') db(`INSERT INTO system_settings (category, setting_key, setting_value) VALUES ('loans', 'staff_self_circulation', '${savedOption}')`);
  });

  test('by default Staff cannot lend to itself and is not offered the "Me" button', async ({ page }) => {
    await signIn(page, people.staff.email, password);
    await openLoanForm(page);
    await expect(page.locator('#utente_me_btn')).toHaveCount(0);

    // Choosing its own account through the search still ends in the refusal.
    await page.fill('#utente_search', people.staff.email);
    await page.waitForTimeout(400);
    const own = page.locator('#utente_suggest .suggestion-item').first();
    await expect(own).toBeVisible({ timeout: 8000 });
    await own.click();
    await expect(page.locator('#utente_id')).toHaveValue(String(people.staff.id));
    await chooseBook(page, books[0].inventory, books[0].id);
    await submitLoan(page);
    expect(page.url()).toContain('error=self_dealing');
    await expect(page.locator('body')).toContainText(/tuo stesso account|your own account|eigenen Kontos|propre compte|din egen konto/i);
    expect(db(`SELECT COUNT(*) FROM prestiti WHERE utente_id=${people.staff.id}`)).toBe('0');
  });

  test('the administrator turns the Staff option on from /admin/roles', async ({ page }) => {
    await signIn(page, people.admin.email, password);
    await setStaffOption(page, true);
    expect(staffOption()).toBe('1');
  });

  test('with the option on, Staff lends to itself with the "Me" button', async ({ page }) => {
    await signIn(page, people.staff.email, password);
    await openLoanForm(page);
    const me = page.locator('#utente_me_btn');
    await expect(me).toBeVisible();
    await me.click();
    await expect(page.locator('#utente_id')).toHaveValue(String(people.staff.id));
    await chooseBook(page, books[0].inventory, books[0].id);
    await submitLoan(page);
    expect(page.url()).toContain('created=1');
    expect(db(`SELECT COUNT(*) FROM prestiti WHERE utente_id=${people.staff.id} AND libro_id=${books[0].id} AND attivo=1`)).toBe('1');
  });

  test('once the administrator turns it off again, Staff is refused', async ({ page }) => {
    await signIn(page, people.admin.email, password);
    await setStaffOption(page, false);
    expect(staffOption()).toBe('0');

    await signIn(page, people.staff.email, password);
    await openLoanForm(page);
    await expect(page.locator('#utente_me_btn')).toHaveCount(0);
    await page.fill('#utente_search', people.staff.email);
    await page.waitForTimeout(400);
    await page.locator('#utente_suggest .suggestion-item').first().click();
    await chooseBook(page, books[1].inventory, books[1].id);
    await submitLoan(page);
    expect(page.url()).toContain('error=self_dealing');
    expect(db(`SELECT COUNT(*) FROM prestiti WHERE utente_id=${people.staff.id} AND libro_id=${books[1].id}`)).toBe('0');
  });

  test('a custom role cannot get "Loans on own account" without "Loans management"', async ({ page }) => {
    await signIn(page, people.admin.email, password);
    await page.goto(`${BASE}/admin/roles`);
    const name = `${tag}-role`;
    await page.locator('#new-role-name').fill(name);
    await page.locator('input[name="new_role[permissions][]"][value="backend.access"]').check();
    await page.locator('input[name="new_role[permissions][]"][value="loans.self"]').check();
    await Promise.all([
      page.waitForURL(u => u.pathname.endsWith('/admin/roles'), { timeout: 20000 }),
      page.locator('.roles-page button[type=submit]').click(),
    ]);
    // The role name only appears in the refusal: the role was not created.
    await expect(page.getByText(name, { exact: false })).toBeVisible();
    expect(db(`SELECT COUNT(*) FROM ruoli WHERE nome='${name}'`)).toBe('0');

    // With "Loans management" too, the role is saved and keeps both boxes.
    await page.locator('#new-role-name').fill(name);
    for (const p of ['backend.access', 'loans.manage', 'loans.self']) {
      await page.locator(`input[name="new_role[permissions][]"][value="${p}"]`).check();
    }
    await Promise.all([
      page.waitForURL(u => u.pathname.endsWith('/admin/roles'), { timeout: 20000 }),
      page.locator('.roles-page button[type=submit]').click(),
    ]);
    expect(JSON.parse(db(`SELECT permessi FROM ruoli WHERE nome='${name}'`))).toEqual(['backend.access', 'loans.manage', 'loans.self']);
  });
});
