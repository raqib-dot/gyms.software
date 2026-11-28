import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { mkdir, writeFile } from 'node:fs/promises';
import { chromium } from 'playwright';

const baseUrl = (process.argv[2] ?? 'http://127.0.0.1:8013').replace(/\/$/, '');
const locales = process.argv[3]?.split(',') ?? ['th', 'fr', 'de', 'ja', 'hi'];
// Usage: node tools/playwright/verify-marketing-interactions.mjs BASE LOCALES CLOSED_SIGNUP_BASE
// The last URL may point to a local router that binds signups closed without changing settings.
const waitlistBaseUrl = (process.argv[4] ?? baseUrl).replace(/\/$/, '');
const supported = ['es', 'pt_BR', 'fr', 'de', 'it', 'nl', 'ja', 'ko', 'zh_CN', 'zh_TW', 'hi', 'th', 'vi', 'id', 'ms'];
const catalogs = JSON.parse(execFileSync('php', ['-r', '$out=[];foreach(glob("lang/*/*.php") as $f){$n=basename($f,".php");if(in_array($n,["marketing-ui","pricing-page","marketing-waitlist"]))$out[basename(dirname($f))][$n]=require $f;}echo json_encode($out,JSON_THROW_ON_ERROR);'], { encoding: 'utf8', maxBuffer: 15 * 1024 * 1024 }));
const output = 'storage/app/marketing-translations/verification';
const report = { baseUrl, waitlistBaseUrl, checks: [], blockedRequests: [], errors: [] };
const browser = await chromium.launch({ headless: true });
let referencePrices;
const template = 'Hi :name,\n\nYour membership is due to renew soon. If you have any questions about your plan, our team is happy to help.\n\n– The IronWorks Team';

try {
    for (const locale of locales) {
        assert(supported.includes(locale), `Unsupported non-English locale: ${locale}`);
        const copy = catalogs[locale];
        assert(copy?.['marketing-ui'] && copy?.['pricing-page'] && copy?.['marketing-waitlist'], `${locale}: catalogs must be materialized first`);
        const dictionary = { ...copy['marketing-ui'], ...copy['marketing-waitlist'].text };
        const translated = (key, replacements = {}) => {
            assert.equal(typeof dictionary[key], 'string', `${locale}: missing test translation ${key}`);
            return dictionary[key].replace(/:([A-Za-z][A-Za-z0-9_]*)/g, (slot, name) => Object.hasOwn(replacements, name) ? String(replacements[name]) : slot);
        };
        const segment = locale.replace('_', '-').toLowerCase();
        const context = await browser.newContext({ viewport: { width: 1440, height: 1000 }, reducedMotion: 'reduce' });
        // These checks exercise local previews and invalid forms only. Prevent any
        // unexpected action from reaching a real signup, enquiry or payment endpoint.
        await context.route('**/*', async route => {
            if (!['GET', 'HEAD', 'OPTIONS'].includes(route.request().method())) {
                report.blockedRequests.push({ locale, method: route.request().method(), url: route.request().url() });
                await route.abort('blockedbyclient');
            } else {
                await route.continue();
            }
        });
        const page = await context.newPage();
        const runtimeErrors = [];
        page.on('pageerror', error => runtimeErrors.push(error.message));
        const visit = async (path, origin = baseUrl) => {
            const response = await page.goto(`${origin}/${segment}${path}`, { waitUntil: 'networkidle' });
            assert.equal(response.status(), 200, `${locale}${path}`);
        };
        const check = async (name, action) => {
            try {
                await action();
                report.checks.push({ locale, name });
            } catch (error) {
                report.errors.push({ locale, name, error: error.message });
                console.error(`${locale} ${name}: ${error.message}`);
            }
        };

        await check('pricing cadence and currency', async () => {
            const priceData = () => page.locator('.pr-tier-price-value[data-monthly]').evaluateAll(nodes => nodes.map(node => ({ monthly: node.dataset.monthly, annual: node.dataset.annual })));
            if (!referencePrices) {
                const response = await page.goto(`${baseUrl}/en/pricing`, { waitUntil: 'networkidle' });
                assert.equal(response.status(), 200);
                referencePrices = await priceData();
            }
            await visit('/pricing');
            const pricing = copy['pricing-page'];
            assert.equal(await page.locator('h1').innerText(), pricing.hero_heading);
            assert.deepEqual(await priceData(), referencePrices, 'Localized prices must match the English price list');
            for (const period of ['annual', 'monthly']) {
                await page.locator(`#billing-toggle [data-period="${period}"]`).click();
                const prices = await page.locator('.pr-tier-price-value[data-monthly]').evaluateAll((nodes, chosen) => nodes.map(node => ({ actual: node.textContent, expected: node.dataset[chosen] })), period);
                assert(prices.length > 0, 'No pricing cards');
                assert(prices.every(price => price.actual === price.expected), `${period}: displayed prices must match the selected cadence`);
                const labels = await page.locator('[data-billing-cadence]').allTextContents();
                assert(labels.length > 0 && labels.every(label => label === pricing.billing[`${period}_cadence`]), `${period}: cadence must remain translated`);
            }
            const currencies = page.locator('[data-pricing-currency-option]');
            assert.deepEqual(await currencies.evaluateAll(nodes => nodes.map(node => node.dataset.pricingCurrencyOption)), ['USD']);
            assert(await page.locator('[data-pricing-currency-switch]').isHidden(), 'A single price list should not expose a currency switch');
            assert.equal(await page.locator('[data-pricing-currency-option][aria-current="true"]').getAttribute('data-pricing-currency-option'), 'USD');
            assert((await page.locator('.pr-tier-price-currency').allTextContents()).every(symbol => symbol === '$'), 'Translation must preserve the USD currency');
        });

        await check('waitlist open, local validation and close', async () => {
            await visit('/pricing', waitlistBaseUrl);
            const trigger = page.locator('[data-registration-waitlist]:visible').first();
            assert(await trigger.count() > 0, 'Registration must be closed to verify the real waitlist entry point');
            await trigger.click();
            const dialog = page.locator('dialog.rw-dialog');
            await dialog.waitFor({ state: 'visible' });
            assert.equal(await dialog.locator('#rw-title').innerText(), translated('Get an email when registration opens'));
            assert.equal(await dialog.locator('.rw-close').getAttribute('aria-label'), translated('Close'));
            assert.equal(await page.locator('#rw-first-name').evaluate(node => document.activeElement === node), true);
            await dialog.locator('button[type="submit"]').click();
            for (const [field, message] of [['first-name', 'Please tell us your first name.'], ['last-name', 'Please tell us your last name.'], ['email', 'That email address does not look right.']]) {
                assert.equal(await dialog.locator(`#rw-${field}-error`).innerText(), translated(message));
                assert.equal(await dialog.locator(`#rw-${field}`).getAttribute('aria-invalid'), 'true');
            }
            await dialog.locator('.rw-close').click();
            await dialog.waitFor({ state: 'hidden' });
            await trigger.click();
            await dialog.waitFor({ state: 'visible' });
            await page.keyboard.press('Escape');
            await dialog.waitFor({ state: 'hidden' });
        });

        await check('CRM filters and local message preview', async () => {
            await visit('/features/member-crm');
            const inactive = page.locator('.crm-inactive');
            await inactive.waitFor({ state: 'visible' });
            const days = inactive.locator('select').nth(0);
            const plans = inactive.locator('select').nth(1);
            assert.equal(await days.getAttribute('aria-label'), translated('Filter example members by last visit'));
            assert.equal(await plans.getAttribute('aria-label'), translated('Filter example members by membership'));
            assert.equal(await inactive.locator('tbody .crm-member-cell').count(), 5);
            await days.selectOption('45');
            assert.deepEqual(await inactive.locator('tbody .crm-member-cell strong').allTextContents(), ['Tom Harris', 'Emily Parker']);
            await plans.selectOption('Premium');
            assert.deepEqual(await inactive.locator('tbody .crm-member-cell strong').allTextContents(), ['Emily Parker']);
            assert.equal(await plans.locator('option:checked').textContent(), translated('Premium'));
            await inactive.locator('input').fill('no matching name');
            assert.equal(await inactive.locator('.crm-empty-state').innerText(), translated('No example members match these filters.'));
            await inactive.locator('input').fill('');
            await days.selectOption('30');
            await plans.selectOption('all');
            assert.equal(await inactive.locator('tbody .crm-member-cell').count(), 5);

            await page.locator('.crm-followups tbody button.crm-row-action').first().click();
            const composer = page.locator('.crm-composer');
            assert.equal(await composer.locator('.crm-recipient strong').innerText(), 'Lisa Thompson');
            await composer.locator('select').selectOption('renewal');
            const textarea = composer.locator('textarea');
            assert.equal(await textarea.inputValue(), translated(template, { name: 'Lisa' }));
            await composer.locator('[role="group"] button').nth(1).click();
            assert.equal(await composer.locator('[role="group"] button').nth(1).getAttribute('aria-pressed'), 'true');
            await composer.locator('button[type="submit"]').click();
            assert.equal(await composer.locator('[role="status"]').innerText(), translated(':channel preview saved for :recipient. Nothing was sent.', { channel: 'SMS', recipient: 'Lisa Thompson' }));
            await textarea.fill('');
            assert(await composer.locator('button[type="submit"]').isDisabled());
        });

        await check('class booking and cancellation preview', async () => {
            await visit('/features/class-scheduling');
            const preview = page.locator('.cs-booking-desktop');
            await preview.waitFor({ state: 'visible' });
            assert.equal(await preview.getAttribute('aria-label'), translated('Try the class booking preview'));
            const day = preview.locator('.cs-booking-days button').nth(1);
            await day.click();
            assert.equal(await day.getAttribute('aria-pressed'), 'true');
            assert.equal(await preview.locator('[role="status"]').innerText(), translated('Showing :label :value1 May. Preview only.', { label: translated('Tue'), value1: 13 }));
            const row = preview.locator('.cs-booking-row').first();
            const button = row.locator('button');
            const status = preview.locator('[role="status"]');
            assert.equal(await row.locator('.cs-booking-spaces').innerText(), '12/20');
            for (const [selected, verb, count] of [[true, 'booked', '13/20'], [false, 'cancelled', '12/20']]) {
                await button.click();
                assert.equal(await button.getAttribute('aria-pressed'), String(selected));
                assert.equal(await button.innerText(), translated(selected ? 'Cancel' : 'Book'));
                assert.equal(await row.locator('.cs-booking-spaces').innerText(), count);
                assert.equal(await status.innerText(), translated(':name :value1 for :value2 :value3 May. Preview only.', { name: translated('Yoga'), value1: translated(verb), value2: translated('Tue'), value3: 13 }));
            }
        });

        if (runtimeErrors.length) report.errors.push({ locale, name: 'browser runtime', errors: runtimeErrors });
        await context.close();
        console.log(`${locale}: interaction checks completed.`);
    }
    await mkdir(output, { recursive: true });
    await writeFile(`${output}/interactions-${locales.join('-')}.json`, JSON.stringify(report, null, 2));
    assert.deepEqual(report.blockedRequests, [], 'An interaction attempted a non-read-only request; it was blocked');
    assert.deepEqual(report.errors, [], `${report.errors.length} interaction failures`);
    console.log(`PASS: ${report.checks.length} localized interaction checks; no signup, enquiry or payment requests.`);
} finally {
    await browser.close();
}
