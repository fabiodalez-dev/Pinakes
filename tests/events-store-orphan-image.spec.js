// @ts-check
//
// Creating an event that the server refuses must not leave its image behind.
//
// EventsController::store() saved the uploaded image before it looked at the
// other fields. When one of them was refused (an empty title, a bad date, a
// time like 25:00) it returned to the form without writing a row, and the file
// stayed in public/uploads/events/ with nothing pointing at it: every retry
// added one more. update() already removed the new file on the same path.
//
// The control case creates a valid event with the same image, so the refused
// case cannot pass just because the upload never worked.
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
  await Promise.all([
    page.waitForURL(/\/admin\/cms\/events(\/create)?(\?|$)/, { timeout: 15000 }),
    page.locator('form button[type="submit"]').last().click(),
  ]);
}

test.describe.serial('Event creation refused by the server leaves no image behind', () => {
  test.beforeAll(() => {
    const missing = ['E2E_ADMIN_EMAIL', 'E2E_ADMIN_PASS', 'E2E_DB_USER', 'E2E_DB_NAME', 'E2E_DB_PASS'].filter(n => !process.env[n]);
    if (missing.length) throw new Error(`Run with /tmp/run-e2e.sh — missing: ${missing.join(', ')}`);
  });

  test.afterAll(() => {
    // Scoped cleanup: the control event and the file it owns.
    try {
      const image = db(`SELECT featured_image FROM events WHERE title LIKE 'ZZORPHAN ${RUN_ID}%'`);
      for (const rel of image.split('\n').filter(Boolean)) {
        const name = path.basename(rel);
        if (rel.startsWith('/uploads/events/') && name.startsWith('event_')) fs.rmSync(path.join(UPLOADS, name), { force: true });
      }
      db(`DELETE FROM events WHERE title LIKE 'ZZORPHAN ${RUN_ID}%'`);
    } catch (e) { console.error('Scoped cleanup failed:', e.message); }
  });

  test('an out-of-range time is refused and its image is removed', async ({ page }) => {
    await login(page);
    const before = uploadedFiles();

    await submitCreate(page, { title: TITLE + ' refused', date: '2030-05-10', time: '25:00' });

    expect(page.url(), 'the form comes back').toContain('/admin/cms/events/create');
    expect(db(`SELECT COUNT(*) FROM events WHERE title LIKE 'ZZORPHAN ${RUN_ID}%'`), 'no row is written').toBe('0');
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
