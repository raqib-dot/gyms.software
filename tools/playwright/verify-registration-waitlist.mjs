import assert from 'node:assert/strict';
import { mkdir, writeFile } from 'node:fs/promises';
import { chromium } from 'playwright';

// Use an isolated local database with signups closed and a non-delivering mailer.
// Set WAITLIST_SUBMIT=1 only on that fixture server to exercise a real submission.
const base = process.argv[2] ?? 'http://127.0.0.1:8012';
const output = 'storage/app/registration-waitlist-review';
const label = 'Notify me when registration is open';
const pages = [
    '/en', '/register', '/en/pricing', '/en/solutions/gyms',
    '/en/solutions/fitness-studio-management-software',
    '/en/solutions/boxing-gym-management-software',
    '/en/solutions/pilates-management-software',
    '/en/solutions/yoga-studio-management',
    '/en/solutions/personal-trainer-software',
    '/en/solutions/cycling-studio-software',
    '/en/solutions/wellness-studio-management-software',
];
await mkdir(output, { recursive: true });
const browser = await chromium.launch({ headless: true });
const errors = [];
const report = [];
const appearance = async button => button.evaluate(el => {
    const css = getComputedStyle(el);
    return Object.fromEntries(['backgroundImage', 'borderColor', 'borderRadius', 'paddingTop', 'paddingRight', 'fontFamily', 'fontSize', 'fontWeight', 'color', 'gap', 'minHeight', 'lineHeight', 'letterSpacing'].map(key => [key, css[key]]));
});
try {
    const page = await browser.newPage({ reducedMotion: 'reduce' });
    page.on('pageerror', error => errors.push(error.message));
    for (const width of [390, 1440]) {
        await page.setViewportSize({ width, height: 950 });
        let reference;
        for (const path of pages) {
            const response = await page.goto(base + path, { waitUntil: 'networkidle' });
            assert.equal(response.status(), path === '/register' ? 403 : 200, path);
            await page.evaluate(() => document.body.classList.add('gs-light'));
            const buttons = page.locator('[data-registration-waitlist]:visible');
            assert(await buttons.count() > 0, `${path}: waitlist button missing`);
            assert.equal(await page.locator('#registration-waitlist-props').count(), 1, path);
            const current = await appearance(buttons.first());
            reference ??= current;
            for (const button of await buttons.all()) {
                assert.deepEqual(await appearance(button), reference, `${path}: differs from homepage at ${width}px`);
                assert.equal((await button.innerText()).trim(), label);
                assert.equal(await button.locator('.registration-waitlist-icon').count(), 1);
            }
            const textOnly = await page.evaluate(label => [...document.querySelectorAll('body *')]
                .filter(el => el.getClientRects().length && !el.closest('[data-registration-waitlist], script, style'))
                .filter(el => [...el.childNodes].some(node => node.nodeType === Node.TEXT_NODE && node.textContent.trim() === label))
                .map(el => el.tagName), label);
            assert.deepEqual(textOnly, [], `${path}: text-only notification copy`);
            await buttons.first().click();
            const dialog = page.getByRole('dialog', { name: 'Get an email when registration opens' });
            await dialog.waitFor({ state: 'visible' });
            assert.equal(new URL(page.url()).pathname, path, 'Opening the form must stay on the page');
            assert(await page.getByLabel('First name', { exact: true }).evaluate(el => el === document.activeElement));
            await dialog.getByRole('button', { name: 'Notify me', exact: true }).click();
            assert.equal(await dialog.locator('[aria-invalid="true"]').count(), 3);
            await page.keyboard.press('Escape');
            await dialog.waitFor({ state: 'hidden' });
            await buttons.first().focus();
            await page.keyboard.press('Enter');
            await dialog.waitFor({ state: 'visible' });
            assert.equal(await page.locator('.rw-dialog').count(), 1, 'Reopening must reuse the form');
            await dialog.getByRole('button', { name: 'Close', exact: true }).click();
            await dialog.waitFor({ state: 'hidden' });
            if (path === '/register') await page.screenshot({ path: `${output}/register-${width}.png`, fullPage: true });
            assert(await buttons.first().evaluate(el => el.scrollWidth <= el.clientWidth + 1), `${path}: button text overflows`);
            report.push({ path, width, buttons: await buttons.count(), appearance: current });
        }
    }
    // Compare the same two marketing themes, and ensure the dialog opens in dark mode.
    let darkReference;
    for (const path of ['/en', '/en/pricing', '/en/solutions/fitness-studio-management-software']) {
        await page.goto(base + path, { waitUntil: 'networkidle' });
        await page.evaluate(() => document.body.classList.remove('gs-light'));
        const button = page.locator('[data-registration-waitlist]:visible').first();
        darkReference ??= await appearance(button);
        assert.deepEqual(await appearance(button), darkReference, `${path}: dark style differs`);
    }
    // The server-rendered fallback also has the same button and a usable contact link.
    const noJs = await browser.newPage({ javaScriptEnabled: false });
    for (const path of ['/register', '/en', '/en/solutions/fitness-studio-management-software']) {
        await noJs.goto(base + path, { waitUntil: 'networkidle' });
        const button = noJs.locator('[data-registration-waitlist]:visible').first();
        assert(await button.isVisible(), `${path}: no-JS button missing`);
        assert((await button.getAttribute('href')).endsWith('/en/contact'));
    }
    await noJs.close();
    if (process.env.WAITLIST_SUBMIT === '1') {
        await page.goto(base + '/register', { waitUntil: 'networkidle' });
        await page.locator('[data-registration-waitlist]:visible').click();
        const dialog = page.getByRole('dialog', { name: 'Get an email when registration opens' });
        await dialog.getByLabel('First name', { exact: true }).fill('Waitlist');
        await dialog.getByLabel('Last name', { exact: true }).fill('Verification');
        await dialog.getByLabel('Email address').fill('waitlist-verification@example.test');
        const result = page.waitForResponse(response => response.url().endsWith('/en/registration-waitlist') && response.request().method() === 'POST');
        await dialog.getByRole('button', { name: 'Notify me', exact: true }).click();
        assert.equal((await result).status(), 200);
        await page.getByRole('heading', { name: 'You’re on the list' }).waitFor({ state: 'visible' });
        await page.screenshot({ path: `${output}/registration-success.png` });
    }
    assert.deepEqual(errors, [], 'Unexpected browser errors');
    await writeFile(`${output}/report.json`, JSON.stringify({ report, errors }, null, 2));
    console.log(`Verified ${report.length} page/viewport combinations, theme parity, no-JS fallbacks, and dialog behavior${process.env.WAITLIST_SUBMIT === '1' ? ', including a real local submission' : ''}.`);
} finally {
    await browser.close();
}
