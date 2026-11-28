import assert from 'node:assert/strict';
import { mkdir, writeFile } from 'node:fs/promises';
import { chromium } from 'playwright';

const baseUrl = process.argv[2] ?? 'http://127.0.0.1:8013';
const output = 'storage/app/staff-management-review';
await mkdir(output, { recursive: true });
const browser = await chromium.launch({ headless: true });
const checks = [];
try {
    const page = await browser.newPage({ viewport: { width: 1440, height: 1000 }, reducedMotion: 'reduce' });
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    const response = await page.goto(`${baseUrl}/features/staff-management`, { waitUntil: 'networkidle' });
    assert.equal(response.status(), 200);
    await page.locator('#marketing-staff-management-root:not([hidden])').waitFor();
    assert.equal(await page.locator('h1').count(), 1);
    assert.equal(await page.locator('.sm-section').count(), 6);
    assert.equal(await page.locator('.sm-steps article').count(), 6);
    const brokenAnchors = await page.locator('.sm-page a[href^="#"]').evaluateAll(links => links.filter(link => !document.getElementById(link.hash.slice(1))).map(link => link.hash));
    assert.deepEqual(brokenAnchors, []);
    const payload = JSON.parse(await page.locator('#marketing-staff-management-props').textContent());
    assert.equal(await page.locator('.sm-hero .sm-actions a').first().getAttribute('href'), payload.contactUrl);
    if (payload.signup.open) {
        assert.equal(await page.locator('.sm-hero .sm-button-secondary').getAttribute('href'), payload.signup.url);
        assert.equal(await page.locator('.sm-closing .sm-button-secondary').getAttribute('href'), payload.signup.url);
    } else {
        await page.locator('.sm-hero .sm-button-secondary').click();
        await page.getByRole('dialog').waitFor();
        await page.keyboard.press('Escape');
    }
    await page.locator('.sm-shortcuts a[href="#security"]').click();
    assert.equal(new URL(page.url()).hash, '#security');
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
                clipped: [...document.querySelectorAll('.sm-hero-copy h1, .sm-section-copy h2, .sm-section-copy p, .sm-shortcut p, .sm-benefit-grid p, .sm-steps p')]
                    .filter(el => el.clientWidth > 0 && el.scrollWidth > el.clientWidth + 2).map(el => el.textContent),
                brokenImages: [...document.querySelectorAll('.sm-page img')].filter(img => !img.complete || img.naturalWidth === 0).map(img => img.src),
                offscreenCards: [...document.querySelectorAll('.sm-shortcut')].filter(el => {
                    const rect = el.getBoundingClientRect();
                    return rect.left < 0 || rect.right > innerWidth + 1;
                }).map(el => el.textContent),
            }));
            assert(result.documentWidth <= width + 1, `${theme} ${width}: horizontal overflow`);
            assert.deepEqual(result.clipped, [], `${theme} ${width}: clipped reading text`);
            assert.deepEqual(result.brokenImages, []);
            assert.deepEqual(result.offscreenCards, [], `${theme} ${width}: feature cards outside the viewport`);
            checks.push({ theme, ...result });
            if ([390, 1440].includes(width)) {
                await page.screenshot({ path: `${output}/${theme}-${width}.png`, fullPage: true });
                if (width === 1440) await page.screenshot({ path: `${output}/${theme}-desktop-top.png` });
            }
        }
    }
    const noJs = await browser.newContext({ javaScriptEnabled: false });
    const fallback = await noJs.newPage();
    await fallback.goto(`${baseUrl}/en/features/staff-management`);
    assert(await fallback.locator('#marketing-staff-management-fallback').isVisible());
    assert.equal(await fallback.locator('h1').count(), 1);
    assert.equal(await fallback.locator('#team').count(), 1);
    await noJs.close();
    for (const locale of ['en', 'fr']) {
        const localized = await page.request.get(`${baseUrl}/${locale}/features/staff-management`);
        assert.equal(localized.status(), 200);
    }
    // Exercise closed registration without changing the shared development database.
    const closedSignup = await browser.newPage({ viewport: { width: 390, height: 844 } });
    await closedSignup.route('**/features/staff-management?review=closed', async route => {
        const response = await route.fetch();
        const html = (await response.text()).replace(/(<script id="marketing-staff-management-props"[^>]*>)(.*?)(<\/script>)/s, (_, start, raw, end) => {
            const data = JSON.parse(raw);
            data.signup.open = false;
            data.signup.closedMessage = 'Registration will reopen soon';
            return start + JSON.stringify(data) + end;
        });
        await route.fulfill({ response, body: html });
    });
    await closedSignup.goto(`${baseUrl}/features/staff-management?review=closed`, { waitUntil: 'networkidle' });
    await closedSignup.locator('.sm-hero .sm-button-secondary').click();
    await closedSignup.getByRole('dialog').waitFor();
    await closedSignup.keyboard.press('Escape');
    await closedSignup.getByRole('dialog').waitFor({ state: 'hidden' });
    assert.equal(await closedSignup.locator('.sm-closing [data-registration-waitlist]').count(), 1);
    await closedSignup.close();
    assert.deepEqual(errors, []);
    await writeFile(`${output}/report.json`, JSON.stringify({ checks, runtimeErrors: errors }, null, 2));
    console.log(`Verified anchors, CTA destinations, closed-signup dialog, localized routes, fallback and ${checks.length} viewport/theme combinations. Screenshots: ${output}`);
} finally {
    await browser.close();
}
