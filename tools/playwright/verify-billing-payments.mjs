import assert from 'node:assert/strict';
import { mkdir, writeFile } from 'node:fs/promises';
import { chromium } from 'playwright';

const baseUrl = process.argv[2] ?? 'http://127.0.0.1:8013';
const output = 'storage/app/billing-payments-review';
await mkdir(output, { recursive: true });
const browser = await chromium.launch({ headless: true });
const checks = [];
try {
    const page = await browser.newPage({ viewport: { width: 1440, height: 1000 }, reducedMotion: 'reduce' });
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    const response = await page.goto(`${baseUrl}/features/billing-and-payments`, { waitUntil: 'networkidle' });
    assert.equal(response.status(), 200);
    await page.locator('#marketing-billing-and-payments-root:not([hidden])').waitFor();
    assert.equal(await page.locator('h1').count(), 1);
    assert.equal(await page.locator('.bp-section').count(), 5);
    assert.equal(await page.locator('.bp-shortcut').count(), 6);
    assert.equal(await page.locator('.bp-workflow-grid article').count(), 6);
    const brokenAnchors = await page.locator('.bp-page a[href^="#"]').evaluateAll(links => links.filter(link => !document.getElementById(link.hash.slice(1))).map(link => link.hash));
    assert.deepEqual(brokenAnchors, []);
    const payload = JSON.parse(await page.locator('#marketing-billing-and-payments-props').textContent());
    assert.equal(await page.locator('.bp-hero .bp-button-secondary').getAttribute('href'), payload.contactUrl);
    assert.equal(await page.locator('.bp-closing .bp-button-secondary').getAttribute('href'), payload.contactUrl);
    if (payload.signup.open) {
        assert.equal(await page.locator('.bp-hero .bp-actions a').first().getAttribute('href'), payload.signup.url);
        assert.equal(await page.locator('.bp-closing .bp-actions a').first().getAttribute('href'), payload.signup.url);
    }
    await page.locator('.bp-shortcuts a[href="#recovery"]').first().click();
    assert.equal(new URL(page.url()).hash, '#recovery');
    await page.locator('.bp-take-payment img').scrollIntoViewIfNeeded();
    await page.locator('.bp-take-payment img').evaluate(img => img.decode());
    for (const theme of ['light', 'dark']) {
        await page.locator(`[data-theme-choice="${theme}"]`).first().evaluate(button => button.click());
        for (const width of [320, 390, 768, 1024, 1440, 1920]) {
            await page.setViewportSize({ width, height: 1000 });
            await page.evaluate(() => document.fonts.ready);
            await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
            await page.evaluate(() => window.scrollTo({ top: 0, behavior: 'instant' }));
            const result = await page.evaluate(() => ({
                width: innerWidth,
                documentWidth: document.documentElement.scrollWidth,
                clipped: [...document.querySelectorAll('.bp-hero-copy h1, .bp-section-copy h2, .bp-section-copy p, .bp-shortcut p, .bp-benefit-grid p, .bp-workflow-grid p')]
                    .filter(el => el.clientWidth > 0 && el.scrollWidth > el.clientWidth + 2).map(el => el.textContent),
                offscreen: [...document.querySelectorAll('.bp-shortcut, .bp-app, .bp-recovery, .bp-invoices, .bp-phone, .bp-front-desk, .bp-payment-history')].filter(el => {
                    const rect = el.getBoundingClientRect();
                    return rect.left < -1 || rect.right > innerWidth + 1;
                }).map(el => el.className),
                brokenImages: [...document.querySelectorAll('.bp-page img')].filter(img => !img.complete || img.naturalWidth === 0).map(img => img.src),
            }));
            assert(result.documentWidth <= width + 1, `${theme} ${width}: horizontal overflow`);
            assert.deepEqual(result.clipped, [], `${theme} ${width}: clipped reading text`);
            assert.deepEqual(result.offscreen, [], `${theme} ${width}: preview or card outside the viewport`);
            assert.deepEqual(result.brokenImages, []);
            checks.push({ theme, ...result });
            if ([390, 1440].includes(width)) {
                await page.screenshot({ path: `${output}/${theme}-${width}.png`, fullPage: true });
                await page.screenshot({ path: `${output}/${theme}-${width}-top.png` });
            }
        }
    }
    const noJs = await browser.newContext({ javaScriptEnabled: false });
    const fallback = await noJs.newPage();
    await fallback.goto(`${baseUrl}/en/features/billing-and-payments`);
    assert(await fallback.locator('#marketing-billing-and-payments-fallback').isVisible());
    assert.equal(await fallback.locator('h1').count(), 1);
    assert.equal(await fallback.locator('#self-service').count(), 1);
    await noJs.close();
    for (const locale of ['en', 'fr']) {
        const localized = await page.request.get(`${baseUrl}/${locale}/features/billing-and-payments`);
        assert.equal(localized.status(), 200);
    }
    const closedSignup = await browser.newPage({ viewport: { width: 390, height: 844 } });
    await closedSignup.route('**/features/billing-and-payments?review=closed', async route => {
        const response = await route.fetch();
        const html = (await response.text()).replace(/(<script id="marketing-billing-and-payments-props"[^>]*>)(.*?)(<\/script>)/s, (_, start, raw, end) => {
            const data = JSON.parse(raw);
            data.signup.open = false;
            data.signup.closedMessage = 'Registration will reopen soon';
            return start + JSON.stringify(data) + end;
        });
        await route.fulfill({ response, body: html });
    });
    await closedSignup.goto(`${baseUrl}/features/billing-and-payments?review=closed`, { waitUntil: 'networkidle' });
    await closedSignup.locator('.bp-hero [data-registration-waitlist]').click();
    await closedSignup.getByRole('dialog').waitFor();
    await closedSignup.keyboard.press('Escape');
    await closedSignup.getByRole('dialog').waitFor({ state: 'hidden' });
    assert.equal(await closedSignup.locator('.bp-closing [data-registration-waitlist]').count(), 1);
    await closedSignup.close();
    assert.deepEqual(errors, []);
    await writeFile(`${output}/report.json`, JSON.stringify({ checks, runtimeErrors: errors }, null, 2));
    console.log(`Verified anchors, trial/demo links, waitlist dialog, localized routes, fallback and ${checks.length} viewport/theme combinations. Screenshots: ${output}`);
} finally {
    await browser.close();
}
