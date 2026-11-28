import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { mkdir, writeFile } from 'node:fs/promises';
import { chromium } from 'playwright';

const base = (process.argv[2] ?? 'http://127.0.0.1:8013').replace(/\/$/, '');
const locales = process.argv[3]?.split(',') ?? ['en', 'es', 'pt_BR', 'fr', 'de', 'it', 'nl', 'ja', 'ko', 'zh_CN', 'zh_TW', 'hi', 'th', 'vi', 'id', 'ms'];
const catalogs = JSON.parse(execFileSync('php', ['-r', '$out=[];foreach(glob("lang/*/contact-page.php") as $f){$locale=basename(dirname($f));$out[$locale]=(require $f)["text"];$out[$locale]["stale_token"]=(require dirname($f)."/marketing.php")["contact"]["stale_token"];}echo json_encode($out,JSON_THROW_ON_ERROR);'], { encoding: 'utf8', maxBuffer: 2 * 1024 * 1024 }));
const normalize = value => value.replace(/\s+/g, ' ').trim();
const segment = locale => locale.replace('_', '-').toLowerCase();
const output = 'storage/app/contact-translations/verification';
const browser = await chromium.launch({ headless: true });
const report = { desktop: [], mobile: [], noScript: [], formStates: [], expiredSessionSwitches: [] };
await mkdir(output, { recursive: true });

try {
    const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
    const page = await context.newPage();
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    let fixture = null;
    let submitted = 0;
    // Never create an enquiry or send an email during browser verification.
    await context.route('**/*', async route => {
        const request = route.request();
        if (request.method() === 'GET' || request.method() === 'HEAD') return route.continue();
        assert(new URL(request.url()).pathname.endsWith('/contact'), `Unexpected write: ${request.url()}`);
        assert(fixture, 'A submission must have an explicit response fixture');
        assert(request.postData().includes('partnerships'), 'Preserve raw topic identifier');
        assert(request.postData().includes('Ada'), 'Preserve user-entered name');
        assert(request.postData().includes('ada@example.test'), 'Preserve user-entered email');
        submitted++;
        if (fixture.abort) return route.abort('failed');
        return route.fulfill({ status: fixture.status, contentType: 'application/json', body: JSON.stringify(fixture.body) });
    });
    for (const locale of locales) {
        const copy = catalogs[locale];
        assert(copy, `Missing catalog ${locale}`);
        const url = `${base}/${segment(locale)}/contact`;
        const response = await page.goto(url, { waitUntil: 'domcontentloaded' });
        assert.equal(response.status(), 200, url);
        await page.locator('#contact-page-root h1').waitFor();
        assert.equal(normalize(await page.locator('#contact-page-root h1').textContent()), `${copy['We’re here']} ${copy['to help.']}`);
        assert.equal(await page.title(), copy['Contact Sales & Support | Gyms Software']);
        const meta = await page.evaluate(() => ({
            description: document.querySelector('meta[name="description"]').content,
            ogDescription: document.querySelector('meta[property="og:description"]').content,
            canonical: document.querySelector('link[rel="canonical"]').href,
            lang: document.documentElement.lang,
            catalog: JSON.parse(document.querySelector('#marketing-ui-translations').textContent),
            schemas: [...document.querySelectorAll('script[type="application/ld+json"]')].map(node => JSON.parse(node.textContent)),
        }));
        assert.equal(meta.description, copy['Talk to the team behind gyms.software. Ask about pricing, get product support, discuss a partnership, or send a general enquiry. We reply within one business day.']);
        assert.equal(meta.ogDescription, meta.description);
        assert.equal(new URL(meta.canonical).pathname, `/${segment(locale)}/contact`);
        assert.equal(meta.lang, locale.replace('_', '-'));
        for (const [key, value] of Object.entries(copy).filter(([key]) => key !== 'stale_token')) assert.equal(meta.catalog[key], value, `${locale}: ${key}`);
        assert(JSON.stringify(meta.schemas).includes(copy['Contact Gyms Software']), 'Localized ContactPage schema');
        const leaked = await page.locator('#contact-page-root').evaluate((root, english) => {
            const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
            const result = [];
            while (walker.nextNode()) {
                const value = walker.currentNode.textContent.replace(/\s+/g, ' ').trim();
                if (english.includes(value)) result.push(value);
            }
            return result;
        }, Object.keys(catalogs.en).filter(key => key.length > 15 && copy[key] !== key));
        assert.deepEqual(leaked, [], `${locale}: untranslated contact text`);
        report.desktop.push(locale);

        await page.setViewportSize({ width: 390, height: 844 });
        assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), `${locale}: mobile overflow`);
        assert(await page.locator('.cp-form button[type="submit"]').isVisible());
        if (['de', 'ja'].includes(locale)) await page.screenshot({ path: `${output}/${locale}-mobile.png`, fullPage: true });
        report.mobile.push(locale);
        await page.setViewportSize({ width: 1440, height: 1000 });
        if (['de', 'ja'].includes(locale)) await page.screenshot({ path: `${output}/${locale}-desktop.png`, fullPage: true });

        await page.locator('.cp-form button[type="submit"]').click();
        for (const [field, message] of Object.entries({ first_name: 'Please tell us your first name.', last_name: 'Please tell us your last name.', email: 'That email address does not look right.', topic: 'Pick the subject that best matches what you need.' })) {
            assert.equal(normalize(await page.locator(`#cp_${field}_error`).textContent()), copy[message]);
        }
        report.formStates.push(`${locale}: client validation`);
        await page.locator('.cp-type').nth(2).click();
        await page.waitForFunction(() => document.querySelector('#cp_topic')?.value === 'partnerships');
        assert.equal(await page.locator('#cp_topic').inputValue(), 'partnerships');
        await page.locator('#cp_first_name').fill('Ada');
        await page.locator('#cp_last_name').fill('Lovelace');
        await page.locator('#cp_email').fill('ada@example.test');
        await page.locator('#cp_message').fill('Please tell me more.');
        const states = [
            { status: 422, body: { errors: { email: [copy['That email address does not look right.']] } }, selector: '#cp_email_error', expected: copy['That email address does not look right.'] },
            { status: 422, body: { errors: { submission_token: [copy['Your session has expired. Refresh the page and try again.']] } }, expected: copy['Your session has expired. Refresh the page and try again.'] },
            { status: 409, body: { message: copy.stale_token }, expected: copy.stale_token },
            { status: 419, body: { message: 'CSRF token mismatch.' }, expected: copy['Your session has expired. Refresh the page and try again.'] },
            { status: 429, body: { message: 'Too Many Attempts.' }, expected: copy['Too many messages. Please wait a few minutes and try again.'] },
            { status: 500, body: { message: 'Server Error' }, expected: copy['Something went wrong sending your message. Please try again.'] },
            { abort: true, expected: copy['We could not reach the server. Check your connection and try again.'] },
        ];
        for (const state of states) {
            fixture = state;
            await page.locator('.cp-form button[type="submit"]').click();
            await page.locator(state.selector ?? '.cp-form-error').filter({ hasText: state.expected }).waitFor();
            assert.equal(normalize(await page.locator(state.selector ?? '.cp-form-error').textContent()), state.expected);
            assert.equal(await page.locator('#cp_email').inputValue(), 'ada@example.test');
            report.formStates.push(`${locale}: ${state.status ?? 'network'}`);
        }
        fixture = { status: 200, body: { reference: 'ENQ-TEST-42' } };
        await page.locator('.cp-form button[type="submit"]').click();
        await page.locator('.cp-form-card-done').waitFor();
        assert.equal(await page.locator('.cp-form-card-done h2').textContent(), copy['Message sent.']);
        assert.equal(normalize(await page.locator('.cp-form-card-done .cp-card-lede').textContent()), copy['We have it. Someone from our team will reply to :email — usually within one business day.'].replace(':email', 'ada@example.test'));
        assert.equal(normalize(await page.locator('.cp-done-reference').textContent()), copy['Your reference is :reference. We have emailed you a copy.'].replace(':reference', 'ENQ-TEST-42'));
        report.formStates.push(`${locale}: success`);
        assert.deepEqual(errors, [], `${locale}: runtime errors`);
        console.log(`${locale}: desktop, mobile, SEO and 9 form states passed.`);
    }
    assert.equal(submitted, locales.length * 8);
    for (const locale of [...locales.slice(1), locales[0]]) {
        await context.clearCookies();
        const [response] = await Promise.all([
            page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
            page.locator('#marketing-language-switcher select').selectOption(locale),
        ]);
        assert.equal(response.status(), 200);
        assert.equal(response.request().method(), 'GET');
        assert.equal(new URL(page.url()).pathname, `/${segment(locale)}/contact`);
        report.expiredSessionSwitches.push(locale);
    }
    const noScript = await browser.newContext({ javaScriptEnabled: false, viewport: { width: 390, height: 844 } });
    await noScript.route('**/*', route => route.request().method() === 'GET' ? route.continue() : route.abort());
    const fallback = await noScript.newPage();
    for (const locale of locales) {
        const copy = catalogs[locale];
        assert.equal((await fallback.goto(`${base}/${segment(locale)}/contact`, { waitUntil: 'networkidle' })).status(), 200);
        assert.equal(normalize(await fallback.locator('.cp-noscript h1').textContent()), `${copy['We’re here']} ${copy['to help.']}`);
        assert.equal(normalize(await fallback.locator('.cp-noscript button[type="submit"]').textContent()), copy['Send message']);
        assert.equal(normalize(await fallback.locator('label[for="ns_first_name"]').textContent()), copy['First name']);
        assert.equal(await fallback.locator('#ns_topic option').first().textContent(), copy['Sales enquiries']);
        assert.equal(new URL(await fallback.locator('.cp-noscript-form').getAttribute('action')).pathname, `/${segment(locale)}/contact`);
        assert(await fallback.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), `${locale}: no-script overflow`);
        report.noScript.push(locale);
    }
    await writeFile(`${output}/report.json`, JSON.stringify(report, null, 2));
    console.log(`Verified ${locales.length} contact locales, ${report.formStates.length} form states, mobile, no-JavaScript and expired-session navigation. No submissions sent.`);
} finally {
    await browser.close();
}
