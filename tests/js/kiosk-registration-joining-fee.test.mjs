// @ts-check
//
// The kiosk sign-up tells a new member about a plan's joining fee only where
// the kiosk bills it. A card or reader payment takes the fee with the first
// payment (KioskController::kioskJoiningFeeFor). Pay at reception leaves a
// bill at the till for the plan alone, so a kiosk that can only send people
// to reception quoted a fee that never appeared on their bill.

import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const read = (path) => readFileSync(new URL(`../../${path}`, import.meta.url), 'utf8');
const kiosk = read('resources/js/kiosk/index.tsx');

const registrationStart = kiosk.indexOf('const MemberRegistration = (');
const registration = kiosk.slice(registrationStart, kiosk.indexOf('Choose your membership', registrationStart) + 4000);

test('the kiosk knows whether it takes a card before any plan is picked', () => {
    assert.notEqual(registrationStart, -1);
    // Page-wide, not per selected plan: every tile needs the answer, and
    // payMethod is "none" until a paid plan is selected.
    assert.match(registration, /const cardIsBeingTaken = cardReaderEnabled \|\| cardPaymentEnabled;/);
});

test('a plan tile only quotes the joining fee when a card or reader payment takes it', () => {
    assert.match(
        registration,
        /const joiningFee = free \|\| !cardIsBeingTaken\s*\?\s*0\s*:\s*Math\.max\(0, Number\(plan\.joining_fee \|\| 0\)\);/,
    );
    assert.match(registration, /\{joiningFee > 0 \? \(\s*<span className="kreg-option-sub">Plus a \{formatCurrency\(joiningFee/);
});

test('the pay button adds the fee only for a card or reader payment', () => {
    assert.match(registration, /const cardTakesJoiningFee = payMethod === 'reader' \|\| payMethod === 'card';/);
    assert.match(registration, /selectedPlanPrice \+ \(cardTakesJoiningFee \? selectedPlanJoiningFee : 0\)/);
});
