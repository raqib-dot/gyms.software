// npm run build && node tools/playwright/verify-boxing-solution.mjs http://127.0.0.1:8010
// Signup variations only change the browser response. No account or setting is changed.
import assert from 'node:assert/strict';
import { mkdir, writeFile } from 'node:fs/promises';
import { chromium } from 'playwright';

const base = process.argv[2] ?? 'http://127.0.0.1:8010';
const path = '/en/solutions/boxing-gym-management-software';
const output = 'storage/app/boxing-page-review';
await mkdir(output, { recursive: true });
const browser = await chromium.launch();
const context = await browser.newContext({ viewport: { width: 1366, height: 1000 }, reducedMotion: 'reduce' });
const page = await context.newPage();
const errors = [];
const report = [];
page.on('pageerror', error => errors.push(error.message));
let signupOpen = true;
const closedMessage = 'Notify me when registration opens';
await page.route(`**${path}`, async route => {
    const response = await route.fetch();
    const html = (await response.text()).replace(/(<script id="marketing-boxing-props"[^>]*>)(.*?)(<\/script>)/s, (_, start, data, end) => {
        const payload = JSON.parse(data);
        payload.signup.open = signupOpen;
        payload.signup.closedMessage = closedMessage;
        return start + JSON.stringify(payload).replaceAll('<', '\\u003c').replaceAll('>', '\\u003e') + end;
    });
    await route.fulfill({ response, body: html });
});

try {
    const response = await page.goto(base + path, { waitUntil: 'networkidle' });
    assert.equal(response.status(), 200);
    await page.locator('#marketing-boxing-root').waitFor({ state: 'visible' });
    assert.equal(await page.locator('#marketing-boxing-fallback').count(), 0);
    assert.equal(await page.locator('h1').count(), 1);
    assert.equal(await page.locator('.ig-feature').count(), 7);
    assert.equal(await page.locator('link[rel="canonical"]').getAttribute('href'), base + path);
    assert.equal(await page.locator('a[href$="/register"]').count(), 1);
    await page.locator('main img').evaluateAll(images => Promise.all(images.map(async image => { image.loading = 'eager'; await image.decode(); })));
    await page.evaluate(() => document.fonts.ready);
    await page.screenshot({ path: `${output}/desktop-light.png`, fullPage: true });
    await page.locator('.ig-hero').screenshot({ path: `${output}/hero-desktop.png` });

    assert.equal(await page.locator('.bx-session-table tbody tr').count(), 6);
    await page.getByRole('button', { name: 'This week', exact: true }).click();
    assert.equal(await page.locator('.bx-session-table tbody tr').count(), 9);
    await page.getByRole('button', { name: 'All classes', exact: true }).click();
    assert.equal(await page.locator('.bx-session-table tbody tr').count(), 11);
    await page.getByRole('button', { name: 'Today', exact: true }).click();
    assert.equal(await page.locator('.bx-session-table tbody tr').count(), 6);
    await page.getByLabel('Booking chart period').selectOption('month');
    assert.equal(await page.getByRole('img', { name: 'Illustrative class bookings over the last 30 days' }).count(), 1);
    await page.getByLabel('Booking chart period').selectOption('week');

    for (const theme of ['light', 'dark']) {
        await page.locator(`[data-theme-choice="${theme}"]`).first().evaluate(element => element.click());
        for (const width of [320, 390, 540, 768, 860, 861, 1024, 1366]) {
            await page.setViewportSize({ width, height: 1000 });
            await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
            const layout = await page.evaluate(() => {
                const root = document.querySelector('#marketing-boxing-root');
                const ids = [...document.querySelectorAll('[id]')].map(el => el.id);
                return {
                    documentWidth: document.documentElement.scrollWidth,
                    viewport: innerWidth,
                    overflow: [...root.querySelectorAll('div, a, p, h1, h2, h3, li, figure')].filter(el => el.clientWidth > 0 && el.scrollWidth > el.clientWidth + 2).map(el => ({ className: el.className, width: el.clientWidth, scroll: el.scrollWidth })),
                    duplicateIds: ids.filter((id, index) => ids.indexOf(id) !== index),
                };
            });
            report.push({ theme, width, ...layout });
            await page.evaluate(() => scrollTo(0, 0));
            await page.locator('.bx-upcoming a').click({ trial: true, timeout: 3000 });
            if (width === 390 || width === 1366) {
                await page.evaluate(() => scrollTo(0, 0));
                await page.screenshot({ path: `${output}/${width}-${theme}.png`, fullPage: true });
                if (width === 390) {
                    await page.locator('.ig-hero').screenshot({ path: `${output}/mobile-hero-${theme}.png` });
                    await page.locator('#payments').screenshot({ path: `${output}/mobile-payments-${theme}.png` });
                }
            }
        }
    }
    await writeFile(`${output}/layout-report.json`, JSON.stringify(report, null, 2));
    for (const layout of report) {
        assert(layout.documentWidth <= layout.viewport, `Page overflow at ${layout.width} ${layout.theme}`);
        assert.deepEqual(layout.duplicateIds, [], 'IDs must remain unique');
        assert.deepEqual(layout.overflow, [], `Internal overflow at ${layout.width} ${layout.theme}`);
    }

    await page.setViewportSize({ width: 1366, height: 1000 });
    await page.locator('[data-theme-choice="light"]').first().evaluate(element => element.click());
    await page.locator('.bx-upcoming a').click();
    await page.waitForURL('**#operations');
    for (const card of await page.locator('.ig-feature').all()) {
        const anchor = await card.getAttribute('href');
        assert.equal(await page.locator(anchor).count(), 1);
    }
    await page.locator('.ig-feature').nth(1).click();
    await page.waitForURL('**#bookings');
    await page.waitForTimeout(300);
    assert((await page.locator('#bookings').boundingBox()).y >= 75, 'The fixed header must not cover the section heading.');
    await page.locator('.ig-hero .ig-button').click();
    await page.waitForURL('**/en/contact');
    assert.equal((await page.request.get(base + '/en/contact')).status(), 200);

    // Follow the same boxing links a visitor uses from other marketing pages.
    await page.goto(base + '/en/solutions', { waitUntil: 'networkidle' });
    const menu = page.locator('[data-mk-desktop-menu="solutions"]');
    await menu.locator('summary').click();
    const desktopLink = menu.locator('[data-mk-page-link="Boxing Studio"]');
    assert.equal(await desktopLink.getAttribute('href'), base + path);
    await desktopLink.click();
    await page.waitForURL(base + path);
    await page.locator('#marketing-boxing-root').waitFor({ state: 'visible' });
    await page.locator('.mk-footer').getByRole('link', { name: 'Boxing Studio', exact: true }).click();
    await page.waitForURL(base + path);

    // All feature and illustrative product buttons have real destination anchors.
    const destinations = await page.locator('#marketing-boxing-root a').evaluateAll(links => [...new Set(links.map(link => link.href))]);
    const features = await context.newPage();
    assert.equal((await features.goto(base + '/en/features')).status(), 200);
    for (const destination of destinations) {
        const url = new URL(destination);
        if (url.pathname === '/en/features') assert.equal(await features.locator(url.hash).count(), 1, destination);
        else if (url.pathname === path) assert.equal(await page.locator(url.hash).count(), 1, destination);
        else assert(['/en/contact', '/register'].includes(url.pathname), `Unexpected CTA: ${destination}`);
    }
    await page.locator('.bx-plan-link').first().click();
    await page.waitForURL('**/en/features#feat-members');
    await features.close();

    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto(base + '/en/solutions', { waitUntil: 'networkidle' });
    await page.locator('[data-mk-nav-toggle]').click();
    const mobileMenu = page.locator('[data-mk-mobile-menu="solutions"]');
    await mobileMenu.locator('summary').click();
    await mobileMenu.locator('[data-mk-page-link="Boxing Studio"]').click();
    await page.waitForURL(base + path);
    await page.locator('#marketing-boxing-root').waitFor({ state: 'visible' });
    const redirect = await page.request.get(base + '/solutions/boxing-gym-management-software', { maxRedirects: 0 });
    assert.equal(redirect.status(), 302);
    assert.equal(redirect.headers().location, base + path);
    const sitemap = await page.request.get(base + '/sitemap.xml');
    assert.equal(sitemap.status(), 200);
    assert((await sitemap.text()).includes(base + path));

    signupOpen = false;
    await page.goto(base + path, { waitUntil: 'networkidle' });
    await page.locator('#marketing-boxing-root').waitFor({ state: 'visible' });
    assert.equal(await page.locator('a[href$="/register"]').count(), 0);
    await page.getByRole('button', { name: closedMessage, exact: true }).click();
    await page.locator('.rw-dialog[open]').waitFor();
    await page.locator('.rw-close').click();
    assert.equal(await page.locator('.rw-dialog[open]').count(), 0);

    await page.goto(base + '/fr/solutions/boxing-gym-management-software', { waitUntil: 'networkidle' });
    await page.locator('#marketing-boxing-root').waitFor({ state: 'visible' });
    assert.equal(await page.locator('link[rel="canonical"]').getAttribute('href'), base + '/fr/solutions/boxing-gym-management-software');
    assert.equal(await page.locator('.ig-hero .ig-button').getAttribute('href'), base + '/fr/contact');

    const fallbackContext = await browser.newContext({ javaScriptEnabled: false });
    const fallback = await fallbackContext.newPage();
    assert.equal((await fallback.goto(base + path)).status(), 200);
    assert(await fallback.locator('#marketing-boxing-fallback').isVisible());
    assert.equal(await fallback.locator('h1').count(), 1);
    assert.equal(await fallback.locator('.ig-fallback-section').count(), 4);
    await fallbackContext.close();
    assert.deepEqual(errors, []);
    console.log(`PASS: ${report.length} responsive/theme layouts, photos, chart/timetable, CTA destinations, footer and desktop/mobile menu links, redirect/sitemap, signup/waitlist, French locale and no-JavaScript fallback.`);
    console.log(`Screenshots and report: ${output}`);
} finally {
    await browser.close();
}

