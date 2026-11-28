import assert from 'node:assert/strict';
import { mkdir, writeFile } from 'node:fs/promises';
import { chromium } from 'playwright';

const baseUrl = process.argv[2] ?? 'http://127.0.0.1:8011';
const output = 'storage/app/class-scheduling-review';
await mkdir(output, { recursive: true });
const browser = await chromium.launch({ headless: true });
const report = [];
try {
    const page = await browser.newPage({ viewport: { width: 1440, height: 1000 }, reducedMotion: 'reduce' });
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    const response = await page.goto(`${baseUrl}/features/class-scheduling`, { waitUntil: 'networkidle' });
    assert.equal(response.status(), 200);
    await page.locator('#marketing-class-scheduling-root:not([hidden])').waitFor();
    const booking = page.getByRole('region', { name: 'Try the class booking preview' });
    await booking.getByRole('button', { name: 'Book Yoga in this preview', exact: true }).click({ timeout: 3000 });
    assert.match(await booking.locator('[role="status"]').innerText(), /Yoga booked/);
    assert.match(await booking.locator('.cs-booking-row').first().innerText(), /13\/20/);
    await booking.getByRole('button', { name: 'Tue 13 May', exact: true }).click();
    assert.equal(await booking.getByRole('button', { name: 'Book Yoga in this preview', exact: true }).count(), 1);
    await booking.getByRole('button', { name: 'Mon 12 May', exact: true }).click();
    await booking.getByRole('button', { name: 'Cancel Yoga in this preview', exact: true }).click();
    assert.match(await booking.locator('.cs-booking-row').first().innerText(), /12\/20/);
    assert.equal(await page.locator('h1').count(), 1);
    const brokenAnchors = await page.locator('.cs-page a[href^="#"]').evaluateAll(links => links.filter(link => !document.getElementById(link.hash.slice(1))).map(link => link.hash));
    assert.deepEqual(brokenAnchors, []);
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
                clipped: [...document.querySelectorAll('.cs-hero-copy h1, .cs-section-copy h2, .cs-section-copy p, .cs-shortcut p, .cs-benefit p, .cs-step p')]
                    .filter(el => el.clientWidth > 0 && el.scrollWidth > el.clientWidth + 2).map(el => el.textContent),
            }));
            assert(layout.documentWidth <= width + 1, `${theme} ${width}: page overflows`);
            assert.deepEqual(layout.clipped, [], `${theme} ${width}: reading text clipped`);
            report.push({ theme, ...layout });
            if ([390, 1440].includes(width)) {
                await page.screenshot({ path: `${output}/${theme}-${width}.png`, fullPage: true });
                if (width === 1440) await page.screenshot({ path: `${output}/${theme}-desktop-top.png` });
            }
        }
    }
    const noJs = await browser.newContext({ javaScriptEnabled: false });
    const fallback = await noJs.newPage();
    await fallback.goto(`${baseUrl}/en/features/class-scheduling`);
    assert(await fallback.locator('#marketing-class-scheduling-fallback').isVisible());
    assert.equal(await fallback.locator('h1').count(), 1);
    await noJs.close();
    for (const locale of ['en', 'fr']) {
        const localized = await page.request.get(`${baseUrl}/${locale}/features/class-scheduling`);
        assert.equal(localized.status(), 200);
    }
    assert.deepEqual(errors, []);
    await writeFile(`${output}/report.json`, JSON.stringify({ checks: report, runtimeErrors: errors }, null, 2));
    console.log(`Verified booking/cancellation/day state, anchors, localized routes, fallback and ${report.length} viewport/theme combinations. Screenshots: ${output}`);
} finally {
    await browser.close();
}
