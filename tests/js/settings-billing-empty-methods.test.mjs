import assert from 'node:assert/strict';
import test from 'node:test';

// The API module reads the CSRF meta tag and calls window.fetch, so both are
// stubbed before it loads.
const sent = [];
globalThis.document = { querySelector: () => null };
globalThis.window = {
    location: { origin: 'https://gym.test' },
    fetch: async (url, options) => {
        sent.push({ url, options });
        return { ok: true, json: async () => ({}) };
    },
};

const { saveBillingSettings } = await import('../../resources/js/settings-billing/services/billingSettingsApi.js');

test('switching every payment method off still sends the accepted_methods key', async () => {
    sent.length = 0;
    await saveBillingSettings('/settings/payments', { form: { accepted_methods: [] }, period: 'this_month' });

    const body = sent[0].options.body;
    // FormData cannot carry an empty array. BillingPaymentsController accepts
    // this empty value (null once Laravel converts it) as "none" and keeps
    // cash on; without the key the save is rejected.
    assert.deepEqual(body.getAll('accepted_methods'), ['']);
    assert.deepEqual(body.getAll('accepted_methods[]'), []);
});

test('switched-on methods are sent as a list', async () => {
    sent.length = 0;
    await saveBillingSettings('/settings/payments', { form: { accepted_methods: ['cash', 'stripe'] }, period: '' });

    const body = sent[0].options.body;
    assert.deepEqual(body.getAll('accepted_methods[]'), ['cash', 'stripe']);
    assert.equal(body.has('accepted_methods'), false);
});

test('the VAT number and the receipt tax switch are sent with the tax settings', async () => {
    sent.length = 0;
    await saveBillingSettings('/settings/payments', {
        form: { accepted_methods: ['cash'], tax: { vat_number: 'GB123456789', show_on_receipts: true } },
        period: '',
    });

    const body = sent[0].options.body;
    // Without these two keys the controller keeps what was saved before, so
    // a page that never sent them could not change either one.
    assert.equal(body.get('tax[vat_number]'), 'GB123456789');
    assert.equal(body.get('tax[show_on_receipts]'), '1');
});

const { receiptNumberExample } = await import('../../resources/js/settings-billing/services/receiptNumber.js');

test('the receipt number example drops the characters the server drops', () => {
    // GymReceiptSettings::receiptPrefix keeps A-Z, 0-9 and "-", and uses RCP
    // when nothing is left. The hint must show the number members will get.
    assert.equal(receiptNumberExample('gym #1', 42), 'GYM1-0042');
    assert.equal(receiptNumberExample(' inv- ', '7'), 'INV-0007');
    assert.equal(receiptNumberExample('£££', 1), 'RCP-0001');
    assert.equal(receiptNumberExample('', undefined), 'RCP-0001');
    assert.equal(receiptNumberExample('RCP', 12345), 'RCP-12345');
});
