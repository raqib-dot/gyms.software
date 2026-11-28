// Run after npm run build: node tools/playwright/verify-member-crm.mjs
import assert from 'node:assert/strict';
import { mkdir, writeFile } from 'node:fs/promises';
import { chromium } from 'playwright';

const base = process.argv[2] ?? 'http://127.0.0.1:8011';
const output = 'storage/app/member-crm-review';
await mkdir(output, { recursive: true });
const browser = await chromium.launch();
const results = [], errors = [], mutations = [];
try {
    const page = await browser.newPage({ viewport: { width: 1440, height: 1000 }, reducedMotion: 'reduce' });
    page.on('pageerror', error => errors.push(error.message));
    page.on('request', request => { if (!['GET', 'HEAD', 'OPTIONS'].includes(request.method())) mutations.push(request.url()); });
    assert.equal((await page.goto(`${base}/features/member-crm`, { waitUntil: 'networkidle' })).status(), 200);
    await page.locator('#marketing-member-crm-root:not([hidden]) .crm-page').waitFor();
    assert.equal(await page.locator('h1').count(), 1);
    assert.equal(await page.locator('.crm-feature').count(), 6);
    assert.equal(await page.locator('.crm-section').count(), 5);

    const profile = page.locator('.crm-profile');
    await profile.getByRole('tab', { name: 'Payments', exact: true }).click();
    assert.equal(await profile.locator('.crm-tab-panel:not([hidden]) .crm-status').count(), 3);
    await profile.getByRole('tab', { name: 'Payments', exact: true }).press('ArrowRight');
    assert.equal(await profile.getByRole('tab', { name: 'Visit history', exact: true }).getAttribute('aria-selected'), 'true');
    await profile.getByRole('tab', { name: 'Visit history', exact: true }).press('End');
    assert(await profile.getByRole('button', { name: 'Draft a message', exact: true }).isVisible());
    await profile.getByRole('tab', { name: 'Communications', exact: true }).press('Home');

    const edit = profile.getByRole('button', { name: 'Edit member', exact: true });
    await edit.click();
    const dialog = page.getByRole('dialog', { name: 'Edit example member' });
    assert(await dialog.getByLabel('Member name').evaluate(element => element === document.activeElement));
    await dialog.getByLabel('Member name').fill('   ');
    await dialog.getByRole('button', { name: 'Save example' }).click();
    assert(await dialog.getByRole('alert').isVisible());
    await dialog.getByLabel('Member name').fill('Sarah Example');
    await dialog.getByLabel('Staff notes').fill('Prefers a morning check-in.');
    await dialog.getByRole('button', { name: 'Save example' }).click();
    assert(!(await dialog.isVisible()));
    assert(await edit.evaluate(element => element === document.activeElement));
    assert(await profile.getByText('Sarah Example', { exact: true }).isVisible());
    assert(await profile.getByText('Prefers a morning check-in.', { exact: true }).first().isVisible());
    await edit.click();
    await dialog.getByLabel('Member name').fill('Discard this change');
    await page.keyboard.press('Escape');
    assert(await edit.evaluate(element => element === document.activeElement));
    assert(await profile.getByText('Sarah Example', { exact: true }).isVisible());
    // Restore the mockup content before screenshots.
    await edit.click();
    await dialog.getByLabel('Member name').fill('Sarah Mitchell');
    await dialog.getByLabel('Staff notes').fill('Loves early morning classes. Training for her first 10K. Prefers a morning check-in.');
    await dialog.getByRole('button', { name: 'Save example' }).click();

    const inactive = page.locator('.crm-inactive');
    await inactive.getByLabel('Filter example members by last visit').selectOption('60');
    assert.equal(await inactive.locator('tbody tr').count(), 1);
    assert(await inactive.getByText('Emily Parker', { exact: true }).isVisible());
    await inactive.getByLabel('Filter example members by membership').selectOption('Standard');
    assert(await inactive.getByText('No example members match these filters.').isVisible());
    await inactive.getByLabel('Filter example members by last visit').selectOption('30');
    await inactive.getByLabel('Filter example members by membership').selectOption('all');
    await inactive.getByLabel('Search inactive example members').fill('  MARK  ');
    assert.equal(await inactive.locator('tbody tr').count(), 1);
    assert(await inactive.getByText('Mark Stevens', { exact: true }).isVisible());
    await inactive.getByLabel('Search inactive example members').fill('');

    const followup = page.locator('.crm-followups');
    await followup.getByRole('tab', { name: 'Expiring soon (3)' }).click();
    assert.equal(await followup.locator('.crm-tab-panel:not([hidden]) tbody tr').count(), 3);
    await followup.getByRole('tab', { name: 'Expiring soon (3)' }).press('ArrowRight');
    assert.equal(await followup.locator('.crm-tab-panel:not([hidden]) tbody tr').count(), 2);
    await followup.getByRole('checkbox', { name: 'Select all payment example members' }).check();
    assert(await followup.getByText('2 selected', { exact: true }).isVisible());
    await followup.getByRole('button', { name: 'Draft message', exact: true }).click();
    const composer = page.locator('.crm-composer');
    assert(await composer.getByText('Selected members', { exact: true }).isVisible());
    assert(await composer.getByLabel('Example message draft').evaluate(element => element === document.activeElement));
    await followup.getByRole('tab', { name: 'Hasn’t visited (5)' }).click();
    assert(await followup.getByRole('button', { name: 'Draft message', exact: true }).isDisabled());
    await followup.getByRole('button', { name: 'Draft message to Lisa Thompson', exact: true }).click();
    assert(await composer.getByText('Lisa Thompson', { exact: true }).isVisible());
    assert.match(await composer.getByLabel('Example message draft').inputValue(), /^Hi Lisa,/);
    assert(await composer.getByLabel('Example message draft').evaluate(element => element === document.activeElement));
    await composer.getByLabel('Choose an example message template').selectOption('renewal');
    assert.match(await composer.getByLabel('Example message draft').inputValue(), /due to renew soon/);
    await composer.getByRole('button', { name: 'SMS', exact: true }).click();
    assert(await composer.getByText('SMS add-on', { exact: true }).isVisible());
    await composer.getByLabel('Example message draft').fill('   ');
    assert(await composer.getByRole('button', { name: 'Preview send', exact: true }).isDisabled());
    await composer.getByLabel('Example message draft').fill('Hello Lisa, our team is here if you need anything.');
    await composer.getByRole('button', { name: 'Preview send', exact: true }).click();
    assert.match(await composer.getByRole('status').innerText(), /SMS preview saved for Lisa Thompson\. Nothing was sent\./);
    assert.equal(await composer.getByLabel('Example message draft').getAttribute('maxlength'), '500');
    assert.deepEqual(mutations, [], 'Preview interactions must not submit requests');

    const missingAnchors = await page.locator('.crm-page a[href^="#"]').evaluateAll(links => links.filter(link => !document.getElementById(link.hash.slice(1))).map(link => link.hash));
    assert.deepEqual(missingAnchors, []);
    const links = [...new Set(await page.locator('.crm-page a:not([href^="#"])').evaluateAll(items => items.map(item => item.href)))];
    for (const link of links) assert.equal((await page.request.get(link)).status(), 200, link);
    // Restore the demo state and capture every layout from a clean page.
    await page.reload({ waitUntil: 'networkidle' });
    await page.locator('.crm-page').waitFor();

    for (const theme of ['light', 'dark']) {
        await page.locator(`[data-theme-choice="${theme}"]`).first().evaluate(button => button.click());
        for (const width of [320, 390, 768, 1024, 1440, 1920]) {
            await page.setViewportSize({ width, height: 1000 });
            await page.evaluate(() => document.fonts.ready);
            await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
            const layout = await page.evaluate(() => {
                const selectors = '.crm-hero-copy h1,.crm-hero-copy p,.crm-section-copy h2,.crm-section-copy p,.crm-section-copy li,.crm-feature h2,.crm-feature p,.crm-benefits h2,.crm-benefits h3,.crm-benefits p,.crm-workflows h2,.crm-workflows h3,.crm-workflows p,.crm-closing h2,.crm-closing p';
                const previewClipping = [...document.querySelectorAll('.crm-preview button,.crm-preview input,.crm-preview textarea,.crm-composer-status,.crm-followup-footer,.crm-inactive-footer')].flatMap(element => {
                    const rect = element.getBoundingClientRect();
                    if (!rect.width) return [];
                    for (let parent = element.parentElement; parent && parent !== document.body; parent = parent.parentElement) {
                        const style = getComputedStyle(parent), bounds = parent.getBoundingClientRect();
                        if (['hidden', 'clip'].includes(style.overflowY) && rect.bottom > bounds.bottom + 1) return [{ text: element.textContent, parent: parent.className }];
                    }
                    return [];
                });
                return { width: innerWidth, scroll: document.documentElement.scrollWidth, themeBackground: getComputedStyle(document.querySelector('.crm-page')).backgroundImage, previewClipping,
                    issues: [...document.querySelectorAll(selectors)].flatMap(element => {
                        const rect = element.getBoundingClientRect();
                        return element.clientWidth && (element.scrollWidth > element.clientWidth + 2 || rect.left < -1 || rect.right > innerWidth + 1) ? [{ text: element.textContent, left: rect.left, right: rect.right, client: element.clientWidth, scroll: element.scrollWidth }] : [];
                    }),
                };
            });
            results.push({ theme, ...layout });
            await writeFile(`${output}/report.json`, JSON.stringify({ results, errors, mutations }, null, 2));
            assert(layout.scroll <= width + 1, `${theme} ${width}: page overflow`);
            assert.deepEqual(layout.issues, [], `${theme} ${width}: text clipping`);
            assert.deepEqual(layout.previewClipping, [], `${theme} ${width}: preview control clipping`);
            await edit.click();
            const dialogBounds = await dialog.boundingBox();
            assert(dialogBounds.x >= 0 && dialogBounds.x + dialogBounds.width <= width, `${width}: dialog fits viewport`);
            await page.keyboard.press('Escape');
            if ([390, 1440].includes(width)) {
                for (const image of await page.locator('.crm-page img').all()) await image.scrollIntoViewIfNeeded();
                await page.evaluate(() => window.scrollTo({ top: 0, behavior: 'instant' }));
                await page.screenshot({ path: `${output}/${theme}-${width}-top.png` });
                await page.screenshot({ path: `${output}/${theme}-${width}-full.png`, fullPage: true });
                if (width === 390) await page.locator('#profile').screenshot({ path: `${output}/${theme}-mobile-profile.png` });
            }
        }
    }
    assert.notEqual(results[0].themeBackground, results[6].themeBackground, 'Theme changes background');
    assert.deepEqual(await page.locator('.crm-page img').evaluateAll(images => images.filter(image => !image.complete || !image.naturalWidth).map(image => image.src)), []);
    for (const prefix of ['/en', '/fr']) {
        assert.equal((await page.goto(`${base}${prefix}/features/member-crm`, { waitUntil: 'networkidle' })).status(), 200);
        await page.locator('.crm-page').waitFor();
        assert.match(await page.locator('#data .crm-text-link').getAttribute('href'), new RegExp(`${prefix}/features/branded-mobile-app$`));
    }
    const fallback = await browser.newPage({ javaScriptEnabled: false });
    await fallback.goto(`${base}/fr/features/member-crm`);
    assert(await fallback.locator('#marketing-member-crm-fallback').isVisible());
    assert.match(await fallback.getByRole('link', { name: /See it in a live demo/ }).getAttribute('href'), /\/fr\/contact$/);
    assert.match(await fallback.getByRole('link', { name: /Explore the branded member app/ }).getAttribute('href'), /\/fr\/features\/branded-mobile-app$/);
    assert.deepEqual(errors, []);
    console.log('PASS: 12 theme/viewport layouts, profile edits, keyboard tabs, attendance filters, follow-up selection, local message drafts, links, localized routes, images and no-JavaScript fallback.');
} finally {
    await browser.close();
}
