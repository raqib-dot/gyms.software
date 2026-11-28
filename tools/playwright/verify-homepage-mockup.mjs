import assert from 'node:assert/strict';
import { mkdir, writeFile } from 'node:fs/promises';
import { chromium } from 'playwright';

const base = process.argv[2] ?? 'http://127.0.0.1:8010';
const output = 'storage/app/homepage-mockup-review';
await mkdir(output, { recursive: true });
const browser = await chromium.launch({ headless: true });
const errors = [];
const report = [];
try {
    const page = await browser.newPage({ reducedMotion: 'reduce' });
    page.on('pageerror', error => errors.push(error.message));
    const response = await page.goto(`${base}/en`, { waitUntil: 'networkidle' });
    assert.equal(response.status(), 200);
    assert.equal(await page.locator('#marketing-home-root .hp-home').count(), 1, 'The homepage must render in React.');
    assert.equal(await page.locator('.hp-feature-card').count(), 6);
    assert.equal(await page.getByRole('heading', { level: 1 }).count(), 1);
    await page.locator('.hp-home img').evaluateAll(images => Promise.all(images.map(async image => {
        image.loading = 'eager';
        await image.decode();
    })));
    assert.equal(await page.locator('.mk-nav').count(), 1);
    for (const width of [320, 390, 640, 680, 768, 1024, 1440, 1920]) {
        await page.setViewportSize({ width, height: 1000 });
        await page.evaluate(() => document.fonts.ready);
        const sizing = await page.evaluate(() => ({
            width: innerWidth,
            documentWidth: document.documentElement.scrollWidth,
            overflow: [...document.querySelectorAll('.hp-home h1, .hp-home h2, .hp-home h3, .hp-home p, .hp-home a, .hp-feature-card, .hp-plan')]
                .filter(el => !el.closest('.sr-only') && el.clientWidth && el.scrollWidth > el.clientWidth + 2)
                .map(el => ({ class: el.className, text: el.textContent.slice(0, 70) })),
        }));
        report.push(sizing);
        assert(sizing.documentWidth <= width + 1, `Document overflows at ${width}px`);
        assert.deepEqual(sizing.overflow, [], `Content overflows at ${width}px`);
        const unreadable = await page.locator('.hp-home').evaluate(root => [...root.querySelectorAll('*')]
            .filter(el => el.getBoundingClientRect().width && el.getBoundingClientRect().height && !el.closest('[aria-hidden="true"]'))
            .filter(el => [...el.childNodes].some(node => node.nodeType === Node.TEXT_NODE && node.textContent.trim()))
            .filter(el => parseFloat(getComputedStyle(el).fontSize) < (el.classList.contains('hp-eyebrow') || el.classList.contains('hp-hero-eyebrow') ? 12 : 14))
            .map(el => ({ text: el.textContent.slice(0, 50), size: getComputedStyle(el).fontSize })));
        assert.deepEqual(unreadable, [], `Readable text sizes must be retained at ${width}px`);
        assert(await page.locator('.hp-feature-heading p, .hp-operator-features p, .hp-plan-heading p, .hp-benefit p, .hp-trial p').evaluateAll(nodes => nodes.every(el => parseFloat(getComputedStyle(el).fontSize) >= 16)), 'Body descriptions must remain at least 16px.');
        if ([390, 768, 1440].includes(width)) {
            await page.screenshot({ path: `${output}/homepage-${width}.png`, fullPage: true });
        }
    }
    const links = await page.locator('.hp-home a').evaluateAll(nodes => nodes.map(a => a.getAttribute('href')));
    assert(links.every(href => href && href !== '#'), 'Every call to action must have a real destination.');
    const dashboardTabPromise = page.waitForEvent('popup');
    await page.getByRole('link', { name: 'View full-size dashboard image in a new tab' }).click();
    const dashboardTab = await dashboardTabPromise;
    await dashboardTab.waitForLoadState('domcontentloaded');
    assert(dashboardTab.url().endsWith('/images/dashboard-iron-paradise-ss1.png'));
    assert.equal(await dashboardTab.locator('img').evaluate(el => el.naturalWidth), 1407);
    await dashboardTab.close();
    await page.setViewportSize({ width: 390, height: 844 });
    await page.locator('[data-mk-nav-toggle]').click();
    assert.equal(await page.locator('[data-mk-nav-toggle]').getAttribute('aria-expanded'), 'true');
    await page.keyboard.press('Escape');
    assert.equal(await page.locator('[data-mk-nav-toggle]').getAttribute('aria-expanded'), 'false');
    for (const theme of ['light', 'dark']) {
        await page.locator(`[data-theme-choice="${theme}"]`).first().evaluate(el => el.click());
        assert.equal(await page.locator('body').getAttribute('data-theme'), theme);
    }
    const noScript = await browser.newPage({ javaScriptEnabled: false });
    await noScript.goto(`${base}/en`, { waitUntil: 'networkidle' });
    assert.equal(await noScript.getByRole('heading', { level: 1 }).count(), 1);
    assert.equal(await noScript.getByRole('link', { name: 'Privacy Policy', exact: true }).count(), 1);
    assert.equal(await noScript.getByRole('link', { name: 'Terms', exact: true }).count(), 1);
    await noScript.close();

    // Exercise server-driven states without changing the site's configuration.
    let emptyCatalog = false;
    await page.route(`${base}/en`, async route => {
        const response = await route.fetch();
        const html = await response.text();
        const body = html.replace(/(<script id="marketing-home-props"[^>]*>)(.*?)(<\/script>)/s, (_, open, json, close) => {
            const payload = JSON.parse(json);
            payload.signup = { open: false, closedMessage: 'Registration returns soon' };
            payload.packages = emptyCatalog ? [] : payload.packages.map(plan => ({ ...plan, price: '1,234.50', priceLabel: `${plan.symbol}1,234.50` }));
            return open + JSON.stringify(payload).replace(/</g, '\\u003c') + close;
        });
        await route.fulfill({ response, body });
    });
    await page.goto(`${base}/en`, { waitUntil: 'networkidle' });
    assert.equal(await page.locator('.hp-home a[href*="register"]').count(), 0, 'Closed signups must not link to registration.');
    assert(await page.locator('.hp-home [data-registration-waitlist]').count() >= 2, 'Closed signups turn the signup buttons into waitlist buttons.');
    for (const width of [320, 640, 768, 1024]) {
        await page.setViewportSize({ width, height: 900 });
        assert(await page.locator('.hp-price').evaluateAll(prices => prices.every(price => price.scrollWidth <= price.clientWidth + 2)), `Large package prices must fit at ${width}px.`);
    }
    emptyCatalog = true;
    await page.reload({ waitUntil: 'networkidle' });
    assert.equal(await page.locator('.hp-pricing').count(), 0, 'An empty catalog must not display invented pricing.');
    assert.equal(await page.locator('.hp-feature-card').count(), 6);
    await page.unroute(`${base}/en`);
    assert.deepEqual(errors, [], 'The homepage must not produce JavaScript errors.');
    await writeFile(`${output}/report.json`, JSON.stringify({ report, errors }, null, 2));
    console.log(`PASS: React homepage, six product previews, ${report.length} viewport sizes, images, links, navigation, theme controls, no-JS footer, closed signups, large prices and empty catalog.`);
} finally {
    await browser.close();
}
