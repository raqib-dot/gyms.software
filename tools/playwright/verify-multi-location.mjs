import assert from 'node:assert/strict';
import { mkdir, writeFile } from 'node:fs/promises';
import { chromium } from 'playwright';

const baseUrl = process.argv[2] ?? 'http://127.0.0.1:8013';
const output = 'storage/app/multi-location-review';
await mkdir(output, { recursive: true });
const browser = await chromium.launch({ headless: true });
const checks = [];
try {
    const page = await browser.newPage({ viewport: { width: 1440, height: 1000 }, reducedMotion: 'reduce' });
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    assert.equal((await page.goto(`${baseUrl}/en/features/multi-location`, { waitUntil: 'networkidle' })).status(), 200);
    await page.locator('#marketing-multi-location-root:not([hidden])').waitFor();
    assert.equal(await page.locator('h1').count(), 1);
    assert.equal(await page.locator('.ml-shortcut').count(), 6);
    assert.equal(await page.locator('.ml-section').count(), 5);
    assert.equal(await page.locator('.ml-steps article').count(), 6);
    assert.equal(await page.locator('#marketing-multi-location-fallback').count(), 0);
    const payload = JSON.parse(await page.locator('#marketing-multi-location-props').textContent());
    for (const feature of payload.copy.features) {
        await page.locator(`.ml-shortcuts a[href="#${feature.target}"]`).first().evaluate(link => link.click());
        assert.equal(new URL(page.url()).hash, `#${feature.target}`);
        await page.locator(`.ml-section#${feature.target}`).waitFor({ state: 'visible' });
    }
    for (const selector of ['.ml-hero', '.ml-closing']) {
        assert.equal(await page.locator(`${selector} .ml-button-secondary`).getAttribute('href'), payload.contactUrl);
        if (payload.signup.open) assert.equal(await page.locator(`${selector} .ml-button:not(.ml-button-secondary)`).getAttribute('href'), payload.signup.url);
    }
    await page.locator('.ml-access-scene').scrollIntoViewIfNeeded();
    await page.locator('.ml-scene-photo').evaluate(img => img.decode());
    await page.locator('.ml-member-summary img').first().evaluate(img => img.decode());
    await page.evaluate(async url => { const img = new Image(); img.src = url; await img.decode(); }, payload.images.locations);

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
            assert.deepEqual(await measurements(page, '.ml-container'), await measurements(homepage, '.hp-container'), `${theme} ${width}: homepage width or heading size differs`);
            const result = await page.evaluate(() => ({
                width: innerWidth,
                documentWidth: document.documentElement.scrollWidth,
                clipped: [...document.querySelectorAll('.ml-hero-copy h1, .ml-section-copy h2, .ml-section-copy p, .ml-checklist li, .ml-shortcut, .ml-benefits-grid article, .ml-steps article, .ml-closing h2')]
                    .filter(el => el.scrollWidth > el.clientWidth + 2).map(el => el.className || el.tagName),
                outside: [...document.querySelectorAll('.ml-shortcut, .ml-section, .ml-section-visual, .ml-hero-visual, .ml-closing')].filter(el => {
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

    await page.goto(`${baseUrl}/en/features/multi-location#branding`, { waitUntil: 'networkidle' });
    await page.locator('#marketing-multi-location-root:not([hidden])').waitFor();
    await page.waitForFunction(() => {
        const top = document.getElementById('branding').getBoundingClientRect().top;
        return top >= 78 && top < 200;
    });
    const noJs = await browser.newContext({ javaScriptEnabled: false });
    const fallback = await noJs.newPage();
    await fallback.goto(`${baseUrl}/en/features/multi-location`, { waitUntil: 'networkidle' });
    assert(await fallback.locator('#marketing-multi-location-fallback').isVisible());
    assert.equal(await fallback.locator('h1').count(), 1);
    assert.equal(await fallback.locator('.ig-fallback-section').count(), 5);
    await noJs.close();
    for (const uri of ['/features/multi-location', '/en/features/multi-location', '/fr/features/multi-location']) {
        assert.equal((await page.request.get(`${baseUrl}${uri}`)).status(), 200);
    }
    const closed = await browser.newPage({ viewport: { width: 320, height: 850 } });
    closed.on('pageerror', error => errors.push(error.message));
    await closed.route('**/multi-location?review=closed', async route => {
        const result = await route.fetch();
        const html = (await result.text()).replace(/(<script id="marketing-multi-location-props"[^>]*>)(.*?)(<\/script>)/s, (_, start, raw, end) => {
            const data = JSON.parse(raw);
            data.signup.open = false;
            data.signup.closedMessage = 'Notify me when registration opens';
            return start + JSON.stringify(data) + end;
        });
        await route.fulfill({ response: result, body: html });
    });
    await closed.goto(`${baseUrl}/en/features/multi-location?review=closed`, { waitUntil: 'networkidle' });
    for (const selector of ['.ml-hero .ml-button:not(.ml-button-secondary)', '.ml-closing .ml-button:not(.ml-button-secondary)']) {
        await closed.locator(selector).click();
        await closed.getByRole('dialog').waitFor();
        await closed.keyboard.press('Escape');
        await closed.getByRole('dialog').waitFor({ state: 'hidden' });
    }
    assert.equal(await closed.locator('.ml-page a').evaluateAll((links, signupUrl) => links.filter(link => link.href === signupUrl).length, payload.signup.url), 0);
    assert(await closed.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1));
    assert.deepEqual(errors, []);
    await writeFile(`${output}/report.json`, JSON.stringify(checks, null, 2));
    console.log(`Verified six shortcut anchors, demo/trial actions, both waitlist controls, deep links, localized routes, image loading, no-JS fallback and ${checks.length} viewport/theme combinations. Homepage widths and heading sizes match.`);
} finally {
    await browser.close();
}
