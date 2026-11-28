// npm run build && node tools/playwright/verify-gyms-solution.mjs http://127.0.0.1:8010
// Append "yoga", "personal-training", "cycling" or "wellness" to verify the other solution pages.
// Signup state is overridden only in the browser response; no settings or accounts are changed.
import assert from 'node:assert/strict';
import { mkdir, writeFile } from 'node:fs/promises';
import { chromium } from 'playwright';

const base = process.argv[2] ?? 'http://127.0.0.1:8010';
const key = process.argv[3] ?? 'gyms';
const pages = {
    gyms: { navLabel: 'Gym', anchor: 'check-ins', fallbackHeading: 'Make check-ins simple.', path: '/en/solutions/gyms' },
    yoga: { navLabel: 'Yoga', anchor: 'bookings', fallbackHeading: 'Make class booking effortless.', path: '/en/solutions/yoga-studio-management' },
    'personal-training': { navLabel: 'PT Studio', anchor: 'bookings', fallbackHeading: 'Make session booking effortless.', path: '/en/solutions/personal-trainer-software' },
    cycling: { navLabel: 'Cycling', anchor: 'bookings', fallbackHeading: 'Make class booking effortless.', path: '/en/solutions/cycling-studio-software' },
    wellness: { navLabel: 'Wellness', anchor: 'bookings', fallbackHeading: 'Make session booking effortless.', path: '/en/solutions/wellness-studio-management-software' },
};
assert(pages[key], `Unknown solution page: ${key}`);
const { navLabel, anchor, fallbackHeading, path } = pages[key];
const output = `storage/app/${key}-page-review`;
await mkdir(output, { recursive: true });
const browser = await chromium.launch({ headless: true });
const errors = [];
const report = [];
const message = 'New gym registrations reopen on Monday. Thank you for your patience. <script>window.unsafeMessage = true</script>';
const settle = page => page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));

try {
    const context = await browser.newContext({ viewport: { width: 1440, height: 1000 }, reducedMotion: 'reduce' });
    const page = await context.newPage();
    page.on('pageerror', error => errors.push(error.message));
    let signupOpen = true;
    // PHP tests separately verify that this payload comes from SignupAvailabilityService.
    await page.route(`**${path}`, async route => {
        const response = await route.fetch();
        const pattern = new RegExp(`(<script id="marketing-${key}-props"[^>]*>)(.*?)(<\\/script>)`, 's');
        const html = (await response.text()).replace(pattern, (_, start, data, end) => {
            const payload = JSON.parse(data);
            payload.signup.open = signupOpen;
            payload.signup.closedMessage = message;
            return start + JSON.stringify(payload).replaceAll('<', '\\u003c').replaceAll('>', '\\u003e') + end;
        });
        await route.fulfill({ response, body: html });
    });

    for (const open of [true, false]) {
        signupOpen = open;
        const response = await page.goto(base + path, { waitUntil: 'networkidle' });
        assert.equal(response.status(), 200);
        assert.equal(await page.locator('link[rel="canonical"]').getAttribute('href'), base + path);
        await page.locator(`#marketing-${key}-root`).waitFor({ state: 'visible' });
        assert.equal(await page.locator(`#marketing-${key}-fallback`).count(), 0, 'Remove the fallback after a successful mount.');
        assert.equal(await page.locator('h1').count(), 1);
        const signup = page.locator('.ig-signup a');
        assert.equal(await signup.count(), open ? 1 : 0);
        assert.equal(await page.locator('a[href$="/register"]').count(), open ? 1 : 0, 'Only one signup CTA, with no header duplicate.');
        if (open) {
            assert.equal(await signup.innerText(), 'Start free trial');
            assert.match(await signup.getAttribute('href'), /\/register$/);
            // Exercise keyboard activation, stopping the request before any signup form loads.
            await page.route('**/register', route => route.fulfill({ status: 200, contentType: 'text/html', body: '<h1>Signup destination reached</h1>' }));
            await signup.focus();
            await page.keyboard.press('Enter');
            await page.waitForURL('**/register');
            await page.unroute('**/register');
            await page.goto(base + path, { waitUntil: 'networkidle' });
        } else {
            const waitlist = page.locator('.ig-signup button[data-registration-waitlist]');
            assert.equal(await waitlist.innerText(), message);
            assert.equal(await page.evaluate(() => window.unsafeMessage), undefined);
            // The closed message is a button that opens the registration waitlist form.
            await waitlist.click();
            await page.locator('.rw-dialog[open]').waitFor();
            await page.locator('.rw-close').click();
            await page.locator('.rw-dialog[open]').waitFor({ state: 'detached' });
        }
        await page.locator('main img').evaluateAll(images => Promise.all(images.map(async image => { image.loading = 'eager'; await image.decode(); })));
        assert(await page.locator('main img').evaluateAll(images => images.every(image => image.naturalWidth > 0)));
        assert.equal(await page.locator('.ig-hero .ig-phone').count(), 1, 'Keep the mobile product preview.');
        assert.equal(await page.locator('.ig-hero .ig-preview').count(), 0, 'Replace the repetitive hero dashboard.');
        assert.equal(await page.locator('.ig-hero-photo').count(), 1);
        assert.match(await page.locator('.ig-hero-photo').getAttribute('src'), /hero-pexels-\d+\.jpg$/);
        assert(await page.locator('main img:not(.ig-phone img)').evaluateAll(images => images.every(image => /-pexels-\d+\.jpg$/.test(image.src))), 'Use Pexels photography throughout the solution page.');
        await page.evaluate(() => document.fonts.ready);

        for (const theme of ['light', 'dark']) {
            await page.locator(`[data-theme-choice="${theme}"]`).first().evaluate(el => el.click());
            for (const width of [320, 390, 600, 768, 820, 940, 1024, 1180, 1440]) {
                await page.setViewportSize({ width, height: 1000 });
                await settle(page);
                const layout = await page.evaluate(key => {
                    const root = document.querySelector(`#marketing-${key}-root`);
                    const overflow = [...root.querySelectorAll('div, a, p, h1, h2, h3, li, figure')]
                        .filter(el => el.clientWidth > 0 && el.scrollWidth > el.clientWidth + 2)
                        .map(el => ({ tag: el.tagName, className: el.className, width: el.clientWidth, scrollWidth: el.scrollWidth }));
                    const ids = [...document.querySelectorAll('[id]')].map(el => el.id);
                    return { pageWidth: document.documentElement.scrollWidth, viewport: innerWidth, overflow, duplicateIds: ids.filter((id, i) => ids.indexOf(id) !== i) };
                }, key);
                report.push({ open, theme, width, ...layout });
            }
            await page.setViewportSize({ width: 1440, height: 1000 });
            await page.screenshot({ path: `${output}/${open ? 'open' : 'closed'}-${theme}-desktop.png`, fullPage: true });
            if (theme === 'light') {
                await page.locator('.ig-hero').screenshot({ path: `${output}/${open ? 'open' : 'closed'}-hero.png` });
                await page.setViewportSize({ width: 390, height: 844 });
                await page.screenshot({ path: `${output}/${open ? 'open' : 'closed'}-mobile.png`, fullPage: true });
            }
        }
    }

    await page.setViewportSize({ width: 1440, height: 1000 });
    await page.goto(base + '/en/solutions', { waitUntil: 'networkidle' });
    await page.locator('[data-mk-desktop-menu="solutions"] summary').click();
    await page.locator(`[data-mk-desktop-menu="solutions"] [data-mk-page-link="${navLabel}"]`).click();
    await page.waitForURL(base + path);
    assert.equal(await page.locator('.mk-footer a').filter({ hasText: new RegExp(`^${navLabel}$`) }).getAttribute('href'), base + path);

    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto(base + '/en/solutions', { waitUntil: 'networkidle' });
    await page.locator('[data-mk-nav-toggle]').click();
    await page.locator('[data-mk-mobile-menu="solutions"] summary').click();
    await page.locator(`[data-mk-mobile-menu="solutions"] [data-mk-page-link="${navLabel}"]`).click();
    await page.waitForURL(base + path);
    await page.locator('[data-mk-nav-toggle]').click();
    await page.keyboard.press('Escape');
    assert.equal(await page.locator('[data-mk-nav-toggle]').getAttribute('aria-expanded'), 'false');

    await page.locator(`.ig-feature[href="#${anchor}"]`).click();
    await settle(page);
    assert((await page.locator(`#${anchor}`).boundingBox()).y >= 80, 'The section heading must clear the fixed navigation.');
    for (const link of await page.locator('.ig-text-link').all()) {
        const href = await link.getAttribute('href');
        const target = new URL(href);
        const response = await context.request.get(target.origin + target.pathname);
        assert.equal(response.status(), 200);
        assert((await response.text()).includes(`id="${target.hash.slice(1)}"`));
    }

    // JavaScript disabled and bundle unavailable must both leave a usable server page.
    const noJsContext = await browser.newContext({ javaScriptEnabled: false });
    const noJs = await noJsContext.newPage();
    assert.equal((await noJs.goto(base + path)).status(), 200);
    assert(await noJs.locator(`#marketing-${key}-fallback`).isVisible());
    assert.equal(await noJs.locator(`#marketing-${key}-fallback h2`).filter({ hasText: fallbackHeading }).count(), 1);
    await noJsContext.close();

    const broken = await context.newPage();
    await broken.route('**/build/assets/*.js', route => route.abort());
    await broken.goto(base + path, { waitUntil: 'networkidle' });
    assert(await broken.locator(`#marketing-${key}-fallback`).isVisible());
    await broken.close();

    assert.equal((await context.request.get(base + path.replace('/en/', '/fr/'))).status(), 200);
    const redirect = await context.request.get(base + path.replace('/en/', '/'), { maxRedirects: 0 });
    assert.equal(redirect.status(), 302);
    // The preceding French request sets the locale cookie used by unprefixed links.
    assert.equal(redirect.headers().location, base + path.replace('/en/', '/fr/'));
    assert((await (await context.request.get(base + '/sitemap.xml')).text()).includes(path));
    await writeFile(`${output}/layout-report.json`, JSON.stringify(report, null, 2));
    const failed = report.filter(item => item.pageWidth > item.viewport + 1 || item.overflow.length || item.duplicateIds.length);
    assert.equal(failed.length, 0, `Layout issues: ${JSON.stringify(failed)}`);
    assert.deepEqual(errors, [], 'No browser runtime errors.');
    console.log(`PASS ${key}: ${report.length} layout checks; signup open/closed; escaped maintenance message; keyboard signup; desktop/mobile navigation; feature destinations; themes; no-JS/bundle fallback; localized page and sitemap.`);
} finally {
    await browser.close();
}
