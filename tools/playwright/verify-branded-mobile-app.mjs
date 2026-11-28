// Run after npm run build: node tools/playwright/verify-branded-mobile-app.mjs
import assert from 'node:assert/strict';
import { mkdir, writeFile } from 'node:fs/promises';
import { chromium } from 'playwright';

const base = process.argv[2] ?? 'http://127.0.0.1:8011';
const output = 'storage/app/branded-mobile-app-review';
await mkdir(output, { recursive: true });
const browser = await chromium.launch();
const results = [], errors = [];
try {
    const page = await browser.newPage({ viewport: { width: 1440, height: 1000 }, reducedMotion: 'reduce' });
    page.on('pageerror', error => errors.push(error.message));
    const response = await page.goto(`${base}/features/branded-mobile-app`, { waitUntil: 'networkidle' });
    assert.equal(response.status(), 200);
    await page.locator('#marketing-branded-mobile-app-root:not([hidden]) .ba-page').waitFor();
    assert.equal(await page.locator('h1').count(), 1);
    assert.equal(await page.locator('.ba-feature').count(), 6);
    assert.equal(await page.locator('.ba-section').count(), 6);
    assert.equal(await page.locator('.ba-app-option').count(), 2);
    assert.match(await page.locator('.ba-apps-copy').innerText(), /monthly fee/);
    const book = page.getByRole('button', { name: 'Book HIIT in this preview', exact: true });
    await book.click();
    assert.equal(await page.getByRole('button', { name: 'Cancel HIIT in this preview' }).getAttribute('aria-pressed'), 'true');
    await page.getByRole('group', { name: 'Choose a day in the class preview' }).getByRole('button', { name: 'Tue 15' }).click();
    assert(await book.isVisible());
    await page.getByRole('group', { name: 'Choose a day in the class preview' }).getByRole('button', { name: 'Mon 14' }).click();
    await page.getByRole('button', { name: 'Cancel HIIT in this preview' }).click();
    assert.equal(await book.getAttribute('aria-pressed'), 'false');
    await page.getByRole('tab', { name: 'Payment methods', exact: true }).click();
    assert(await page.getByText('Visa ending 4242').isVisible());
    await page.getByRole('tab', { name: 'Payment methods', exact: true }).press('ArrowLeft');
    assert.equal(await page.getByRole('tab', { name: 'Invoices', exact: true }).getAttribute('aria-selected'), 'true');
    await page.getByRole('tab', { name: 'Progress', exact: true }).click();
    assert(await page.getByText('3 days in a row').isVisible());
    await page.getByRole('tab', { name: 'My visits', exact: true }).click();
    await page.getByRole('radio', { name: /Student Membership/ }).check();
    assert(await page.getByRole('radio', { name: /Student Membership/ }).isChecked());
    await page.locator('.ba-join-preview').getByRole('button', { name: 'Continue', exact: true }).click();
    assert(await page.getByText('Your plan is selected', { exact: true }).isVisible());
    assert(await page.getByText('Your plan is selected', { exact: true }).evaluate(element => element === document.activeElement));
    assert(await page.locator('.ba-join-confirmation').getByText('Student Membership', { exact: true }).isVisible());
    await page.getByRole('button', { name: 'Back to plans', exact: true }).click();
    assert(await page.locator('.ba-join-preview .ba-screen-button').evaluate(element => element === document.activeElement));
    const missingAnchors = await page.locator('.ba-page a[href^="#"]').evaluateAll(links => links.filter(link => !document.getElementById(link.hash.slice(1))).map(link => link.hash));
    assert.deepEqual(missingAnchors, []);
    const links = [...new Set(await page.locator('.ba-page a:not([href^="#"])').evaluateAll(items => items.map(item => item.href)))];
    for (const link of links) assert.equal((await page.request.get(link)).status(), 200, link);
    // The progress view is taller; include its final calendar row in every layout check.
    await page.getByRole('tab', { name: 'Progress', exact: true }).click();

    for (const theme of ['light', 'dark']) {
        await page.locator(`[data-theme-choice="${theme}"]`).first().evaluate(button => button.click());
        for (const width of [320, 390, 768, 1024, 1440, 1920]) {
            await page.setViewportSize({ width, height: 1000 });
            await page.evaluate(() => document.fonts.ready);
            await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
            const layout = await page.evaluate(() => {
                const selectors = '.ba-hero-copy h1,.ba-hero-copy p,.ba-section-copy h2,.ba-section-copy p,.ba-section-copy li,.ba-feature h2,.ba-feature p,.ba-apps-copy h2,.ba-apps-copy p,.ba-app-option h3,.ba-app-option li,.ba-benefits h2,.ba-benefits h3,.ba-benefits p,.ba-closing h2,.ba-closing p';
                const previewClipping = [...document.querySelectorAll('.ba-section-preview button,.ba-section-preview input,.ba-section-preview .ba-screen-example,.ba-section-preview .ba-preview-status,.ba-invoice-list strong,.ba-visit-row strong,.ba-plan-options strong,.ba-activity-grid span')].flatMap(element => {
                    const rect = element.getBoundingClientRect();
                    if (!rect.width || (!element.textContent && !element.matches('input'))) return [];
                    for (let parent = element.parentElement; parent && parent !== document.body; parent = parent.parentElement) {
                        const style = getComputedStyle(parent), bounds = parent.getBoundingClientRect();
                        if (['hidden', 'clip'].includes(style.overflowY) && rect.bottom > bounds.bottom + 1) return [{ text: element.textContent, parent: parent.className }];
                    }
                    return [];
                });
                return { width: innerWidth, scroll: document.documentElement.scrollWidth, themeBackground: getComputedStyle(document.querySelector('.ba-page')).backgroundImage, previewClipping,
                    issues: [...document.querySelectorAll(selectors)].flatMap(element => {
                        const rect = element.getBoundingClientRect();
                        return element.clientWidth && (element.scrollWidth > element.clientWidth + 2 || rect.left < -1 || rect.right > innerWidth + 1) ? [{ text: element.textContent, left: rect.left, right: rect.right, client: element.clientWidth, scroll: element.scrollWidth }] : [];
                    }),
                };
            });
            results.push({ theme, ...layout });
            assert(layout.scroll <= width + 1, `${theme} ${width}: page overflow`);
            assert.deepEqual(layout.issues, [], `${theme} ${width}: text clipping`);
            assert.deepEqual(layout.previewClipping, [], `${theme} ${width}: preview content clipping`);
            if ([390, 1440].includes(width)) {
                // Load lazy imagery before full-page captures.
                for (const image of await page.locator('.ba-page img').all()) await image.scrollIntoViewIfNeeded();
                await page.evaluate(() => window.scrollTo({ top: 0, behavior: 'instant' }));
                await page.screenshot({ path: `${output}/${theme}-${width}-top.png` });
                await page.screenshot({ path: `${output}/${theme}-${width}-full.png`, fullPage: true });
            }
        }
    }
    assert.notEqual(results[0].themeBackground, results[6].themeBackground, 'Theme changes the page background');
    assert.deepEqual(await page.locator('.ba-page img').evaluateAll(images => images.filter(image => !image.complete || !image.naturalWidth).map(image => image.src)), []);
    for (const prefix of ['/en', '/fr']) {
        assert.equal((await page.goto(`${base}${prefix}/features/branded-mobile-app`, { waitUntil: 'networkidle' })).status(), 200);
        await page.locator('.ba-page').waitFor();
        assert.match(await page.locator('.ba-section#booking .ba-text-link').getAttribute('href'), new RegExp(`${prefix}/features/class-scheduling$`));
    }
    const fallback = await browser.newPage({ javaScriptEnabled: false });
    await fallback.goto(`${base}/en/features/branded-mobile-app`);
    assert(await fallback.locator('#marketing-branded-mobile-app-fallback').isVisible());
    assert(await fallback.getByText('Native iOS & Android apps', { exact: true }).isVisible());
    assert.deepEqual(errors, []);
    await writeFile(`${output}/report.json`, JSON.stringify({ results, errors }, null, 2));
    console.log('PASS: 12 theme/viewport layouts, class booking, date switching, keyboard tabs, membership selection, working links, localized routes, images and no-JavaScript fallback.');
} finally {
    await browser.close();
}
