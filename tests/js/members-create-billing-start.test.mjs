// @ts-check
//
// The add-member form's Billing Start is the day a plan that renews by
// itself takes its first automatic payment. Both dates default to today.
// When staff backdated the start, Billing Start stayed on today and the
// member was charged the day they joined (MemberController::store).

import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

import { applyStartDateChange, firstPaymentHint } from '../../resources/js/members-create/billingStart.js';

const app = readFileSync('resources/js/members-create/MemberCreateApp.jsx', 'utf8');
const section = readFileSync('resources/js/members-create/components/MembershipSection.jsx', 'utf8');

const TODAY = '2026-09-27';
const fresh = { membership_start_date: TODAY, billing_start_date: TODAY };

test('backdating the start takes Billing Start back with it while the two were the same', () => {
    const next = applyStartDateChange(fresh, '2026-09-20');

    assert.equal(next.membership_start_date, '2026-09-20');
    assert.equal(next.billing_start_date, '2026-09-20');
});

test('moving the start later takes Billing Start with it too', () => {
    const next = applyStartDateChange(fresh, '2026-10-05');

    assert.equal(next.billing_start_date, '2026-10-05');
});

test('a Billing Start staff chose is kept when the start moves back', () => {
    const chosen = { membership_start_date: TODAY, billing_start_date: '2026-10-01' };

    const next = applyStartDateChange(chosen, '2026-09-20');

    assert.equal(next.membership_start_date, '2026-09-20');
    assert.equal(next.billing_start_date, '2026-10-01');
});

test('Billing Start never sits before the start', () => {
    const chosen = { membership_start_date: TODAY, billing_start_date: '2026-10-01' };

    assert.equal(applyStartDateChange(chosen, '2026-10-10').billing_start_date, '2026-10-10');
});

test('clearing the start leaves Billing Start alone', () => {
    const next = applyStartDateChange(fresh, '');

    assert.equal(next.membership_start_date, '');
    assert.equal(next.billing_start_date, TODAY);
});

test('the hint names the day the first automatic payment is taken', () => {
    assert.equal(
        firstPaymentHint({ membership_start_date: TODAY, billing_start_date: '2026-10-01' }, TODAY),
        'The first automatic payment is taken on 01/10/2026. Nothing is charged before then.',
    );
    assert.equal(
        firstPaymentHint(fresh, TODAY),
        'The first automatic payment is taken one billing period after the start date.',
    );
    // A Billing Start that is today or has passed does not count.
    assert.equal(
        firstPaymentHint({ membership_start_date: '2026-09-20', billing_start_date: TODAY }, TODAY),
        'The first automatic payment is taken on the first renewal date after today, counted from the start date.',
    );
});

test('the form uses these for the start date and shows the hint for automatic plans only', () => {
    assert.match(app, /applyStartDateChange\(current, value\)/);
    assert.match(section, /selectedPlan\?\.renewsAutomatically && \(/);
    assert.match(section, /firstPaymentHint\(form, today\)/);
});
