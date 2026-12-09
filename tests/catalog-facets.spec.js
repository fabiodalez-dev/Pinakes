// @ts-check
// Catalog facet tests against the dev catalog (/catalogo). No login
// required. Read-only except test 20, which seeds and removes its own genre,
// subgenre and book when the E2E database is configured. Run via:
//   /tmp/run-e2e.sh tests/catalog-facets.spec.js \
//     --config=tests/playwright.config.js --workers=1

const { test, expect } = require('@playwright/test');
test.describe.configure({ mode: 'serial' });

const F = require('./helpers/circulation-fixtures');
const { flushCache } = require('./helpers/flush-cache');

const BASE = process.env.E2E_BASE_URL || 'http://localhost:8081';

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

/** Fetch /api/catalogo (optionally with extra params) from inside the page. */
function apiCatalog(page, params = {}) {
  return page.evaluate(async ({ base, params }) => {
    const qs = new URLSearchParams(params).toString();
    const url = base + '/api/catalogo' + (qs ? '?' + qs : '');
    const r = await fetch(url);
    return r.json();
  }, { base: BASE, params });
}

/** Call updateFilter() inside the page JS and wait for the grid reload. */
async function applyFilter(page, key, value) {
  await page.evaluate(
    ({ k, v }) => window.updateFilter(k, v),
    { k: key, v: value }
  );
  // Wait for the loading overlay to disappear and the grid to come back.
  await page.waitForFunction(
    () => {
      const loading = document.getElementById('loading-state');
      const grid = document.getElementById('books-grid');
      return (
        loading && loading.style.display === 'none' &&
        grid && grid.style.display !== 'none'
      );
    },
    null,
    { timeout: 15000 }
  );
}

/** Same as applyFilter but the grid may end up empty (empty-state visible). */
async function applyFilterMaybeEmpty(page, key, value) {
  await page.evaluate(
    ({ k, v }) => window.updateFilter(k, v),
    { k: key, v: value }
  );
  await page.waitForFunction(
    () => {
      const loading = document.getElementById('loading-state');
      const grid = document.getElementById('books-grid');
      const empty = document.getElementById('empty-state');
      const loadingGone = loading && loading.style.display === 'none';
      const gridBack = grid && grid.style.display !== 'none';
      const emptyShown = empty && empty.style.display !== 'none';
      return loadingGone && (gridBack || emptyShown);
    },
    null,
    { timeout: 15000 }
  );
}

// ---------------------------------------------------------------------------
// Suite
// ---------------------------------------------------------------------------

test.describe('Catalog facets', () => {
  let page;
  // Discovered from the API before individual tests run.
  let topPublisherName = '';
  let topAuthorId = 0;
  let topAuthorName = '';
  let hasTipoMedia = false;

  test.beforeAll(async ({ browser }) => {
    page = await browser.newPage();

    // Load the catalog page first so the JS environment is alive.
    await page.goto(`${BASE}/catalogo`, { waitUntil: 'networkidle', timeout: 30000 });

    // Fetch the API once to discover filter data.
    const data = await apiCatalog(page);
    expect(data).toHaveProperty('filter_options');
    const fo = data.filter_options;

    // Discover the top publisher (most books).
    if (fo.editori && fo.editori.length > 0) {
      const sorted = [...fo.editori].sort((a, b) => (b.cnt ?? 0) - (a.cnt ?? 0));
      topPublisherName = sorted[0].nome;
    }

    // Discover an author with cnt > 0.
    if (fo.autori && fo.autori.length > 0) {
      const withCount = fo.autori.filter(a => (a.cnt ?? 0) > 0);
      if (withCount.length > 0) {
        topAuthorId = withCount[0].id;
        topAuthorName = withCount[0].nome;
      }
    }

    hasTipoMedia = Array.isArray(fo.media_types) && fo.media_types.length > 0;
  });

  test.afterAll(async () => {
    await page?.close();
  });

  // -------------------------------------------------------------------------
  // 1. Sidebar + grid render on initial load
  // -------------------------------------------------------------------------
  test('1. Catalog page renders filter sidebar and book grid', async () => {
    await page.goto(`${BASE}/catalogo`, { waitUntil: 'networkidle', timeout: 30000 });

    // Filter sidebar is present.
    await expect(page.locator('.filters-panel')).toBeVisible({ timeout: 10000 });

    // Books grid contains at least one card.
    const grid = page.locator('#books-grid');
    await expect(grid).toBeVisible({ timeout: 10000 });
    const cards = grid.locator('.book-card');
    await expect(cards.first()).toBeVisible({ timeout: 10000 });
  });

  // -------------------------------------------------------------------------
  // 2. API response shape — filter_options fields
  // -------------------------------------------------------------------------
  test('2. /api/catalogo returns expected filter_options shape', async () => {
    const data = await apiCatalog(page);
    const fo = data.filter_options;

    // Required existing fields.
    expect(Array.isArray(fo.generi)).toBe(true);
    expect(Array.isArray(fo.editori)).toBe(true);
    expect(fo.availability_stats).toBeDefined();
    expect(typeof fo.availability_stats.total).toBe('number');

    // New fields introduced with the extended backend contract.
    expect(Array.isArray(fo.autori)).toBe(true);
    expect(Array.isArray(fo.media_types)).toBe(true);
    expect(fo.anno_bounds).toBeDefined();
    expect(typeof fo.anno_bounds.min).toBe('number');
    expect(typeof fo.anno_bounds.max).toBe('number');
    expect(fo.suppress).toBeDefined();
    expect(typeof fo.suppress.editore).toBe('boolean');
    expect(typeof fo.suppress.autore).toBe('boolean');
    expect(typeof fo.suppress.tipo_media).toBe('boolean');
    expect(typeof fo.suppress.anno).toBe('boolean');
  });

  // -------------------------------------------------------------------------
  // 3. Author facet — autori entries have id, nome, cnt
  // -------------------------------------------------------------------------
  test('3. autori facet entries have id, nome and cnt > 0', async () => {
    const data = await apiCatalog(page);
    const autori = data.filter_options.autori;
    expect(autori.length).toBeGreaterThan(0);
    for (const a of autori) {
      expect(typeof a.id).toBe('number');
      expect(typeof a.nome).toBe('string');
      expect(a.cnt).toBeGreaterThan(0);
    }
  });

  // -------------------------------------------------------------------------
  // 4. media_types facet — each entry has value, label, icon, cnt
  // -------------------------------------------------------------------------
  test('4. media_types facet entries carry a count badge', async () => {
    test.skip(!hasTipoMedia, 'No tipo_media data in this catalog');
    const data = await apiCatalog(page);
    const mt = data.filter_options.media_types;
    expect(mt.length).toBeGreaterThan(0);
    for (const m of mt) {
      expect(typeof m.value).toBe('string');
      expect(typeof m.label).toBe('string');
      expect(typeof m.icon).toBe('string');
      expect(m.cnt).toBeGreaterThan(0);
    }
  });

  // -------------------------------------------------------------------------
  // 5. Publisher filter — selecting filters the grid and adds a chip
  // -------------------------------------------------------------------------
  test('5. Selecting a publisher filters the grid and shows an active-filter chip', async () => {
    test.skip(!topPublisherName, 'No publisher data available in this catalog');

    await page.goto(`${BASE}/catalogo`, { waitUntil: 'networkidle', timeout: 30000 });

    // Count books before filter.
    const totalBefore = await page.evaluate(() => {
      const el = document.getElementById('total-count');
      return el ? parseInt(el.textContent.replace(/\D/g, ''), 10) : 0;
    });

    // Apply publisher filter via updateFilter().
    await applyFilterMaybeEmpty(page, 'editore', topPublisherName);

    // #active-filters becomes visible.
    const activeFilters = page.locator('#active-filters');
    await expect(activeFilters).toBeVisible({ timeout: 10000 });

    // At least one .filter-tag is visible inside #active-filters.
    const chips = activeFilters.locator('.filter-tag');
    await expect(chips.first()).toBeVisible({ timeout: 5000 });

    // The chip text contains the publisher name or the label "Editore".
    const chipText = await chips.first().textContent();
    expect(chipText).toMatch(/editore|Editore|publisher/i);

    // Book count changed (filtered subset is different from total).
    const totalAfter = await page.evaluate(() => {
      const el = document.getElementById('total-count');
      return el ? parseInt(el.textContent.replace(/\D/g, ''), 10) : 0;
    });
    // Either fewer books are shown, or all books belong to that publisher.
    expect(totalAfter).toBeGreaterThanOrEqual(0);
    expect(totalAfter).toBeLessThanOrEqual(totalBefore);
  });

  // -------------------------------------------------------------------------
  // 6. Removing the publisher chip clears the filter
  // -------------------------------------------------------------------------
  test('6. Removing the publisher chip clears the filter', async () => {
    test.skip(!topPublisherName, 'No publisher data available in this catalog');

    // Start from a filtered state (publisher selected).
    await page.goto(`${BASE}/catalogo`, { waitUntil: 'networkidle', timeout: 30000 });
    await applyFilterMaybeEmpty(page, 'editore', topPublisherName);

    const activeFilters = page.locator('#active-filters');
    await expect(activeFilters).toBeVisible({ timeout: 10000 });

    // Click the × on the chip to remove the filter.
    const removeBtn = activeFilters.locator('.filter-tag-remove').first();
    await removeBtn.click();

    // #active-filters should hide (no active filters remaining).
    await expect(activeFilters).toBeHidden({ timeout: 10000 });

    // Grid is visible again.
    await expect(page.locator('#books-grid')).toBeVisible({ timeout: 10000 });
  });

  // -------------------------------------------------------------------------
  // 7. Author filter — applying autore_id filters the grid
  // -------------------------------------------------------------------------
  test('7. Applying autore_id filter reduces the grid and adds a chip', async () => {
    test.skip(!topAuthorId, 'No author with cnt > 0 found in this catalog');

    await page.goto(`${BASE}/catalogo`, { waitUntil: 'networkidle', timeout: 30000 });

    const totalBefore = await page.evaluate(() => {
      const el = document.getElementById('total-count');
      return el ? parseInt(el.textContent.replace(/\D/g, ''), 10) : 0;
    });

    await applyFilterMaybeEmpty(page, 'autore_id', topAuthorId);

    // Active-filters chip appears.
    const activeFilters = page.locator('#active-filters');
    await expect(activeFilters).toBeVisible({ timeout: 10000 });
    await expect(activeFilters.locator('.filter-tag').first()).toBeVisible({ timeout: 5000 });

    // Filtered book count is ≤ total.
    const totalAfter = await page.evaluate(() => {
      const el = document.getElementById('total-count');
      return el ? parseInt(el.textContent.replace(/\D/g, ''), 10) : 0;
    });
    expect(totalAfter).toBeLessThanOrEqual(totalBefore);
    expect(totalAfter).toBeGreaterThanOrEqual(0);
  });

  // -------------------------------------------------------------------------
  // 8. API suppress flag: when a facet has ≤1 value, suppress flag is true
  // -------------------------------------------------------------------------
  test('8. API suppress.editore is true when only one publisher is reachable', async () => {
    test.skip(!topPublisherName, 'No publisher data available in this catalog');

    // Fetch API with the publisher already selected.
    const data = await apiCatalog(page, { editore: topPublisherName });
    const suppress = data.filter_options.suppress;

    // After filtering to one publisher, the editori facet should have ≤1
    // reachable value, so suppress.editore === true.
    if (data.filter_options.editori.length <= 1) {
      expect(suppress.editore).toBe(true);
    }
    // If there are multiple publishers even after the filter (cross-author),
    // the flag may legitimately be false — just check it's a boolean.
    expect(typeof suppress.editore).toBe('boolean');
  });

  // -------------------------------------------------------------------------
  // 9. API suppress.autore — same semantics for author facet
  // -------------------------------------------------------------------------
  test('9. API suppress.autore is a boolean reflecting ≤1 reachable author', async () => {
    test.skip(!topAuthorId, 'No author data available in this catalog');

    const data = await apiCatalog(page, { autore_id: String(topAuthorId) });
    expect(typeof data.filter_options.suppress.autore).toBe('boolean');

    // Cross-check: suppress flag agrees with the returned autori array length.
    const autoriCount = data.filter_options.autori.length;
    if (autoriCount <= 1) {
      expect(data.filter_options.suppress.autore).toBe(true);
    } else {
      expect(data.filter_options.suppress.autore).toBe(false);
    }
  });

  // -------------------------------------------------------------------------
  // 10. anno_bounds — real year range from the current result set
  // -------------------------------------------------------------------------
  test('10. anno_bounds reflects the real year range of results', async () => {
    const data = await apiCatalog(page);
    const ab = data.filter_options.anno_bounds;
    // min ≤ max (or both 0 if no books have a year).
    if (ab.min > 0 || ab.max > 0) {
      expect(ab.min).toBeLessThanOrEqual(ab.max);
      expect(ab.distinct).toBeGreaterThanOrEqual(1);
    } else {
      expect(ab.distinct).toBe(0);
    }
  });

  // -------------------------------------------------------------------------
  // 11. clearAllFilters resets the catalogue with one AJAX request (#461)
  // -------------------------------------------------------------------------
  test('11. clearAllFilters() resets controls without reloading the document', async () => {
    await page.goto(`${BASE}/catalogo`, { waitUntil: 'networkidle', timeout: 30000 });

    // Apply a filter first so there is something to clear.
    if (topPublisherName) {
      await applyFilterMaybeEmpty(page, 'editore', topPublisherName);
    }

    await page.evaluate(() => {
      window.__clearMarker = 'same document';
      document.getElementById('search-input').value = 'pending search';
      window.debounceSearch('pending search');
      document.querySelector('[data-pk-filter-list="publishers-filter"]').value = 'finder';
    });
    const response = page.waitForResponse(r => new URL(r.url()).pathname.endsWith('/api/catalogo'));
    await page.evaluate(() => window.clearAllFilters());
    await response;
    await expect(page.locator('#loading-state')).toBeHidden();
    // The pending search must not reinstate a filter after the reset.
    await page.waitForTimeout(400);
    expect(await page.evaluate(() => window.__clearMarker)).toBe('same document');
    await expect(page.locator('#search-input')).toHaveValue('');
    await expect(page.locator('[data-pk-filter-list="publishers-filter"]')).toHaveValue('');
    await expect(page.locator('#sort-select')).toHaveValue('newest');
    await expect(page.locator('#active-filters')).toBeHidden();

    // URL should have no query string.
    const url = new URL(page.url());
    expect(url.search).toBe('');
    expect(url.pathname).toMatch(/\/catalogo/);

    // The grid is visible after the AJAX refresh.
    await expect(page.locator('#books-grid')).toBeVisible({ timeout: 10000 });
  });

  // -------------------------------------------------------------------------
  // 12. count-badge elements are visible in the publisher list
  // -------------------------------------------------------------------------
  test('12. Publisher filter-option items each show a count-badge', async () => {
    await page.goto(`${BASE}/catalogo`, { waitUntil: 'networkidle', timeout: 30000 });

    const publisherOptions = page.locator('#publishers-filter .filter-option');
    const count = await publisherOptions.count();

    if (count === 0) {
      // No publishers in this catalog — acceptable.
      return;
    }

    // Each publisher item should have a .count-badge child.
    const badgesCount = await page.locator('#publishers-filter .filter-option .count-badge').count();
    expect(badgesCount).toBeGreaterThan(0);
    expect(badgesCount).toBe(count);

    // Each badge should show a positive integer.
    const firstBadge = page.locator('#publishers-filter .filter-option .count-badge').first();
    const badgeText = await firstBadge.textContent();
    expect(parseInt(badgeText ?? '0', 10)).toBeGreaterThan(0);
  });

  test('13. Year slider reloads once on commit and does not animate refreshed books', async () => {
    await page.goto(`${BASE}/catalogo`, { waitUntil: 'networkidle', timeout: 30000 });

    let catalogRequests = 0;
    const countCatalogRequest = request => {
      if (new URL(request.url()).pathname.endsWith('/api/catalogo')) {
        catalogRequests += 1;
      }
    };
    page.on('request', countCatalogRequest);

    const canMove = await page.evaluate(() => {
      const slider = document.getElementById('year-max');
      if (!slider || Number(slider.max) <= Number(slider.min)) return false;

      const start = Number(slider.max);
      [start - 1, start - 2, start - 3].forEach(value => {
        slider.value = String(Math.max(Number(slider.min), value));
        slider.dispatchEvent(new Event('input', { bubbles: true }));
      });
      return true;
    });

    if (!canMove) {
      page.off('request', countCatalogRequest);
      test.skip(true, 'Catalog has no movable year range');
    }

    await page.waitForTimeout(250);
    expect(catalogRequests).toBe(0);

    await page.evaluate(() => {
      document.getElementById('year-max').dispatchEvent(new Event('change', { bubbles: true }));
    });
    await page.waitForFunction(() => {
      const loading = document.getElementById('loading-state');
      return loading && loading.style.display === 'none';
    }, null, { timeout: 15000 });

    expect(catalogRequests).toBe(1);
    await expect(page.locator('#books-grid')).not.toHaveClass(/fade-in/);
    await expect(page.locator('#books-grid .book-card').first()).not.toHaveClass(/fade-in/);
    page.off('request', countCatalogRequest);
  });

  // -------------------------------------------------------------------------
  // 15. A facet list that is cut off says so
  //
  // Reported from a live library: the authors list stopped mid-alphabet with
  // ninety-two names still inside it, with no rule, no fade and a scrollbar the
  // platform only paints on hover. It read as a finished list, which made the
  // short facet below it look broken rather than short. The cue is set from JS
  // because CSS cannot ask whether a box overflows, so it is worth asserting
  // that it is set, cleared at the bottom, and never put on a collapsed pill.
  // -------------------------------------------------------------------------
  test('15. An overflowing facet list carries a scroll cue that clears at the bottom', async () => {
    await page.goto(`${BASE}/catalogo`, { waitUntil: 'networkidle', timeout: 30000 });

    const states = await page.evaluate(() => {
      // Put the sidebar somewhere a list can actually be measured first.
      // applySuppression() sets display:none on a facet with one reachable
      // value or fewer, and the phone breakpoint closes the whole panel;
      // both report zero for every metric there is, which is neither the
      // clean shape nor the overflowing one. Which facets a catalogue
      // suppresses is a property of its holdings, so the test stops
      // depending on it rather than hoping.
      const content = document.getElementById('catalog-filters-content');
      if (content) { content.hidden = false; }
      document.querySelectorAll('[id$="-filter-section"]').forEach((section) => {
        section.style.display = '';
      });
      const list = Array.from(document.querySelectorAll('.filter-options:not(.facet-is-collapsed)'))
        .find((el) => el.clientHeight > 0 && el.firstElementChild);
      if (!list) { return { laidOut: false }; }
      const cue = () => ({
        marked: list.classList.contains('facet-has-more'),
        faded: getComputedStyle(list).maskImage !== 'none'
              || getComputedStyle(list).webkitMaskImage !== 'none',
      });
      // Both shapes are built here instead of being read off the page. How
      // many authors the catalogue happens to hold is a property of the
      // seed, not of the behaviour under test: a library with four of them
      // overflows nothing, and an assertion resting on that is asserting
      // the fixture. The clones are removed before the function returns.
      // The counter is not decoration: a grow-until-it-fits loop against a
      // layout metric that cannot grow never ends, and a test that hangs
      // costs the whole shard rather than reporting one red line.
      const padding = [];
      let guard = 0;
      while (list.scrollHeight < 240 && guard < 60) {
        const clone = list.firstElementChild.cloneNode(true);
        list.appendChild(clone);
        padding.push(clone);
        guard += 1;
      }
      const out = { laidOut: true, paddedTo: list.scrollHeight };
      // Taller than its own content: nothing is hidden, so nothing is said.
      list.style.maxHeight = `${list.scrollHeight + 64}px`;
      window.markScrollableFacets();
      out.short = cue();
      // Shorter than its own content: the shape the real authors list has.
      list.style.maxHeight = '60px';
      out.overflowBy = list.scrollHeight - list.clientHeight;
      window.markScrollableFacets();
      out.overflowing = cue();
      list.scrollTop = list.scrollHeight;
      list.dispatchEvent(new Event('scroll'));
      out.atBottom = cue();
      list.scrollTop = 0;
      list.dispatchEvent(new Event('scroll'));
      out.backAtTop = cue();
      list.style.maxHeight = '';
      padding.forEach((clone) => clone.remove());
      window.markScrollableFacets();
      out.closingRule = getComputedStyle(list).borderBottomWidth;
      return out;
    });

    expect(states, '.filter-options must exist on the catalog page').not.toBeNull();
    expect(states.laidOut, 'at least one facet list must be laid out to measure').toBe(true);
    expect(states.paddedTo, 'the test must be able to build a list taller than its box')
      .toBeGreaterThanOrEqual(240);
    expect(states.overflowBy, 'the overflowing shape must really overflow').toBeGreaterThan(0);
    expect(states.short.marked, 'a list with nothing hidden gets no cue').toBe(false);
    expect(states.overflowing.marked, 'a list with content below the fold is marked').toBe(true);
    expect(states.overflowing.faded, 'and the mark actually fades the last line').toBe(true);
    expect(states.atBottom.marked, 'scrolled to the bottom the cue clears').toBe(false);
    expect(states.backAtTop.marked, 'and comes back on the way up').toBe(true);
    expect(states.closingRule, 'every open list is closed by a rule').not.toBe('0px');
  });

  // -------------------------------------------------------------------------
  // 16. A collapsed facet is a pill, not a list: no rule, no fade, no scrollbar
  // -------------------------------------------------------------------------
  test('16. A collapsed facet carries neither the closing rule nor the fade', async () => {
    await page.goto(`${BASE}/catalogo`, { waitUntil: 'networkidle', timeout: 30000 });

    const verdict = await page.evaluate(() => {
      const list = document.querySelector('.filter-options');
      if (!list) { return null; }
      list.classList.add('facet-is-collapsed');
      window.markScrollableFacets();
      const cs = getComputedStyle(list);
      const out = {
        marked: list.classList.contains('facet-has-more'),
        border: cs.borderBottomWidth,
        mask: cs.maskImage,
      };
      list.classList.remove('facet-is-collapsed');
      window.markScrollableFacets();
      return out;
    });

    expect(verdict, '.filter-options must exist').not.toBeNull();
    expect(verdict.marked, 'a collapsed pill is never marked as scrollable').toBe(false);
    expect(verdict.border, 'and carries no closing rule').toBe('0px');
    expect(verdict.mask, 'and no fade').toBe('none');
  });

  test('14. A newer catalog request aborts and supersedes the previous request', async () => {
    await page.goto(`${BASE}/catalogo`, { waitUntil: 'networkidle', timeout: 30000 });

    try {
      await page.evaluate(() => {
        window.__catalogFetchOriginal = window.fetch;
        window.__catalogRequests = [];

        window.fetch = (input, init = {}) => {
          const requestUrl = input instanceof Request ? input.url : String(input);
          const pathname = new URL(requestUrl, window.location.href).pathname;
          if (!pathname.endsWith('/api/catalogo')) {
            return window.__catalogFetchOriginal.call(window, input, init);
          }

          let resolveRequest;
          const responsePromise = new Promise(resolve => {
            resolveRequest = resolve;
          });
          window.__catalogRequests.push({
            signal: init.signal ?? null,
            resolve(marker) {
              resolveRequest(new Response(JSON.stringify({
                html: `<div class="book-card" data-catalog-response="${marker}">${marker}</div>`,
                pagination: { current_page: 1, total_pages: 1, total_books: 1 },
              }), {
                status: 200,
                headers: { 'Content-Type': 'application/json' },
              }));
            },
          });
          return responsePromise;
        };

        window.updateFilter('search', 'first request');
        window.updateFilter('search', 'second request');
      });

      expect(await page.evaluate(() => window.__catalogRequests.length)).toBe(2);
      expect(await page.evaluate(() => window.__catalogRequests[0].signal?.aborted)).toBe(true);

      await page.evaluate(() => window.__catalogRequests[1].resolve('fresh'));
      await expect(page.locator('[data-catalog-response="fresh"]')).toBeVisible();

      // Simulate a transport that still resolves after abort. The identity guard
      // must keep this stale payload from replacing the latest response.
      await page.evaluate(() => window.__catalogRequests[0].resolve('stale'));
      await page.waitForTimeout(50);
      await expect(page.locator('[data-catalog-response="fresh"]')).toBeVisible();
      await expect(page.locator('[data-catalog-response="stale"]')).toHaveCount(0);
    } finally {
      await page.evaluate(() => {
        if (window.__catalogFetchOriginal) {
          window.fetch = window.__catalogFetchOriginal;
        }
        delete window.__catalogFetchOriginal;
        delete window.__catalogRequests;
      }).catch(() => {});
    }
  });

  test('18. Publishers are searchable bounded rows, including after refresh and reopening (#461)', async () => {
    await page.goto(`${BASE}/catalogo`, { waitUntil: 'networkidle', timeout: 30000 });
    const publishers = Array.from({ length: 70 }, (_, i) => ({
      nome: i === 0 ? 'Lumen <Press> & Co' : `Publisher ${String(i).padStart(2, '0')}`, cnt: i + 1,
    }));
    await page.route('**/api/catalogo?*', route => route.fulfill({ json: {
      html: '<div class="book-card">Publisher fixture</div>',
      pagination: { current_page: 1, total_pages: 1, total_books: 70 },
      filter_options: { editori: publishers, suppress: { editore: false } },
    } }));
    try {
      await page.evaluate(editori => window.updateFilterOptions({ editori, suppress: { editore: false } }), publishers);
      const list = page.locator('#publishers-filter');
      const finder = page.locator('[data-pk-filter-list="publishers-filter"]');
      await expect(list.locator('.filter-option')).toHaveCount(70);
      await expect(page.locator('[data-pk-count-of="publishers-filter"]')).toContainText('70');
      const shape = await list.evaluate(el => ({
        direction: getComputedStyle(el).flexDirection, height: el.clientHeight,
        overflow: el.scrollHeight > el.clientHeight,
      }));
      expect(shape.direction).toBe('column');
      expect(shape.height).toBeLessThanOrEqual(234);
      expect(shape.overflow).toBe(true);
      await finder.fill('lumen');
      await expect(list.locator('.filter-option:visible')).toHaveCount(1);
      await expect(list.locator('.filter-option:visible')).toContainText('Lumen <Press> & Co');
      await expect(list.locator('press')).toHaveCount(0);
      await applyFilter(page, 'search', 'refresh');
      await expect(list.locator('.filter-option:visible')).toHaveCount(1);
      await applyFilter(page, 'editore', publishers[0].nome);
      await expect(list.locator('.facet-collapsed')).toBeVisible();
      await list.locator('.facet-change-link').click();
      await expect(list.locator('.filter-option:visible')).toHaveCount(1);
      await expect(finder).toHaveValue('lumen');
      await expect(page.locator('[data-pk-count-of="publishers-filter"]')).toContainText('70');
    } finally {
      await page.unroute('**/api/catalogo?*');
    }
  });

  test('19. Genre drill-down exposes every child level and the way back on desktop and phone (#461)', async () => {
    const original = page.viewportSize();
    const root = { id: 461001, nome: 'Root genre', cnt: 1 };
    const child = { id: 461002, nome: 'Root genre - Child genre', cnt: 1 };
    const leaf = { id: 461003, nome: 'Root genre - Child genre - Leaf genre', cnt: 1 };
    await page.route('**/api/catalogo?*', route => {
      const id = Number(new URL(route.request().url()).searchParams.get('genere_id'));
      const selected = id === root.id ? root : id === child.id ? child : id === leaf.id ? leaf : null;
      const genres = id === root.id ? [child] : id === child.id ? [leaf] : id === leaf.id ? [] : [root];
      return route.fulfill({ json: {
        html: '<div class="book-card">Genre fixture</div>',
        pagination: { current_page: 1, total_pages: 1, total_books: 1 },
        filter_options: { suppress: { genere: false } },
        genre_display: { genres, level: id === root.id ? 1 : id === child.id ? 2 : id === leaf.id ? 3 : 0,
          selectedGenre: selected, parent: id === child.id ? root : id === leaf.id ? child : null },
      } });
    });
    const clickAndRefresh = async locator => {
      const response = page.waitForResponse(r => new URL(r.url()).pathname.endsWith('/api/catalogo'));
      await locator.click();
      await response;
      await expect(page.locator('#loading-state')).toBeHidden();
    };
    try {
      for (const width of [1280, 360]) {
        await page.setViewportSize({ width, height: 720 });
        await page.goto(`${BASE}/catalogo`, { waitUntil: 'networkidle', timeout: 30000 });
        if (width === 360) await page.locator('#catalog-filters-toggle').click();
        const response = page.waitForResponse(r => new URL(r.url()).pathname.endsWith('/api/catalogo'));
        await page.evaluate(() => window.loadBooks());
        await response;
        const list = page.locator('#genres-filter');
        const tags = page.locator('#active-filters-list .filter-tag');
        await clickAndRefresh(list.locator('a[title="Root genre"]'));
        await expect(tags.filter({ hasText: /Root genre×/ })).toBeVisible();
        await expect(list.locator('.facet-collapsed')).toHaveCount(0);
        await expect(list.locator('a[title="Root genre - Child genre"]')).toBeVisible();
        await clickAndRefresh(list.locator('a[title="Root genre - Child genre"]'));
        await expect(tags.filter({ hasText: /Root genre - Child genre×/ })).toBeVisible();
        await expect(list.locator('a[title="Root genre - Child genre - Leaf genre"]')).toBeVisible();
        await clickAndRefresh(list.locator('a[title="Root genre - Child genre - Leaf genre"]'));
        await expect(list.locator('.filter-back-btn')).toBeVisible();
        await clickAndRefresh(list.locator('.filter-back-btn'));
        expect(new URL(page.url()).searchParams.get('genere_id')).toBe(String(child.id));
        await clickAndRefresh(list.locator('.filter-back-btn'));
        expect(new URL(page.url()).searchParams.get('genere_id')).toBe(String(root.id));
        await expect(tags.filter({ hasText: /Root genre×/ })).toBeVisible();
        await clickAndRefresh(list.locator('.filter-back-btn'));
        expect(new URL(page.url()).searchParams.has('genere_id')).toBe(false);
        await expect(list.locator('a[title="Root genre"]')).toBeVisible();
      }
    } finally {
      await page.unroute('**/api/catalogo?*');
      if (original) await page.setViewportSize(original);
    }
  });

  // -------------------------------------------------------------------------
  // 20. #547: the active-filter chip names the genre. Against the real
  // catalogue, no stubbed answers: from a click in the facet, from the same
  // address opened as a saved link, one level down, and when no book matches
  // (the facet list is empty then, so the name cannot come from it).
  // -------------------------------------------------------------------------
  test('20. The genre chip shows the genre name, never its ID (#547)', async () => {
    // Whatever the files before this one left in the catalogue, the test brings
    // its own genre, subgenre and book when the database is at hand, so the
    // subgenre step always runs. Direct writes bypass the app's cache
    // invalidation, hence the flush before the first navigation.
    // Each id is recorded the moment it exists, and the preparation is inside
    // the try: an insert or the cache flush that fails half-way still leaves
    // the finally everything it needs to remove what was written.
    const seeded = { bookIds: [], rootId: 0, subId: 0 };
    try {
    if (F.CONFIGURED) {
      const tag = `E2E547 ${Date.now()}`;
      F.dbQuery(`INSERT INTO generi (nome, parent_id) VALUES (${F.sqlStr(`${tag} Root`)}, NULL)`);
      seeded.rootId = F.dbInt(`SELECT id FROM generi WHERE nome=${F.sqlStr(`${tag} Root`)} AND parent_id IS NULL`);
      F.dbQuery(`INSERT INTO generi (nome, parent_id) VALUES (${F.sqlStr(`${tag} Sub`)}, ${seeded.rootId})`);
      seeded.subId = F.dbInt(`SELECT id FROM generi WHERE nome=${F.sqlStr(`${tag} Sub`)} AND parent_id=${seeded.rootId}`);
      const book = F.createTitle(tag.replace(' ', '-'));
      seeded.bookIds.push(book.id);
      F.dbQuery(`UPDATE libri SET genere_id=${seeded.rootId}, sottogenere_id=${seeded.subId} WHERE id=${book.id}`);
      await flushCache();
    }
    await page.goto(`${BASE}/catalogo`, { waitUntil: 'networkidle', timeout: 30000 });
    const { filter_options: facets } = await apiCatalog(page);
    const roots = facets.generi.filter(root => root.cnt > 0);
    if (!F.CONFIGURED) {
      test.skip(roots.length === 0, 'no genre with books in this catalogue and no database to seed one');
    }
    expect(roots.length, 'the catalogue has at least one genre with books').toBeGreaterThan(0);
    const own = seeded.rootId ? roots.find(root => Number(root.id) === seeded.rootId) : undefined;
    if (seeded.rootId) {
      expect(own, 'the seeded genre is listed in the facet').toBeTruthy();
    }
    const withChild = own || roots.find(root => (root.children || []).some(sub => sub.cnt > 0));
    const genre = withChild || roots[0];
    const chip = page.locator('#active-filters-list .filter-tag');
    const named = name => new RegExp(`^[^:]+: ${name.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}×$`);
    const clickGenre = async id => {
      const response = page.waitForResponse(r => new URL(r.url()).pathname.endsWith('/api/catalogo'));
      await page.locator(`#genres-filter a.filter-option[data-catalog-value="${id}"]`).click();
      await response;
      await expect(page.locator('#loading-state')).toBeHidden();
    };

    // Chosen from the facet.
    await clickGenre(genre.id);
    expect(new URL(page.url()).searchParams.get('genere_id')).toBe(String(genre.id));
    await expect(chip).toHaveCount(1);
    await expect(chip).toHaveText(named(genre.nome));

    // The address the click produced, opened again as a saved or shared link.
    const saved = new URL(page.url());
    saved.searchParams.set('page', '1');
    await page.goto(saved.href, { waitUntil: 'networkidle', timeout: 30000 });
    await expect(chip).toHaveCount(1);
    await expect(chip).toHaveText(named(genre.nome));

    // One level down: the chip follows to the subgenre, it does not keep the
    // name of the genre above it.
    if (withChild) {
      const sub = withChild.children.find(child => child.cnt > 0);
      await clickGenre(sub.id);
      expect(new URL(page.url()).searchParams.get('genere_id')).toBe(String(sub.id));
      await expect(chip).toHaveCount(1);
      await expect(chip).toHaveText(named(sub.nome));
      await page.goto(page.url(), { waitUntil: 'networkidle', timeout: 30000 });
      await expect(chip).toHaveText(named(sub.nome));
    } else {
      test.info().annotations.push({ type: 'note', description: 'no subgenre with books in this catalogue: the subgenre step ran only in test 19' });
    }

    // A saved link whose other filter leaves no book: no genre is listed in
    // the facet any more, and the chip still names the one in the address.
    await page.goto(`${BASE}/catalogo?genere_id=${genre.id}&search=zzqx547nomatch`, { waitUntil: 'networkidle', timeout: 30000 });
    const genreChip = chip.filter({ hasNotText: 'zzqx547nomatch' });
    await expect(genreChip).toHaveCount(1);
    await expect(genreChip).toHaveText(named(genre.nome));

    // A genre no visible book sits under is not in the facet tree at all
    // (an emptied genre in an old bookmark): its name comes from the genre
    // table. Read-only lookup of one such genre, when the database is at hand.
    const listed = new Set();
    const collect = nodes => nodes.forEach(node => { listed.add(Number(node.id)); collect(node.children || []); });
    collect(facets.generi);
    const unlisted = F.CONFIGURED
      ? F.dbQuery('SELECT id, nome FROM generi ORDER BY id').split('\n').filter(Boolean)
        .map(row => { const [id, ...nome] = row.split('\t'); return { id: Number(id), nome: nome.join('\t') }; })
        .find(row => !listed.has(row.id) && !/[\\<>&]/.test(row.nome))
      : undefined;
    if (unlisted) {
      await page.goto(`${BASE}/catalogo?genere_id=${unlisted.id}`, { waitUntil: 'networkidle', timeout: 30000 });
      await expect(chip).toHaveCount(1);
      await expect(chip).toHaveText(named(unlisted.nome));
    } else {
      test.info().annotations.push({ type: 'note', description: 'no genre without books to open by address: covered by catalog-articles-412.unit.php only' });
    }

    // The chip's × removes the filter.
    await page.goto(`${BASE}/catalogo?genere_id=${genre.id}&search=zzqx547nomatch`, { waitUntil: 'networkidle', timeout: 30000 });
    await genreChip.locator('.filter-tag-remove').click();
    expect(new URL(page.url()).searchParams.has('genere_id')).toBe(false);
    await expect(chip.filter({ hasNotText: 'zzqx547nomatch' })).toHaveCount(0);
    } finally {
      if (seeded.bookIds.length) F.deleteTitles(seeded.bookIds);
      // Child first: the parent's ON DELETE CASCADE would take it anyway, but
      // an explicit order keeps the cleanup readable.
      for (const id of [seeded.subId, seeded.rootId]) {
        if (!id) continue;
        try { F.dbQuery(`DELETE FROM generi WHERE id=${Number(id)}`); } catch { /* best effort */ }
      }
      if (F.CONFIGURED) await flushCache();
    }
  });

  // -------------------------------------------------------------------------
  // 17. On a phone the filters panel starts closed, and a closed panel has no
  // height: every measurement taken while it is hidden answers "nothing below
  // the fold", whatever the list actually holds. The cue therefore has to be
  // recomputed when the panel is revealed — otherwise the one place the scroll
  // hint matters most, a narrow screen, is the one place it never appears.
  // Kept last in the file: it resizes the shared page.
  // -------------------------------------------------------------------------
  test('17. Revealing the filters panel on a phone recomputes the scroll cue', async () => {
    const original = page.viewportSize();
    try {
      await page.setViewportSize({ width: 390, height: 800 });
      await page.goto(`${BASE}/catalogo`, { waitUntil: 'networkidle', timeout: 30000 });

      const panel = page.locator('#catalog-filters-content');
      await expect(panel, 'the panel starts closed on a phone').toBeHidden();

      // Build an overflowing list while the panel can still be measured, then
      // put it back exactly as the page had it.
      const hiddenVerdict = await page.evaluate(() => {
        const content = document.getElementById('catalog-filters-content');
        if (!content) { return null; }
        content.hidden = false;
        // Same reasoning as 15: a suppressed section stays display:none even
        // with the panel open, and a box that is not laid out reports zero,
        // which is both a meaningless measurement and an endless padding
        // loop. The panel's own hidden flag is the subject here, so that is
        // the one thing left alone.
        document.querySelectorAll('[id$="-filter-section"]').forEach((section) => {
          section.style.display = '';
        });
        const list = Array.from(document.querySelectorAll('.filter-options:not(.facet-is-collapsed)'))
          .find((el) => el.clientHeight > 0 && el.firstElementChild);
        if (!list) { content.hidden = true; return { laidOut: false }; }
        let guard = 0;
        while (list.scrollHeight < 240 && guard < 60) {
          list.appendChild(list.firstElementChild.cloneNode(true));
          guard += 1;
        }
        const paddedTo = list.scrollHeight;
        list.style.maxHeight = '60px';
        content.hidden = true;
        window.markScrollableFacets();
        return {
          laidOut: true,
          paddedTo,
          measuredHeight: list.scrollHeight,
          marked: list.classList.contains('facet-has-more'),
        };
      });

      expect(hiddenVerdict, 'the filters panel and a facet list must exist').not.toBeNull();
      expect(hiddenVerdict.laidOut, 'a facet list must be laid out once the panel is open').toBe(true);
      expect(hiddenVerdict.paddedTo, 'and must be paddable past its box').toBeGreaterThanOrEqual(240);
      expect(hiddenVerdict.measuredHeight, 'a hidden panel measures nothing').toBe(0);
      expect(hiddenVerdict.marked, 'so nothing can be marked while it is closed').toBe(false);

      await page.locator('#catalog-filters-toggle').click();
      await expect(panel, 'the toggle opens the panel').toBeVisible();

      const revealed = await page.evaluate(() => {
        const list = Array.from(document.querySelectorAll('.filter-options:not(.facet-is-collapsed)'))
          .find((el) => el.clientHeight > 0) || document.querySelector('.filter-options');
        return {
          overflowBy: list.scrollHeight - list.clientHeight,
          marked: list.classList.contains('facet-has-more'),
        };
      });

      expect(revealed.overflowBy, 'the list really does overflow once visible').toBeGreaterThan(0);
      expect(revealed.marked, 'and revealing the panel brings the cue with it').toBe(true);
    } finally {
      if (original) {
        await page.setViewportSize(original);
      }
      await page.goto(`${BASE}/catalogo`, { waitUntil: 'networkidle', timeout: 30000 }).catch(() => {});
    }
  });
});
