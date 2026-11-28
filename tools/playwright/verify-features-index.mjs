import assert from 'node:assert/strict';
import { mkdir, writeFile } from 'node:fs/promises';
import { chromium } from 'playwright';

const baseUrl = process.argv[2] ?? 'http://127.0.0.1:8013';
const output = 'storage/app/features-index-review';
await mkdir(output, { recursive: true });
const browser = await chromium.launch({ headless: true });
const checks = [];
try {
    const page = await browser.newPage({ viewport: { width: 1440, height: 1000 }, reducedMotion: 'reduce' });
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    const response = await page.goto(`${baseUrl}/en/features`, { waitUntil: 'networkidle' });
    assert.equal(response.status(), 200);
    await page.locator('#marketing-features-index-root:not([hidden])').waitFor();
    assert.equal(await page.locator('h1').count(), 1);
    assert.equal(await page.locator('.fx-card').count(), 11);
    assert.equal(await page.locator('.fx-menu-tile').count(), 12);
    assert.equal(await page.locator('#marketing-features-index-fallback').count(), 0);
    const payload = JSON.parse(await page.locator('#marketing-features-index-props').textContent());
    for (const category of payload.categories) {
        const link = page.locator(`.fx-menu a[href="#feat-${category.slug}"]`);
        await link.evaluate(element => element.click());
        assert.equal(new URL(page.url()).hash, `#feat-${category.slug}`);
        await page.locator(`#feat-${category.slug}`).waitFor({ state: 'visible' });
        assert.equal(await page.locator(`#feat-${category.slug} .fx-feature-link`).getAttribute('href'), category.href);
    }
    assert.equal(await page.locator('.fx-hero .fx-button-secondary').getAttribute('href'), payload.pricingUrl);
    if (payload.signup.open) {
        for (const selector of ['.fx-hero .fx-button-primary', '.fx-trial-tile', '.fx-closing .fx-button-primary']) {
            assert.equal(await page.locator(selector).getAttribute('href'), payload.signup.url);
        }
    }

    const homepage = await browser.newPage({ reducedMotion: 'reduce' });
    await homepage.goto(`${baseUrl}/en`, { waitUntil: 'networkidle' });
    const measurements = async (target, selector) => target.locator(selector).first().evaluate(el => {
        const rect = el.getBoundingClientRect();
        const heading = getComputedStyle(document.querySelector('main h1'));
        return { left: rect.left, width: rect.width, fontSize: heading.fontSize, lineHeight: heading.lineHeight };
    });
    for (const theme of ['light', 'dark']) {
        await page.locator(`[data-theme-choice="${theme}"]`).first().evaluate(button => button.click());
        for (const width of [320, 390, 640, 768, 1024, 1440, 1920, 2560]) {
            for (const target of [page, homepage]) {
                await target.setViewportSize({ width, height: 1000 });
                await target.evaluate(() => document.fonts.ready);
                await target.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
            }
            await page.evaluate(() => scrollTo({ top: 0, behavior: 'instant' }));
            assert.deepEqual(await measurements(page, '.fx-container'), await measurements(homepage, '.hp-container'), `${theme} ${width}: homepage width or heading size differs`);
            const result = await page.evaluate(() => ({
                width: innerWidth,
                documentWidth: document.documentElement.scrollWidth,
                clipped: [...document.querySelectorAll('.fx-hero-copy h1, .fx-card h2, .fx-card p, .fx-checklist li, .fx-menu-tile, .fx-closing h2')]
                    .filter(el => el.scrollWidth > el.clientWidth + 2).map(el => el.className || el.tagName),
                outside: [...document.querySelectorAll('.fx-menu-tile, .fx-card, .fx-closing, .fx-annotation')].filter(el => {
                    const rect = el.getBoundingClientRect();
                    return rect.width > 0 && (rect.left < -1 || rect.right > innerWidth + 1);
                }).map(el => el.className),
            }));
            assert(result.documentWidth <= width + 1, `${theme} ${width}: horizontal overflow`);
            assert.deepEqual(result.clipped, [], `${theme} ${width}: clipped text`);
            assert.deepEqual(result.outside, [], `${theme} ${width}: content outside viewport`);
            checks.push({ theme, ...result });
            if ([390, 1440].includes(width)) {
                await page.screenshot({ path: `${output}/${theme}-${width}.png`, fullPage: true });
                await page.screenshot({ path: `${output}/${theme}-${width}-top.png` });
            }
        }
    }
    await homepage.close();

    await page.goto(`${baseUrl}/en/features#feat-billing`, { waitUntil: 'networkidle' });
    await page.locator('#marketing-features-index-root:not([hidden])').waitFor();
    await page.waitForFunction(() => {
        const top = document.getElementById('feat-billing').getBoundingClientRect().top;
        return top >= 78 && top < 200;
    });
    const top = await page.locator('#feat-billing').evaluate(el => el.getBoundingClientRect().top);
    assert(top >= 78 && top < 200, `Deep link covered by header or not restored: ${top}`);
    const noJs = await browser.newContext({ javaScriptEnabled: false });
    const fallback = await noJs.newPage();
    await fallback.goto(`${baseUrl}/en/features`, { waitUntil: 'networkidle' });
    assert(await fallback.locator('#marketing-features-index-fallback').isVisible());
    assert.equal(await fallback.locator('h1').count(), 1);
    assert.equal(await fallback.locator('.fx-card').count(), 11);
    assert.equal(await fallback.locator('.fx-menu-tile').count(), 12);
    await noJs.close();

    for (const uri of ['/features', '/en/features', '/fr/features']) {
        assert.equal((await page.request.get(`${baseUrl}${uri}`)).status(), 200);
    }
    const closed = await browser.newPage({ viewport: { width: 320, height: 850 } });
    closed.on('pageerror', error => errors.push(error.message));
    await closed.route('**/features?review=closed', async route => {
        const result = await route.fetch();
        const html = (await result.text()).replace(/(<script id="marketing-features-index-props"[^>]*>)(.*?)(<\/script>)/s, (_, start, raw, end) => {
            const data = JSON.parse(raw);
            data.signup.open = false;
            data.signup.closedMessage = 'Notify me when registration opens';
            return start + JSON.stringify(data) + end;
        });
        await route.fulfill({ response: result, body: html });
    });
    await closed.goto(`${baseUrl}/en/features?review=closed`, { waitUntil: 'networkidle' });
    for (const selector of ['.fx-hero .fx-button-primary', '.fx-trial-tile', '.fx-closing .fx-button-primary']) {
        await closed.locator(selector).click();
        await closed.getByRole('dialog').waitFor();
        await closed.keyboard.press('Escape');
        await closed.getByRole('dialog').waitFor({ state: 'hidden' });
    }
    assert.equal(await closed.locator('.fx-page a').evaluateAll((links, signupUrl) => links.filter(link => link.href === signupUrl).length, payload.signup.url), 0);
    assert(await closed.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1));
    assert.deepEqual(errors, []);
    await writeFile(`${output}/report.json`, JSON.stringify(checks, null, 2));
    console.log(`Verified 11 feature anchors, detail links, trial/pricing actions, three waitlist controls, deep links, localized routes, fallback and ${checks.length} viewport/theme combinations. Homepage widths and heading sizes match.`);
} finally {
    await browser.close();
}
