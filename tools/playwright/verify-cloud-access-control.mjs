// Run after npm run build: node tools/playwright/verify-cloud-access-control.mjs
import assert from 'node:assert/strict';
import { mkdir, writeFile } from 'node:fs/promises';
import { chromium } from 'playwright';

const base = process.argv[2] ?? 'http://127.0.0.1:8011';
const output = 'storage/app/cloud-access-control-review';
await mkdir(output, { recursive: true });
const browser = await chromium.launch({ headless: true });
const report = [];
try {
    const page = await browser.newPage({ viewport: { width: 1440, height: 1000 }, reducedMotion: 'reduce' });
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    const response = await page.goto(`${base}/features/cloud-access-control`, { waitUntil: 'networkidle' });
    assert.equal(response.status(), 200);
    await page.locator('#marketing-access-control-root:not([hidden])').waitFor();
    assert.equal(await page.locator('h1').count(), 1);
    assert.equal(await page.locator('h1').innerText(), 'Cloud access control');
    assert.equal(await page.locator('.ac-feature').count(), 8);
    await page.getByLabel('Example dashboard date range').selectOption('30');
    assert.match(await page.locator('.ac-stats').innerText(), /18,406/);
    await page.getByLabel('Example dashboard date range').selectOption('7');
    assert.match(await page.locator('.ac-stats').innerText(), /4,231/);
    assert.equal(await page.locator('.ac-recent-preview tbody tr').count(), 8);
    await page.getByRole('button', { name: 'Denied entries' }).click();
    assert.equal(await page.locator('.ac-recent-preview tbody tr').count(), 1);
    assert.match(await page.locator('.ac-recent-preview tbody').innerText(), /Sarah Mitchell/);
    await page.getByRole('button', { name: 'View all', exact: true }).click();
    assert.equal(await page.locator('.ac-recent-preview tbody tr').count(), 8);
    const membershipRule = page.getByRole('switch', { name: 'Active membership required' });
    await membershipRule.uncheck();
    assert.match(await page.locator('.ac-rules-preview > small').innerText(), /3 of 4/);
    await membershipRule.focus();
    await page.keyboard.press('Space');
    assert(await membershipRule.isChecked());
    const missingAnchors = await page.locator('.ac-page a[href^="#"]').evaluateAll(links => links.filter(link => !document.getElementById(link.hash.slice(1))).map(link => link.hash));
    assert.deepEqual(missingAnchors, []);

    for (const theme of ['light', 'dark']) {
        await page.locator(`[data-theme-choice="${theme}"]`).first().evaluate(button => button.click());
        for (const width of [320, 390, 768, 1024, 1440, 1920]) {
            await page.setViewportSize({ width, height: 1000 });
            await page.evaluate(() => document.fonts.ready);
            await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
            await page.evaluate(() => window.scrollTo({ top: 0, behavior: 'instant' }));
            const layout = await page.evaluate(() => ({
                width: innerWidth, documentWidth: document.documentElement.scrollWidth,
                clipped: [...document.querySelectorAll('.ac-page h1, .ac-page h2, .ac-page h3, .ac-page p')].filter(el => el.clientWidth > 0 && el.scrollWidth > el.clientWidth + 2).map(el => ({ text: el.textContent, width: el.clientWidth, scroll: el.scrollWidth })),
                outsideViewport: [...document.querySelectorAll('.ac-page h1, .ac-page h2, .ac-page h3, .ac-page p, .ac-phone')].filter(element => { const rect = element.getBoundingClientRect(); return rect.width > 0 && (rect.left < -1 || rect.right > innerWidth + 1); }).map(element => element.textContent),
            }));
            assert(layout.documentWidth <= width + 1, `${theme} ${width}: page overflow ${layout.documentWidth}`);
            assert.deepEqual(layout.clipped, [], `${theme} ${width}: clipped text`);
            assert.deepEqual(layout.outsideViewport, [], `${theme} ${width}: content outside viewport`);
            report.push({ theme, ...layout });
            if ([390, 1440].includes(width)) {
                await page.screenshot({ path: `${output}/${theme}-${width}.png`, fullPage: true });
                if (width === 1440) await page.screenshot({ path: `${output}/${theme}-desktop-top.png` });
            }
        }
    }
    assert.deepEqual(await page.locator('.ac-page img').evaluateAll(images => images.filter(image => !image.complete || image.naturalWidth === 0).map(image => image.src)), []);

    // Both navigation surfaces must open the finished React page.
    for (const width of [1440, 390]) {
        await page.setViewportSize({ width, height: 1000 });
        await page.goto(`${base}/en/features`, { waitUntil: 'networkidle' });
        if (width === 390) await page.locator('[data-mk-nav-toggle]').click();
        const menu = page.locator(`[data-mk-${width === 390 ? 'mobile' : 'desktop'}-menu="platform"]`);
        await menu.locator('summary').click();
        await menu.locator('[data-mk-page-link="Access Control"]').click();
        await page.waitForURL(`${base}/en/features/cloud-access-control`);
        await page.locator('#marketing-access-control-root:not([hidden])').waitFor();
    }

    // Every feature/solution footer link now resolves to its own existing page.
    const destinations = await page.locator('.mk-footer-col').evaluateAll(groups => groups.filter(group => ['Features', 'Solutions'].includes(group.querySelector('h4').textContent.trim())).flatMap(group => [...group.querySelectorAll('a')].map(link => link.href)));
    assert.equal(destinations.length, 18);
    for (const destination of destinations) {
        assert(!destination.includes('#'), `Existing pages need direct links: ${destination}`);
        const result = await page.request.get(destination);
        assert.equal(result.status(), 200, destination);
    }
    for (const prefix of ['', '/en', '/fr']) {
        const legacy = await page.request.get(`${base}${prefix}/features/access-control`, { maxRedirects: 0 });
        assert.equal(legacy.status(), 404);
        assert.equal((await page.request.get(`${base}${prefix}/features/cloud-access-control`)).status(), 200);
    }
    const noJs = await browser.newContext({ javaScriptEnabled: false });
    const fallback = await noJs.newPage();
    await fallback.goto(`${base}/en/features/cloud-access-control`);
    assert(await fallback.locator('#marketing-access-control-fallback').isVisible());
    assert.deepEqual(await fallback.locator('.ig-feature').evaluateAll(links => links.filter(link => !document.getElementById(link.hash.slice(1))).map(link => link.hash)), []);
    await noJs.close();
    assert.deepEqual(errors, [], 'No browser runtime errors');
    await writeFile(`${output}/report.json`, JSON.stringify(report, null, 2));
    console.log('PASS: React controls, 12 responsive/theme layouts, desktop/mobile navigation, 18 linked feature/solution pages, localized routes, removed legacy URLs and no-JS fallback.');
} finally {
    await browser.close();
}
