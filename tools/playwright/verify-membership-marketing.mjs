// Run after npm run build against the local master host preview.
// node tools/playwright/verify-membership-marketing.mjs http://127.0.0.1:8011
import assert from 'node:assert/strict';
import { mkdir, writeFile } from 'node:fs/promises';
import { chromium } from 'playwright';

const baseUrl = process.argv[2] ?? 'http://127.0.0.1:8011';
const output = 'storage/app/membership-marketing-review';
await mkdir(output, { recursive: true });
const browser = await chromium.launch({ headless: true });
const report = [];
try {
    const page = await browser.newPage({ viewport: { width: 1440, height: 1000 }, reducedMotion: 'reduce' });
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    const response = await page.goto(`${baseUrl}/features/membership-management-software`, { waitUntil: 'networkidle' });
    assert.equal(response.status(), 200);
    await page.locator('#marketing-membership-management-root:not([hidden])').waitFor();
    assert.equal(await page.locator('h1').count(), 1);
    assert.equal(await page.locator('.mm-feature').count(), 8);
    assert.equal(await page.locator('.mm-table-scroll tbody tr').count(), 7, 'All plans includes inactive plans');
    await page.getByRole('button', { name: 'Inactive', exact: true }).click();
    assert.equal(await page.locator('.mm-table-scroll tbody tr').count(), 1);
    assert.match(await page.locator('.mm-table-scroll tbody').innerText(), /Summer Pass/);
    await page.getByRole('button', { name: 'Active', exact: true }).click();
    assert.equal(await page.locator('.mm-table-scroll tbody tr').count(), 6);
    await page.getByRole('button', { name: 'One-off plans', exact: true }).click();
    assert.equal(await page.locator('.mm-table-scroll tbody tr').count(), 2);
    await page.getByRole('button', { name: 'All plans', exact: true }).click();
    await page.getByLabel('Dashboard example date range').selectOption('90');
    assert.match(await page.locator('.mm-revenue-total').innerText(), /194,860/);
    await page.getByLabel('Dashboard example date range').selectOption('30');

    const brokenAnchors = await page.locator('.mm-page a[href^="#"]').evaluateAll(links => links.filter(link => !document.getElementById(link.hash.slice(1))).map(link => link.getAttribute('href')));
    assert.deepEqual(brokenAnchors, []);
    assert.match(await page.getByRole('link', { name: 'Book live demo', exact: true }).getAttribute('href'), /\/en\/contact$/);

    for (const theme of ['light', 'dark']) {
        await page.locator(`[data-theme-choice="${theme}"]`).first().evaluate(button => button.click());
        for (const width of [320, 390, 768, 1024, 1440, 1920]) {
            await page.setViewportSize({ width, height: 1000 });
            await page.evaluate(() => document.fonts.ready);
            await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
            await page.evaluate(() => window.scrollTo({ top: 0, behavior: 'instant' }));
            const layout = await page.evaluate(() => ({
                width: innerWidth,
                documentWidth: document.documentElement.scrollWidth,
                clipped: [...document.querySelectorAll('.mm-page h1, .mm-page h2, .mm-page h3, .mm-section-copy p, .mm-feature p, .mm-benefit p')]
                    .filter(el => el.clientWidth > 0 && el.scrollWidth > el.clientWidth + 2)
                    .map(el => ({ tag: el.tagName, text: el.textContent, width: el.clientWidth, scroll: el.scrollWidth })),
            }));
            assert(layout.documentWidth <= width + 1, `${theme} ${width}: page overflows ${layout.documentWidth}`);
            assert.deepEqual(layout.clipped, [], `${theme} ${width}: clipped reading text`);
            report.push({ theme, ...layout });
            if ([390, 1440].includes(width)) {
                await page.screenshot({ path: `${output}/${theme}-${width}.png`, fullPage: true });
                if (width === 1440) await page.screenshot({ path: `${output}/${theme}-desktop-top.png` });
            }
        }
    }
    // Real route requests exercise the host guard, localized view and removed legacy URL.
    for (const prefix of ['', '/en', '/fr']) {
        const legacy = await page.request.get(`${baseUrl}${prefix}/features/membership-management`, { maxRedirects: 0 });
        assert.equal(legacy.status(), 404);
        const canonical = await page.request.get(`${baseUrl}${prefix}/features/membership-management-software`);
        assert.equal(canonical.status(), 200);
    }
    // Verify the readable fallback and all feature-card destinations without JS.
    const noJs = await browser.newContext({ javaScriptEnabled: false });
    const fallback = await noJs.newPage();
    await fallback.goto(`${baseUrl}/en/features/membership-management-software`);
    assert(await fallback.locator('#marketing-membership-management-fallback').isVisible());
    const missingFallbackTargets = await fallback.locator('.ig-feature').evaluateAll(links => links.filter(link => !document.getElementById(link.hash.slice(1))).map(link => link.hash));
    assert.deepEqual(missingFallbackTargets, []);
    await noJs.close();
    assert.deepEqual(errors, [], 'No browser runtime errors');
    await writeFile(`${output}/report.json`, JSON.stringify({ checks: report, runtimeErrors: errors }, null, 2));
    console.log(`Membership page verified: ${report.length} viewport/theme combinations, filters, date selector, links, removed legacy URLs and no-JS fallback. Screenshots: ${output}`);
} finally {
    await browser.close();
}
