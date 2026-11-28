import assert from 'node:assert/strict';
import { mkdir, writeFile } from 'node:fs/promises';
import { chromium } from 'playwright';
import { pages } from '../og/pages.mjs';

const baseUrl = (process.argv[2] ?? 'http://127.0.0.1:8013').replace(/\/$/, '');
const output = 'storage/app/marketing-locales';
const locales = ['en', 'es', 'pt_BR', 'fr', 'de', 'it', 'nl', 'ja', 'ko', 'zh_CN', 'zh_TW', 'hi', 'th', 'vi', 'id', 'ms'];
const segment = locale => locale.replace('_', '-').toLowerCase();
const browser = await chromium.launch({ headless: true });
const report = { routes: [], expiredSessionSwitches: [], mobile: false, noScript: false };

try {
    const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
    const page = await context.newPage();
    const localePosts = [];
    page.on('request', request => {
        if (request.method() === 'POST' && new URL(request.url()).pathname === '/locale') localePosts.push(request.url());
    });
    await page.goto(`${baseUrl}/en/features/multi-location?currency=EUR&utm_source=share&locale=de#benefits`, { waitUntil: 'networkidle' });
    assert.deepEqual(await page.locator('#marketing-language-switcher option').evaluateAll(options => options.map(option => option.value)), locales);

    // Rotate the list so every selection changes the active language, including English.
    for (const locale of [...locales.slice(1), locales[0]]) {
        await context.clearCookies();
        const [response] = await Promise.all([
            page.waitForNavigation({ waitUntil: 'networkidle' }),
            page.locator('#marketing-language-switcher select').selectOption(locale),
        ]);
        assert.equal(response.status(), 200, locale);
        assert.equal(response.request().method(), 'GET');
        assert.equal(page.url(), `${baseUrl}/${segment(locale)}/features/multi-location?currency=EUR&utm_source=share#benefits`);
        assert.equal(await page.locator('html').getAttribute('lang'), locale.replace('_', '-'));
        assert.equal(await page.locator('#marketing-language-switcher select').inputValue(), locale);
        assert((await context.cookies()).some(cookie => cookie.name === 'app_locale'));
        report.expiredSessionSwitches.push(locale);
    }
    assert.deepEqual(localePosts, []);
    console.log(`Expired-session language navigation passed for all ${locales.length} locales.`);

    await page.setViewportSize({ width: 390, height: 844 });
    await page.locator('[data-mk-nav-toggle]').click();
    await context.clearCookies();
    const [mobileResponse] = await Promise.all([
        page.waitForNavigation({ waitUntil: 'networkidle' }),
        page.locator('#marketing-drawer-language-switcher select').selectOption('pt_BR'),
    ]);
    assert.equal(mobileResponse.status(), 200);
    assert.equal(new URL(page.url()).pathname, '/pt-br/features/multi-location');
    assert(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1));
    report.mobile = true;

    // The next page without a locale prefix should retain the visitor's choice.
    await page.goto(`${baseUrl}/features`, { waitUntil: 'networkidle' });
    assert.equal(await page.locator('html').getAttribute('lang'), 'pt-BR');

    const noScriptContext = await browser.newContext({ javaScriptEnabled: false, viewport: { width: 390, height: 844 } });
    const noScriptPage = await noScriptContext.newPage();
    await noScriptPage.goto(`${baseUrl}/en/features/multi-location`, { waitUntil: 'networkidle' });
    await noScriptPage.locator('.mk-nav .mk-lang-fallback summary').click();
    const [noScriptResponse] = await Promise.all([
        noScriptPage.waitForNavigation({ waitUntil: 'networkidle' }),
        noScriptPage.locator('.mk-nav .mk-lang-fallback a[hreflang="zh-TW"]').click(),
    ]);
    assert.equal(noScriptResponse.status(), 200);
    assert.equal(new URL(noScriptPage.url()).pathname, '/zh-tw/features/multi-location');
    report.noScript = true;
    await noScriptContext.close();

    const invalidPost = await context.request.post(`${baseUrl}/locale`, { form: { locale: 'es' } });
    assert.equal(invalidPost.status(), 419, 'The preference endpoint must retain CSRF protection');

    for (const locale of locales) {
        for (const spec of pages) {
            const path = `/${segment(locale)}${spec.path}`;
            const response = await context.request.get(`${baseUrl}${path}`);
            assert.equal(response.status(), 200, path);
            const metadata = await page.evaluate(html => {
                const document = new DOMParser().parseFromString(html, 'text/html');
                return {
                    lang: document.documentElement.lang,
                    canonical: document.querySelector('link[rel="canonical"]')?.getAttribute('href'),
                    ogImage: document.querySelector('meta[property="og:image"]')?.getAttribute('content'),
                    twitterImage: document.querySelector('meta[name="twitter:image"]')?.getAttribute('content'),
                    links: [...document.querySelectorAll('#marketing-language-switcher option')].map(option => ({
                        locale: option.value,
                        href: option.dataset.localeUrl,
                        selected: option.selected,
                    })),
                };
            }, await response.text());
            assert.equal(metadata.lang, locale.replace('_', '-'), path);
            assert.equal(new URL(metadata.canonical).pathname, path);
            assert.equal(new URL(metadata.ogImage).pathname, `/images/og/${spec.slug}.jpg`);
            assert.equal(metadata.ogImage, metadata.twitterImage);
            assert.deepEqual(metadata.links.map(link => link.locale), locales, path);
            assert.deepEqual(metadata.links.filter(link => link.selected).map(link => link.locale), [locale]);
            for (const link of metadata.links) assert.equal(link.href, `/${segment(link.locale)}${spec.path}`, path);
            report.routes.push(path);
        }
        console.log(`${locale}: ${pages.length} pages returned 200 with correct language, navigation, canonical and OG metadata.`);
    }
    await mkdir(output, { recursive: true });
    await writeFile(`${output}/verification.json`, JSON.stringify(report, null, 2));
    console.log(`Verified ${report.routes.length} localized pages, all ${locales.length} expired-session switches, mobile and no-JavaScript navigation.`);
} finally {
    await browser.close();
}
