// @ts-check
const { test, expect } = require('@playwright/test');
const base = process.env.E2E_BASE_URL || 'http://localhost:8081';

test('shelf follows available width and remembers the chosen density', async ({page}) => {
  await page.setViewportSize({width: 1440, height: 960});
  await page.goto(base + '/catalogo');
  const grid = page.locator('#books-grid');
  await page.click('[data-pk-view="shelf"]');
  const tracks = () => grid.evaluate(g => getComputedStyle(g).gridTemplateColumns.split(' ').length);
  await expect(page.locator('#pk-columns')).toHaveValue('6');
  await expect.poll(tracks).toBe(6);
  await page.selectOption('#pk-columns', '4');
  await page.reload();
  await expect(grid).toHaveClass(/is-shelf/);
  await expect.poll(tracks).toBe(4);
  await page.setViewportSize({width: 390, height: 844});
  await expect.poll(tracks).toBe(2);
  await page.click('[data-pk-view="list"]');
  await expect(page.locator('#pk-columns')).toBeHidden();
  await expect(grid).toHaveClass(/is-list/);
});

test('shelf keeps discs square and images uncropped', async ({page}) => {
  await page.goto(base + '/catalogo');
  await page.click('[data-pk-view="shelf"]');
  const grid = page.locator('#books-grid');
  test.skip(!(await grid.locator('.pk-card').count()), 'empty catalogue');
  const dimensions = await grid.locator('.pk-card .pk-book').evaluateAll(books =>
    books.map(b => ({
      type: b.getAttribute('data-pk-media'),
      width: b.clientWidth, height: b.clientHeight,
      fit: b.querySelector('img') ? getComputedStyle(b.querySelector('img')).objectFit : 'contain'
    })));
  for (const {width, height, type, fit} of dimensions) {
    expect(width).toBeGreaterThan(60);
    if (type === 'disco') expect(Math.abs(width - height)).toBeLessThan(2);
    expect(fit).toBe('contain');
  }
});

test('browse catalog directories and search by name at phone width', async ({page}) => {
  await page.setViewportSize({width:390,height:844});
  await page.goto(base + '/catalogo');
  for (const kind of ['authors','publishers','series']) {
    await page.locator('a[href$="?browse=' + kind + '"]').first().click();
    await expect(page.locator('.pk-dir-nav [aria-current]')).toHaveAttribute('href', new RegExp('browse=' + kind));
    await expect(page.locator('.pk-dir-letters a')).toHaveCount(27);
    expect(await page.evaluate(() => document.body.scrollWidth <= window.innerWidth)).toBe(true);
    await page.locator('.pk-dir input[type=search]').fill('NoMatchZzx70231');
    await page.locator('.pk-dir form button').click();
    await expect(page.locator('.pk-dir-entry')).toHaveCount(0);
    await expect(page.locator('.pk-dir .pk-lead')).toBeVisible();
  }
});
