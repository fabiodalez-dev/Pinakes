const { test, expect } = require('@playwright/test');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');

// Run the actual inline handlers in a browser with deterministic PHP bindings.
function script(view, start, end, ...values) {
    const source = readFileSync(join(__dirname, '../app/Views', view + '.php'), 'utf8');
    const from = source.indexOf(start);
    const to = source.indexOf(end, from);
    expect(from).toBeGreaterThanOrEqual(0);
    expect(to).toBeGreaterThan(from);
    const code = source.slice(from, to).replace(/<\?=[\s\S]*?\?>/g, () => {
        expect(values.length).toBeGreaterThan(0);
        return JSON.stringify(values.shift());
    });
    expect(values).toHaveLength(0);
    return code;
}

test('curated paths reject duplicates, reorder references and remove only the chosen row', async ({page}) => {
    await page.setContent('<form id="path-editor"><input id="path-search"><div id="path-matches"></div><ol id="path-entries"></ol></form>');
    await page.addScriptTag({content: script('dashboard/paths', 'const form =', 'let timer;',
        ['Up', 'Down', 'Remove']) + `
        add({ref:'book:1', titolo:'First'});
        add({ref:'book:1', titolo:'Duplicate'});
        add({ref:'article:1', titolo:'Second'});`});
    const rows = page.locator('li strong');
    await expect(rows).toHaveText(['First', 'Second']);
    await page.getByRole('button', {name:'Up'}).last().click();
    await expect(rows).toHaveText(['Second', 'First']);
    await page.getByRole('button', {name:'Down'}).first().click();
    await page.getByRole('button', {name:'Remove'}).first().click();
    await expect(rows).toHaveText(['Second']);
    await expect(page.locator('input[name="entries[]"]')).toHaveValue('article:1');
});

test('media profiles disable hidden controls and retain a specialised book profile', async ({page}) => {
    await page.setContent(`<select id="tipo_media"><option>disco</option><option>libro</option></select>
        <select id="details-profile"><option>D</option><option>C</option><option>L</option></select>
        <div id="media-details"><div data-profiles="D"><textarea></textarea></div></div>`);
    await page.addScriptTag({content: script('libri/partials/media-details', '(function ()', '</script>', {disco:'D', libro:'L'})});
    await expect(page.locator('textarea')).toBeEnabled();
    await page.selectOption('#details-profile', 'C');
    await expect(page.locator('#tipo_media')).toHaveValue('libro');
    await expect(page.locator('#details-profile')).toHaveValue('C');
    await expect(page.locator('textarea')).toBeDisabled();
    await page.selectOption('#tipo_media', 'disco');
    await expect(page.locator('textarea')).toBeEnabled();
});

test('settings search matches accented labels but never indexes saved values', async ({page}) => {
    await page.setContent(`<input id="settings-search"><div id="settings-page-menu">
      <div class="pk-settings-switcher__group"><a data-settings-section="a">A</a></div></div>
      <section data-settings-panel="a"><label for="x">Città</label><input id="x" value="private"></section>
      <div id="settings-no-results" hidden>No matches</div>`);
    await page.addScriptTag({content: script('settings/index', 'const sections =', 'function fitSectionMenu',
        {a:{group:'Address',label:'Location',description:''}}, 'a')});
    await page.fill('#settings-search', 'private');
    await expect(page.locator('a')).toBeHidden();
    await expect(page.locator('#settings-no-results')).toBeVisible();
    await page.fill('#settings-search', 'CITTA address');
    await expect(page.locator('a')).toBeVisible();
    await expect(page.locator('#settings-no-results')).toBeHidden();
});

test('enrichment resumes only for the selected field and a full scan', async ({page}) => {
    await page.setContent(`<input type="checkbox" id="enrich-all"><select id="enrich-field"><option>isbn</option><option>title</option></select>
      <span id="enrich-progress"></span><span id="enrich-text">Run</span>`);
    await page.addScriptTag({content: script('admin/bulk-enrich', 'const allBooks =', 'pause.addEventListener',
        {isbn:12}, 'Resume', 'Processed')});
    await page.check('#enrich-all');
    await expect(page.locator('#enrich-progress')).toHaveText('Processed 12');
    await expect(page.locator('#enrich-text')).toHaveText('Resume');
    await page.selectOption('#enrich-field', 'title');
    await expect(page.locator('#enrich-text')).toHaveText('Run');
    await page.selectOption('#enrich-field', 'isbn');
    await page.uncheck('#enrich-all');
    await expect(page.locator('#enrich-progress')).toBeEmpty();
});
