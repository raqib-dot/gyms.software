import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { mkdir } from 'node:fs/promises';
import { chromium } from 'playwright';

const base = process.argv[2] ?? 'http://127.0.0.1:8017';
const catalogs = JSON.parse(execFileSync('php', ['-r', '$r=[];foreach(["en","ar","fr","de","ja"] as $l){$r[$l]=(require "lang/$l/home-page.php")["text"];}echo json_encode($r,JSON_THROW_ON_ERROR);'], { encoding: 'utf8' }));
const browser = await chromium.launch();
const errors = [];
try {
    const page = await browser.newPage({ reducedMotion: 'reduce' });
    page.on('pageerror', error => errors.push(error.message));
    for (const [locale, copy] of Object.entries(catalogs)) {
        await page.route(`${base}/${locale}`, async route => {
            const response = await route.fetch();
            const html = await response.text();
            const body = html.replace(/(<script id="marketing-home-props"[^>]*>)(.*?)(<\/script>)/s, (_, open, json, close) => {
                const payload = JSON.parse(json);
                payload.signup.open = true;
                payload.packages = [true, false].map((annual, index) => ({
                    id: `fixture-${index}`, name: 'Basic', description: copy['Flexible tools for your gym.'],
                    price: '100', priceLabel: '£100', symbol: '£', signupUrl: '/register?package=fixture',
                    ctaLabel: copy['Start on :plan'].replace(':plan','Basic'), featured: annual,
                    yearly: annual ? { price: '75', priceLabel: '£75', totalLabel: '£900', savingsPercent: 25 } : null,
                    features: [{ label: copy['Members'], value: copy['Unlimited members'] }],
                }));
                return open + JSON.stringify(payload).replace(/</g, '\\u003c') + close;
            });
            await route.fulfill({ response, body });
        });
        await page.goto(`${base}/${locale}`, { waitUntil: 'domcontentloaded' });
        const status = page.locator('.hp-pricing [role="status"]');
        await status.waitFor({ state: 'attached' });
        assert.equal(await status.textContent(), copy['Showing monthly plans, billed monthly.']);
        await page.locator('.hp-billing-toggle label').nth(1).click();
        assert.equal(await status.textContent(), copy['Showing yearly plans, billed annually.']);
        assert.equal(await page.locator('.hp-price-amount').first().innerText(), '£75');
        assert.equal(await page.locator('.hp-price-unavailable').innerText(), copy['Not available']);
        assert.equal(await page.locator('.hp-plan-cta').last().innerText(), copy['View monthly plan']);
        for (const width of [390, 1440]) {
            await page.setViewportSize({ width, height: 1000 });
            await page.evaluate(() => document.fonts.ready);
            const overflow = await page.locator('.hp-billing-toggle, .hp-price, .hp-billing-note').evaluateAll(elements => elements.filter(element => element.scrollWidth > element.clientWidth + 1).map(element => ({ className:element.className, width:element.clientWidth, scrollWidth:element.scrollWidth, text:element.textContent })));
            assert.deepEqual(overflow, [], `${locale}: billing overflow at ${width}`);
        }
        if (locale === 'ar') {
            await mkdir('storage/app/home-resources-translations-review', { recursive:true });
            await page.locator('.hp-pricing').screenshot({ path:'storage/app/home-resources-translations-review/ar-pricing-1440.png' });
        }
        await page.locator('button.hp-plan-cta').click();
        assert.equal(await status.textContent(), copy['Showing monthly plans, billed monthly.']);
        console.log(`PASS ${locale}: translated monthly/annual states, unavailable annual quote and unchanged prices`);
    }
    assert.deepEqual(errors, []);
} finally {
    await browser.close();
}
