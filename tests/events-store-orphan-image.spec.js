// @ts-check
//
// Creating or editing an event that the server refuses must not leave its new
// image behind.
//
// EventsController::store() saved the uploaded image before it looked at the
// other fields. When one of them was refused (an empty title, a bad date, a
// time like 25:00) it returned to the form without writing a row, and the file
// stayed in public/uploads/events/ with nothing pointing at it: every retry
// added one more. update() already removed the new file on the same path.
//
// Refusals come from the form (a time like 25:00, a date like 2026-02-31) and
// from the database (a title longer than its column). The control case
// creates a valid event with the same image, so the refused cases cannot pass
// just because the upload never worked.
//
// Run:
//   /tmp/run-e2e.sh tests/events-store-orphan-image.spec.js \
//     --config=tests/playwright.config.js --workers=1

const { test, expect } = require('@playwright/test');
const { execFileSync } = require('child_process');
const fs = require('fs');
const path = require('path');

const BASE = process.env.E2E_BASE_URL || process.env.APP_URL || 'http://localhost:8081';
const ROOT = process.env.E2E_INSTALL_ROOT || path.resolve(__dirname, '..');
const UPLOADS = path.join(ROOT, 'public', 'uploads', 'events');
const RUN_ID = Date.now().toString(36);
const TITLE = `ZZORPHAN ${RUN_ID}`;

// 1x1 JPEG.
const JPEG = Buffer.from(
  '/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAAEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQH/2wBDAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQH/wAARCAABAAEDASIAAhEBAxEB/8QAFQABAQAAAAAAAAAAAAAAAAAAAAr/xAAUEAEAAAAAAAAAAAAAAAAAAAAA/8QAFAEBAAAAAAAAAAAAAAAAAAAAAP/EABQRAQAAAAAAAAAAAAAAAAAAAAD/2gAMAwEAAhEDEQA/AKpgB//Z',
  'base64',
);

function db(sql) {
  const args = ['-u', process.env.E2E_DB_USER, process.env.E2E_DB_NAME, '-N', '-B', '-e', sql];
  if (process.env.E2E_DB_SOCKET) args.unshift('-S', process.env.E2E_DB_SOCKET);
  else if (process.env.E2E_DB_HOST) args.unshift('-h', process.env.E2E_DB_HOST, '-P', String(process.env.E2E_DB_PORT || 3306));
  return execFileSync('mysql', args, { encoding: 'utf8', env: { ...process.env, MYSQL_PWD: process.env.E2E_DB_PASS } }).trim();
}

const uploadedFiles = () => (fs.existsSync(UPLOADS) ? fs.readdirSync(UPLOADS).filter(f => f.startsWith('event_')) : []);

async function login(page) {
  await page.goto(BASE + '/admin/dashboard');
  if (await page.locator('input[name=email]').isVisible()) {
    await page.locator('input[name=email]').fill(process.env.E2E_ADMIN_EMAIL);
    await page.locator('input[name=password]').fill(process.env.E2E_ADMIN_PASS);
    await page.locator('button[type=submit]').click();
    await page.waitForURL(u => !u.pathname.includes('accedi') && !u.pathname.includes('login'));
  }
}

/** Fill the create form as the date and time pickers would, attach the image, submit. */
async function submitCreate(page, { title, date, time }) {
  await page.goto(BASE + '/admin/cms/events/create');
  await page.locator('input[name="title"]').fill(title);
  await page.evaluate(({ date, time }) => {
    document.querySelector('input[name="event_date"]').value = date;
    document.querySelector('input[name="event_time"]').value = time;
  }, { date, time });
  await page.setInputFiles('input[name="featured_image"]', { name: 'orphan-test.jpg', mimeType: 'image/jpeg', buffer: JPEG });
  const [post] = await Promise.all([
    page.waitForResponse(r => r.request().method() === 'POST' && /\/admin\/cms\/events$/.test(new URL(r.url()).pathname), { timeout: 15000 }),
    page.locator('form button[type="submit"]').last().click(),
  ]);
  await page.waitForLoadState('domcontentloaded');
  return post.status();
}

test.describe.serial('An event the server refuses leaves no image behind', () => {
  test.beforeAll(() => {
    const missing = ['E2E_ADMIN_EMAIL', 'E2E_ADMIN_PASS', 'E2E_DB_USER', 'E2E_DB_NAME', 'E2E_DB_PASS'].filter(n => !process.env[n]);
    if (missing.length) throw new Error(`Run with /tmp/run-e2e.sh — missing: ${missing.join(', ')}`);
  });

  test.afterAll(() => {
    // Scoped cleanup: the control event and the file it owns. The rows go
    // first: the web server owns the file, so in CI removing it can be refused,
    // and an event left behind shows up in the sitemap other specs read.
    const images = db(`SELECT COALESCE(featured_image, '') FROM events WHERE title LIKE 'ZZORPHAN ${RUN_ID}%'`);
    db(`DELETE FROM events WHERE title LIKE 'ZZORPHAN ${RUN_ID}%'`);
    for (const rel of images.split('\n').filter(Boolean)) {
      const name = path.basename(rel);
      if (!rel.startsWith('/uploads/events/') || !name.startsWith('event_')) continue;
      try {
        fs.rmSync(path.join(UPLOADS, name), { force: true });
      } catch (e) { console.warn(`Test image not removed: ${e.message}`); }
    }
  });

  test('an out-of-range time is refused and its image is removed', async ({ page }) => {
    await login(page);
    const before = uploadedFiles();

    await submitCreate(page, { title: TITLE + ' refused', date: '2030-05-10', time: '25:00' });

    expect(page.url(), 'the form comes back').toContain('/admin/cms/events/create');
    expect(db(`SELECT COUNT(*) FROM events WHERE title LIKE 'ZZORPHAN ${RUN_ID}%'`), 'no row is written').toBe('0');
    expect(uploadedFiles().filter(f => !before.includes(f)), 'no new file stays in uploads/events').toEqual([]);
  });

  test('a date that does not exist is refused by the form, not by the database', async ({ page }) => {
    // 2026-02-31 matched the YYYY-MM-DD pattern. Strict SQL then refused the
    // INSERT with an exception: an error 500, and the image stayed on disk.
    await login(page);
    const before = uploadedFiles();

    await submitCreate(page, { title: TITLE + ' bad date', date: '2026-02-31', time: '18:30' });

    expect(page.url(), 'the form comes back with its message').toContain('/admin/cms/events/create');
    expect(db(`SELECT COUNT(*) FROM events WHERE title LIKE 'ZZORPHAN ${RUN_ID}%'`), 'no row is written').toBe('0');
    expect(uploadedFiles().filter(f => !before.includes(f)), 'no new file stays in uploads/events').toEqual([]);
  });

  test('a write the database refuses removes the image and answers with the message', async ({ page }) => {
    // Nothing in the form limits the title, and the column holds 255
    // characters: strict SQL refuses the INSERT with an exception. It used to
    // reach the user as an error 500 and keep the image; it is now handled
    // like any failed write.
    await login(page);
    const before = uploadedFiles();

    const status = await submitCreate(page, { title: TITLE + ' ' + 'x'.repeat(300), date: '2030-05-10', time: '18:30' });

    expect(status, 'a redirect with the message, not an error 500').toBe(302);
    expect(db(`SELECT COUNT(*) FROM events WHERE title LIKE 'ZZORPHAN ${RUN_ID}%'`), 'no row is written').toBe('0');
    expect(uploadedFiles().filter(f => !before.includes(f)), 'no new file stays in uploads/events').toEqual([]);
  });

  test('an edit the database refuses keeps the event and removes the new image', async ({ page }) => {
    await login(page);
    db(`INSERT INTO events (title, slug, event_date, is_active, content) VALUES ('${TITLE} edit', 'zzorphan-${RUN_ID}-edit', '2030-05-11', 1, '<p>x</p>')`);
    const id = db(`SELECT id FROM events WHERE slug='zzorphan-${RUN_ID}-edit'`);
    const before = uploadedFiles();

    await page.goto(`${BASE}/admin/cms/events/edit/${id}`);
    await page.locator('input[name="title"]').fill(TITLE + ' edit ' + 'x'.repeat(300));
    await page.setInputFiles('input[name="featured_image"]', { name: 'orphan-test.jpg', mimeType: 'image/jpeg', buffer: JPEG });
    const [post] = await Promise.all([
      page.waitForResponse(r => r.request().method() === 'POST' && new URL(r.url()).pathname.endsWith(`/admin/cms/events/update/${id}`), { timeout: 15000 }),
      page.locator('form button[type="submit"]').last().click(),
    ]);

    expect(post.status(), 'a redirect with the message, not an error 500').toBe(302);
    expect(db(`SELECT title FROM events WHERE id=${id}`), 'the event keeps its title').toBe(`${TITLE} edit`);
    expect(db(`SELECT COALESCE(featured_image, '') FROM events WHERE id=${id}`), 'and no image').toBe('');
    expect(uploadedFiles().filter(f => !before.includes(f)), 'no new file stays in uploads/events').toEqual([]);
  });

  test('control: the same image on a valid event is kept and referenced', async ({ page }) => {
    await login(page);
    const before = uploadedFiles();

    await submitCreate(page, { title: TITLE + ' kept', date: '2030-05-10', time: '18:30' });

    const image = db(`SELECT featured_image FROM events WHERE title='${TITLE} kept'`);
    expect(image, 'the event is created with its image').toMatch(/^\/uploads\/events\/event_/);
    const added = uploadedFiles().filter(f => !before.includes(f));
    expect(added, 'exactly the referenced file is added').toEqual([path.basename(image)]);
  });
});
