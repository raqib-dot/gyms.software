import assert from 'node:assert/strict';
import { mkdir } from 'node:fs/promises';
import { chromium } from 'playwright';

const base = process.argv[2] ?? 'http://127.0.0.1:8010';
const output = 'storage/app/homepage-mockup-review';
await mkdir(output, { recursive: true });
const browser = await chromium.launch({ headless: true });
const errors = [];
try {
    const page = await browser.newPage({ reducedMotion: 'reduce' });
    page.on('pageerror', error => errors.push(error.message));
    await page.goto(`${base}/en`, { waitUntil: 'networkidle' });
    const plans = await page.locator('#marketing-home-props').evaluate(el => JSON.parse(el.textContent).packages);
    assert(plans.length > 0, 'This check requires at least one preview plan.');
    const monthly = page.getByRole('radio', { name: 'Monthly', exact: true });
    const yearly = page.getByRole('radio', { name: /^Yearly/ });
    assert(await monthly.isChecked(), 'Monthly billing is the default.');

    for (const width of [320, 390, 640, 768, 1024, 1440, 1920]) {
        await page.setViewportSize({ width, height: 1000 });
        for (const period of ['yearly', 'monthly']) {
            await page.locator('.hp-billing-toggle label').nth(period === 'yearly' ? 1 : 0).click();
            assert(await (period === 'yearly' ? yearly : monthly).isChecked());
            for (const [index, plan] of plans.entries()) {
                const card = page.locator('.hp-plan').nth(index);
                if (period === 'yearly' && !plan.yearly) {
                    assert.equal(await card.locator('.hp-price').innerText(), 'Not available');
                    assert.equal(await card.locator('a.hp-plan-cta').count(), 0);
                    assert.equal(await card.getByRole('button', { name: 'View monthly plan' }).count(), 1);
                    continue;
                }
                const expectedPrice = period === 'yearly' ? plan.yearly.priceLabel : plan.priceLabel;
                assert.equal(await card.locator('.hp-price-amount').innerText(), expectedPrice);
                assert.equal(await card.locator('.hp-billing-note').innerText(), period === 'yearly'
                    ? `${plan.yearly.totalLabel} billed yearly${plan.yearly.savingsPercent > 0 ? ` · Save ${plan.yearly.savingsPercent}%` : ''}` : 'Billed monthly');
                const link = card.locator('a.hp-plan-cta');
                if (await link.count()) assert.equal(await link.getAttribute('href'), plan.signupUrl);
            }
            const overflow = await page.locator('.hp-billing-toggle, .hp-price, .hp-billing-note').evaluateAll(elements => elements.filter(el => el.scrollWidth > el.clientWidth + 1).length);
            assert.equal(overflow, 0, `${period} controls and prices must fit at ${width}px.`);
            assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1));
            if (period === 'yearly' && [390, 1440].includes(width)) {
                await page.locator('.hp-pricing').screenshot({ path: `${output}/yearly-pricing-${width}.png` });
            }
        }
    }

    await monthly.focus();
    await page.keyboard.press('ArrowRight');
    assert(await yearly.isChecked(), 'Arrow keys select yearly billing.');
    assert.match(await page.getByRole('status').innerText(), /yearly plans, billed annually/);
    await page.keyboard.press('ArrowLeft');
    assert(await monthly.isChecked(), 'Arrow keys restore monthly billing.');

    // Exercise configured, mixed and closed catalogues without changing the database.
    let scenario = 'uniform';
    await page.route(`${base}/en`, async route => {
        const response = await route.fetch();
        const html = await response.text();
        const body = html.replace(/(<script id="marketing-home-props"[^>]*>)(.*?)(<\/script>)/s, (_, open, json, close) => {
            const payload = JSON.parse(json);
            payload.signup.open = scenario !== 'closed';
            payload.packages = [0, 1, 2].map(index => ({
                ...payload.packages[0], id: `billing-fixture-${index}`, symbol: '£',
                yearly: scenario === 'missing' || (scenario === 'mixed' && index === 2) ? null : {
                    price: '75', priceLabel: '£75', totalLabel: '£900',
                    savingsPercent: scenario === 'mixed' && index === 1 ? 0 : 25,
                },
            }));
            return open + JSON.stringify(payload).replace(/</g, '\\u003c') + close;
        });
        await route.fulfill({ response, body });
    });
    for (scenario of ['uniform', 'mixed', 'missing', 'closed']) {
        await page.goto(`${base}/en`, { waitUntil: 'networkidle' });
        await page.locator('.hp-billing-toggle label').nth(1).click();
        for (const width of [320, 390, 1440]) {
            await page.setViewportSize({ width, height: 1000 });
            await page.evaluate(() => document.fonts.ready);
            await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
            const overflow = await page.locator('.hp-billing-toggle, .hp-price, .hp-billing-note').evaluateAll(elements => elements.filter(el => el.scrollWidth > el.clientWidth + 1).map(el => ({ className: el.className, width: el.clientWidth, scrollWidth: el.scrollWidth, text: el.textContent })));
            assert.deepEqual(overflow, [], `${scenario} pricing must fit at ${width}px.`);
        }
        const badge = page.locator('.hp-saving-badge');
        if (scenario === 'missing') {
            assert.equal(await badge.count(), 0);
            assert.equal(await page.locator('.hp-price-unavailable').count(), 3);
        } else {
            assert.equal(await badge.innerText(), scenario === 'mixed' ? 'Save up to 25%' : 'Save 25%');
            assert.equal(await page.locator('.hp-price-amount').first().innerText(), '£75');
            assert.equal(await page.locator('.hp-billing-note').first().innerText(), '£900 billed yearly · Save 25%');
        }
        if (scenario === 'mixed') {
            assert.equal(await page.locator('.hp-billing-note').nth(1).innerText(), '£900 billed yearly');
            assert.equal(await page.locator('.hp-price-unavailable').count(), 1);
            await page.getByRole('button', { name: 'View monthly plan' }).click();
            assert(await monthly.isChecked());
        }
        if (scenario === 'closed') {
            assert.equal(await page.locator('a.hp-plan-cta').count(), 0);
            const waitlist = page.locator('.hp-plan button[data-registration-waitlist]');
            assert.equal(await waitlist.count(), 3);
            // Each plan's button opens the registration waitlist form.
            await waitlist.first().click();
            await page.locator('.rw-dialog[open]').waitFor();
            await page.locator('.rw-close').click();
            await page.locator('.rw-dialog[open]').waitFor({ state: 'detached' });
        }
    }
    assert.deepEqual(errors, []);
    console.log('PASS: Backend annual quotes, derived savings, missing prices, mixed discounts, closed signups, keyboard controls, seven viewport sizes and no JavaScript errors.');
} finally {
    await browser.close();
}
