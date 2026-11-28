import assert from 'node:assert/strict';
import { mkdir } from 'node:fs/promises';
import { chromium } from 'playwright';

const base = process.argv[2] ?? 'http://127.0.0.1:8010';
const output = 'storage/app/homepage-mockup-review';
await mkdir(output, { recursive: true });
const browser = await chromium.launch({ headless: true });
const errors = [];
const keys = ['solutions', 'platform', 'resources'];
try {
    const page = await browser.newPage({ reducedMotion: 'reduce', viewport: { width: 1440, height: 950 } });
    page.on('pageerror', error => errors.push(error.message));
    const settle = () => page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
    const setTheme = async theme => {
        await page.locator(`[data-theme-choice="${theme}"]`).first().evaluate(el => el.click());
        await settle();
    };
    const assertPanelFits = async panel => {
        assert(await panel.evaluate(el => { const r = el.getBoundingClientRect(); return r.left >= 0 && r.right <= innerWidth + 1 && r.bottom <= innerHeight + 1 && el.scrollWidth <= el.clientWidth + 1; }), 'The panel must fit the viewport.');
    };

    // Exercise real pointer focus transitions: the panel must remain open between
    // pointerdown and pointerup so clicks on link text and icons can navigate.
    const navigationCases = [
        ['platform', '[data-mk-page-link="Member CRM"] strong', '/en/features/member-crm'],
        ['platform', '[data-mk-page-link="Billing & Payments"] svg', '/en/features/billing-and-payments'],
        ['solutions', '[data-mk-page-link="Fitness Studio"] small', '/en/solutions/fitness-studio-management-software'],
        ['resources', '[data-mk-page-link="Contact"] strong', '/en/contact'],
        ['resources', '[data-mk-page-link="FAQs"] strong', '/en/pricing#faq'],
        ['platform', '.mk-mega-heading > a', '/en/features'],
    ];
    for (const theme of ['dark', 'light']) {
        for (const [key, selector, destination] of navigationCases) {
            await page.goto(`${base}/en/solutions`, { waitUntil: 'networkidle' });
            await setTheme(theme);
            const menu = page.locator(`[data-mk-desktop-menu="${key}"]`);
            await menu.locator('summary').click();
            await menu.locator(selector).click({ delay: 100 });
            await page.waitForURL(`${base}${destination}`, { timeout: 5000 });
            assert.equal(await page.locator('[data-mk-desktop-menu][open]').count(), 0, 'Navigation closes the menu, including same-page section links.');
        }
    }

    await page.goto(`${base}/en/solutions`, { waitUntil: 'networkidle' });
    const keyboardMenu = page.locator('[data-mk-desktop-menu="platform"]');
    await keyboardMenu.locator('summary').focus();
    await page.keyboard.press('ArrowDown');
    await page.keyboard.press('Tab');
    assert(await keyboardMenu.locator('[data-mk-page-link="Memberships Management"]').evaluate(el => el === document.activeElement), 'Tab moves focus within the open panel.');
    await page.keyboard.press('Enter');
    await page.waitForURL(`${base}/en/features/membership-management-software`, { timeout: 5000 });

    await keyboardMenu.locator('summary').click();
    await page.locator('.mk-nav-actions a').last().focus();
    assert.equal(await page.locator('[data-mk-desktop-menu][open]').count(), 1, 'Moving focus within the header keeps the panel open.');
    await page.keyboard.press('Tab');
    await settle();
    assert.equal(await page.locator('[data-mk-desktop-menu][open]').count(), 0, 'Tabbing out of the header closes the panel.');

    for (const path of ['/en', '/en/features', '/en/pricing', '/fr/resources']) {
        await page.goto(`${base}${path}`, { waitUntil: 'networkidle' });
        await page.evaluate(() => document.fonts.ready);
        for (const theme of ['dark', 'light']) {
            await setTheme(theme);
            for (const key of keys) {
                const menu = page.locator(`[data-mk-desktop-menu="${key}"]`);
                await menu.locator('summary').click();
                await settle();
                assert.equal(await page.locator('[data-mk-desktop-menu][open]').count(), 1);
                assert.equal(await menu.locator('summary').getAttribute('aria-expanded'), 'true');
                await assertPanelFits(menu.locator('.mk-mega'));
                const expected = await page.locator(`[data-mk-mobile-menu="${key}"] [data-mk-page-link]`).evaluateAll(links => links.map(a => [a.getAttribute('data-mk-page-link'), a.getAttribute('href')]));
                assert.deepEqual(await menu.locator('[data-mk-page-link]').evaluateAll(links => links.map(a => [a.getAttribute('data-mk-page-link'), a.getAttribute('href')])), expected);
                if (path === '/en') await page.screenshot({ path: `${output}/mega-${key}-${theme}.png` });
                await page.keyboard.press('Escape');
                assert.equal(await page.locator('[data-mk-desktop-menu][open]').count(), 0);
                assert(await menu.locator('summary').evaluate(el => el === document.activeElement));
            }
        }
    }

    await page.goto(`${base}/en`, { waitUntil: 'networkidle' });
    for (const width of [1180, 1280, 1440, 1920]) {
        await page.setViewportSize({ width, height: 800 });
        await page.locator('[data-mk-desktop-menu="platform"] summary').click();
        await settle();
        await assertPanelFits(page.locator('#mk-mega-platform'));
        assert(await page.locator('.mk-nav-row').evaluate(el => el.scrollWidth <= el.clientWidth + 1), `Header overflow at ${width}px`);
        await page.mouse.click(8, 700);
        assert.equal(await page.locator('[data-mk-desktop-menu][open]').count(), 0);
    }
    const platform = page.locator('[data-mk-desktop-menu="platform"]');
    await platform.locator('summary').focus();
    await page.keyboard.press('ArrowDown');
    assert(await platform.locator('.mk-mega a').first().evaluate(el => el === document.activeElement));
    await page.locator('[data-mk-desktop-menu="solutions"] summary').click();
    await settle();
    assert.equal(await platform.getAttribute('open'), null, 'Opening another menu closes the previous one.');

    for (const width of [320, 390, 768, 1024]) {
        await page.setViewportSize({ width, height: width === 768 ? 460 : 844 });
        await page.locator('[data-mk-nav-toggle]').click();
        const drawer = page.locator('[data-mk-nav-drawer]');
        assert.equal(await page.locator('[data-mk-desktop-menu][open]').count(), 0);
        for (const theme of ['dark', 'light']) {
            await drawer.locator(`[data-theme-choice="${theme}"]`).click();
            for (const key of keys) {
                const menu = drawer.locator(`[data-mk-mobile-menu="${key}"]`);
                if (await menu.getAttribute('open') !== null) await menu.locator('summary').click();
                await menu.locator('summary').click();
                await settle();
                assert.equal(await drawer.locator('[data-mk-mobile-menu][open]').count(), 1);
                assert.equal(await menu.locator('summary').getAttribute('aria-expanded'), 'true');
                assert.equal(await page.locator('[data-mk-nav-toggle]').getAttribute('aria-expanded'), 'true');
                assert(await drawer.locator('.mk-nav-drawer-inner').evaluate(el => el.scrollWidth <= el.clientWidth + 1));
                if (width === 390) {
                    await drawer.locator('.mk-nav-drawer-inner').evaluate(el => { el.scrollTop = 0; });
                    await page.screenshot({ path: `${output}/mobile-${key}-${theme}.png` });
                }
            }
        }
        const select = drawer.locator('select');
        await select.focus();
        await page.keyboard.press('Tab');
        assert(await drawer.locator('a').first().evaluate(el => el === document.activeElement), 'Tab stays inside the drawer.');
        await page.keyboard.press('Escape');
        assert.equal(await page.locator('[data-mk-nav-toggle]').getAttribute('aria-expanded'), 'false');
        assert(await page.locator('[data-mk-nav-toggle]').evaluate(el => el === document.activeElement));
    }

    await page.setViewportSize({ width: 390, height: 844 });
    await page.locator('[data-mk-nav-toggle]').click();
    await page.locator('[data-mk-mobile-menu="platform"] summary').click();
    await page.locator('[data-mk-mobile-menu="platform"] [data-mk-page-link="Member CRM"]').click();
    await page.waitForURL('**/en/features#feat-members');
    assert.equal(await page.locator('[data-mk-nav-toggle]').getAttribute('aria-expanded'), 'false');
    assert.equal(await page.locator('body').evaluate(el => el.classList.contains('mk-nav-drawer-open')), false);
    await page.locator('[data-mk-nav-toggle]').click();
    await page.setViewportSize({ width: 1440, height: 950 });
    await settle();
    assert.equal(await page.locator('[data-mk-nav-toggle]').getAttribute('aria-expanded'), 'false', 'Resizing closes the drawer.');

    const noJs = await browser.newPage({ javaScriptEnabled: false, viewport: { width: 1440, height: 900 } });
    await noJs.goto(`${base}/en`, { waitUntil: 'networkidle' });
    await noJs.locator('[data-mk-desktop-menu="platform"] summary').click();
    assert(await noJs.locator('#mk-mega-platform').isVisible(), 'Desktop disclosures work without JavaScript.');
    await noJs.close();
    assert.deepEqual(errors, []);
    console.log('PASS: desktop panels, matching footer links, both themes, localized pages, four desktop and four mobile widths, accordions, keyboard focus, outside click, navigation, resize and no-JS desktop access.');
} finally {
    await browser.close();
}
