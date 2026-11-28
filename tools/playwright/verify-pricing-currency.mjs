// Run with: node tools/playwright/verify-pricing-currency.mjs
// Exercises the real React page against deterministic currency responses.
import assert from 'node:assert/strict';
import { build } from 'esbuild';
import { chromium } from 'playwright';

const codes = ['GBP', 'EUR', 'USD', 'CAD', 'AED', 'AUD', 'NZD', 'SGD', 'HKD', 'INR'];
const payloadFor = code => ({
    copy: {
        eyebrow: 'Pricing', hero: 'Plans', description: 'Choose a plan', assurances: [],
        pricesIn: 'Prices in', currency: 'Currency', monthly: 'Monthly', annual: 'Annual',
        monthlyCadence: '/month', annualCadence: '/month (yearly)', saving: `Save ${code}`,
        trialDescription: `Trial ${code}`, currencyError: 'Unable to load prices. Please try again.',
    },
    currencies: codes.map(value => ({ code: value, selected: value === code, url: `/fr/pricing?currency=${value}` })),
    plans: [{ id: '1', name: 'Basic', summary: 'Basic plan', monthly: '100', annual: '80', symbol: `${code} `, bullets: [], features: { addon: `Addon ${code}` }, signupUrl: `/register?currency=${code}` }],
    rows: [{ key: 'addon', row_id: 'addon', label: 'Addon' }],
    addons: [{ key: 'kiosk', title: 'Kiosk', price: `Monthly ${code}`, priceYearly: `Yearly ${code}`, bullets: [] }],
    faqs: [{ q: `Trial ${code}?`, a: `Trial answer ${code}` }],
    signup: { open: true }, urls: { signup: '/register', contact: '/contact', features: '/features' },
});
const bundle = await build({
    stdin: {
        contents: `import React from 'react'; import { createRoot } from 'react-dom/client'; import PricingPage from './resources/js/marketing-pricing/PricingPage.jsx'; createRoot(document.getElementById('root')).render(<PricingPage payload={window.initialPayload} />);`,
        resolveDir: process.cwd(), loader: 'jsx',
    },
    bundle: true, write: false, format: 'iife', define: { 'process.env.NODE_ENV': '"production"' },
});
const browser = await chromium.launch();
try {
    const page = await browser.newPage();
    const errors = [];
    const requests = [];
    let responseMode = 'success';
    let releaseSlow;
    page.on('pageerror', error => errors.push(error.message));
    await page.route('http://pricing.test/**', async route => {
        const request = route.request();
        const url = new URL(request.url());
        const code = url.searchParams.get('currency') || 'GBP';
        requests.push({ code, type: request.resourceType() });
        if (request.isNavigationRequest()) {
            return route.fulfill({ contentType: 'text/html', body: `<select data-language-navigation><option value="de" data-locale-url="http://pricing.test/de/pricing?currency=GBP&utm_source=test">Deutsch</option></select><div id="root"></div><script>window.initialPayload=${JSON.stringify(payloadFor(code))}; window.documentMarker='original';</script><script>${bundle.outputFiles[0].text}</script>` });
        }
        if (responseMode === 'slow' && code === 'CAD') {
            await new Promise(resolve => { releaseSlow = resolve; });
        }
        if (responseMode === 'failure') return route.fulfill({ status: 503, body: 'Unavailable' });
        if (responseMode === 'missing') return route.fulfill({ contentType: 'text/html', body: '<p>Maintenance</p>' });
        if (responseMode === 'malformed') return route.fulfill({ contentType: 'text/html', body: '<script id="marketing-pricing-props" type="application/json">{"plans":[]}</script>' });
        return route.fulfill({ contentType: 'text/html', body: `<script id="marketing-pricing-props" type="application/json">${JSON.stringify(payloadFor(code))}</script>` });
    });
    await page.goto('http://pricing.test/fr/pricing?currency=GBP&utm_source=test#plans');
    await page.locator('.mp-billing-toggle button').nth(1).click();
    await page.locator('.mp-question summary').click();
    await page.evaluate(() => { window.documentMarker = 'preserved'; });
    const selected = code => page.locator(`.mp-currencies a[aria-current="true"]`).filter({ hasText: new RegExp(`^${code}$`) }).waitFor({ timeout: 3000 });
    const choose = code => page.locator('.mp-currencies a').getByText(code, { exact: true }).click();

    for (const code of codes.slice(1).concat('GBP')) {
        await choose(code);
        await selected(code);
        assert.equal(await page.evaluate(() => window.documentMarker), 'preserved', 'currency changes must not reload the document');
        assert.equal(await page.locator('.mp-billing-toggle button').nth(1).getAttribute('aria-pressed'), 'true');
        assert.equal(await page.locator('.mp-price strong').innerText(), `${code} 80`);
        assert.equal(await page.locator('.mp-addon-price strong').innerText(), `Yearly ${code}`);
        assert.equal(await page.locator('.mp-table tbody td').innerText(), `Addon ${code}`);
        assert.equal(await page.locator('.mp-trial p').innerText(), `Trial ${code}`);
        assert.equal(await page.locator('.mp-question p').innerText(), `Trial answer ${code}`);
        assert.equal(await page.locator('.mp-question').getAttribute('open'), '');
        assert.equal(await page.locator('.mp-plan a').getAttribute('href'), `/register?currency=${code}`);
        const url = new URL(page.url());
        assert.equal(url.pathname, '/fr/pricing');
        assert.equal(url.searchParams.get('currency'), code);
        assert.equal(url.searchParams.get('utm_source'), 'test');
        assert.equal(url.hash, '#plans');
        const languageUrl = new URL(await page.locator('[data-locale-url]').getAttribute('data-locale-url'));
        assert.equal(languageUrl.searchParams.get('currency'), code, 'changing language must retain the updated currency');
        assert.equal(languageUrl.pathname, '/de/pricing');
        assert.equal(languageUrl.searchParams.get('utm_source'), 'test');
    }
    assert.equal(requests.filter(request => request.type === 'document').length, 1);
    assert.equal(requests.filter(request => request.type === 'fetch').length, 10);

    responseMode = 'slow';
    await choose('CAD');
    await page.waitForFunction(() => document.querySelector('.mp-currencies [aria-busy="true"]'));
    await selected('GBP');
    await choose('EUR');
    await selected('EUR');
    releaseSlow();
    await page.waitForLoadState('networkidle');
    await selected('EUR');

    // A pending request may already have changed the server's session currency.
    // Clicking the displayed currency must explicitly restore that preference.
    await choose('CAD');
    await page.waitForFunction(() => document.querySelector('.mp-currencies [aria-busy="true"]'));
    const restoredPreference = page.waitForResponse(response => response.request().resourceType() === 'fetch' && new URL(response.url()).searchParams.get('currency') === 'EUR', { timeout: 3000 });
    await choose('EUR');
    await restoredPreference;
    releaseSlow();
    await page.waitForLoadState('networkidle');
    await selected('EUR');

    for (const mode of ['failure', 'missing', 'malformed']) {
        responseMode = mode;
        await choose('USD');
        await page.getByRole('alert').waitFor();
        await selected('EUR');
        assert.equal(new URL(page.url()).searchParams.get('currency'), 'EUR');
        assert.equal(await page.locator('.mp-price strong').innerText(), 'EUR 80');
    }
    responseMode = 'success';
    const restoredAfterFailure = page.waitForResponse(response => response.request().resourceType() === 'fetch' && new URL(response.url()).searchParams.get('currency') === 'EUR', { timeout: 3000 });
    await choose('EUR');
    await restoredAfterFailure;
    await page.waitForFunction(() => document.querySelector('.mp-currencies [aria-busy="false"]'));
    await choose('USD');
    await selected('USD');
    assert.equal(await page.getByRole('alert').count(), 0);
    await page.locator('.mp-billing-toggle button').nth(0).click();
    assert.equal(await page.locator('.mp-price strong').innerText(), 'USD 100');
    assert.equal(await page.locator('.mp-addon-price strong').innerText(), 'Monthly USD');
    assert.deepEqual(errors, []);
    console.log('PASS: all 10 currencies load via fetch; billing, FAQs and URL survive; latest request wins; errors retain prices and allow retry.');
} finally {
    await browser.close();
}
