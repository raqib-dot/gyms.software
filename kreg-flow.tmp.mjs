// Temporary: drives the new registration flow in a real browser. Deleted after use.
import { chromium } from 'playwright';

const [, , base, outDir] = process.argv;
const browser = await chromium.launch();
const page = await browser.newPage({ viewport: { width: 1280, height: 800 } });

let verified = false;
let registerCalls = 0;
let failRegisterOnce = process.env.FAIL_REGISTER === '1';
let registered = null;

await page.route('**/register/member/email-verification**', (route) => route.fulfill({
    json: route.request().method() === 'POST'
        ? { success: true, otp_required: true, verified: false, sent: true }
        : { success: true, otp_required: true, verified, sent: true },
}));
await page.route('**/card-reader/payments', (route) => route.fulfill({
    json: {
        success: true, reference: 'bi_stub_1', status: 'succeeded', settled: true, succeeded: true,
        reader_label: 'Front desk reader', amount: 49, currency: 'GBP',
    },
}));
await page.route('**/register/member', (route) => {
    registerCalls += 1;
    registered = JSON.parse(route.request().postData() || '{}');
    if (failRegisterOnce) {
        failRegisterOnce = false;
        return route.fulfill({ status: 422, json: { success: false, message: 'An account with this email already exists at this gym.' } });
    }
    return route.fulfill({ json: { success: true, member_id: 1, member_number: 'M1', pin_delivery: { method: 'email', status: 'sent' } } });
});

await page.goto(`${base}/build/kreg-verify.html`, { waitUntil: 'load' });
await page.waitForSelector('.kreg-shell');

const putKeyboardAway = async () => {
    await page.evaluate(() => document.activeElement && document.activeElement.blur());
    const hide = await page.$('.kiosk-kb-hide');
    if (hide) await hide.dispatchEvent('pointerdown');
};

const fit = async (name) => {
    const box = await page.evaluate(() => {
        const root = document.getElementById('kiosk-react-root');
        return { client: root.clientHeight, scroll: root.scrollHeight, cw: root.clientWidth, sw: root.scrollWidth };
    });
    console.log(name, box.scroll > box.client || box.sw > box.cw ? `SCROLLS ${JSON.stringify(box)}` : 'fits');
    if (outDir) await page.screenshot({ path: `${outDir}/${name}.png` });
};

await page.fill('[name=first_name]', 'Alex');
await page.fill('[name=last_name]', 'Morgan');
await page.fill('[name=email]', 'alex.morgan@example.test');
await page.fill('[name=phone]', '07700900123');
await page.selectOption('[aria-label=Year]', '1990');
await page.selectOption('[aria-label=Month]', '05');
await page.selectOption('[aria-label=Day]', '14');
await page.selectOption('[name=gender]', 'Female');
await page.click('.kreg-terms');
await putKeyboardAway();

await page.click('.is-continue');
await page.waitForTimeout(300);
await page.click('.is-continue');
await page.fill('[name=emergency_contact_name]', 'Sam Morgan');
await page.fill('[name=emergency_contact_phone]', '07700900456');
await putKeyboardAway();
await page.click('.is-continue');
await page.waitForSelector('.kreg-confirm');
await page.waitForTimeout(400);

console.log('waiting-on-email', JSON.stringify(await page.evaluate(() => ({
    box: !!document.querySelector('.kreg-box.is-waiting'),
    note: document.querySelector('.kreg-actions-notes .kreg-note')?.textContent,
    payDisabled: document.querySelector('.is-continue')?.disabled,
}))));
await fit('flow-2-waiting-for-link');

verified = true;
await page.waitForFunction(() => !document.querySelector('.kreg-box.is-waiting'), null, { timeout: 8000 });
await fit('flow-3-verified-renewal-question');

await page.click('.kreg-choice .kreg-option:first-child');
await page.waitForTimeout(200);
console.log('ready-to-pay', JSON.stringify(await page.evaluate(() => ({
    payDisabled: document.querySelector('.is-continue')?.disabled,
    payLabel: document.querySelector('.is-continue')?.textContent?.trim(),
}))));
await fit('flow-4-ready-to-pay');

await page.click('.is-continue');
await page.waitForTimeout(2500);
console.log('register-calls', registerCalls);
console.log('registered-body', JSON.stringify(registered && {
    auto_renew: registered.auto_renew,
    payment_provider: registered.payment_provider,
    pay_at_reception: registered.pay_at_reception,
}));
console.log('after-payment', JSON.stringify(await page.evaluate(() => ({
    statuses: [...document.querySelectorAll('.kreg-status')].map((e) => e.textContent),
    finishButton: document.querySelector('.is-continue')?.textContent?.trim(),
    planButtonsDisabled: [...document.querySelectorAll('.kreg-scroll .kreg-option[aria-pressed]')].every((b) => b.disabled),
    done: !!document.querySelector('.kreg-notice-title'),
}))));
await fit('flow-5-after-payment');

await browser.close();
