// @ts-check
//
// The joining fee hint on the plan form tells the owner where the fee is
// charged and where they must take it themselves. It has to match what the
// checkouts do:
//
// - website card (Stripe) and PayPal checkouts add it to the first payment
//   (WebsiteMembershipCheckoutController);
// - kiosk registration by card, on the hosted card page or the card reader,
//   adds it too (KioskController::kioskJoiningFeeFor). The kiosk offers no
//   PayPal;
// - Direct Debit sign-ups, cash and memberships added by staff do not.
//
// The earlier hint said to take it yourself for "any other sign-up", which
// covered kiosk card joins. An owner following it charged the member twice.

import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const dialog = readFileSync('resources/js/plans/components/PlanDialog.jsx', 'utf8');

/** The hint text of the Joining fee field. */
function joiningFeeHint() {
    const match = dialog.match(/label="Joining fee"\s+hint="([^"]*)"/);
    assert.ok(match, 'The plan form should have a Joining fee field with a hint.');

    return match[1];
}

test('the hint names kiosk card joins among the sign-ups that already charge the fee', () => {
    const hint = joiningFeeHint();

    assert.match(hint, /by card on your website or kiosk/);
    assert.match(hint, /by PayPal on your website/);
});

test('the hint names the sign-ups where the owner takes the fee', () => {
    const hint = joiningFeeHint();

    assert.match(hint, /For Direct Debit, cash or a sign-up at the desk, take it yourself\./);
});

test('the hint no longer tells owners to take it for every other sign-up', () => {
    const hint = joiningFeeHint();

    assert.doesNotMatch(hint, /any other sign-up/);
    assert.doesNotMatch(hint, /kiosk[^.]*take it yourself/);
});
