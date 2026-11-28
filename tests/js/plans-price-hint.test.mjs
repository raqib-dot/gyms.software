// @ts-check
//
// The nightly renewal charge for a member still inside a contract is capped at
// the price they signed at (MembershipRenewalChargeService::renewalPrice), so a
// price rise on the plan form does not raise it. Rolling members pay the
// plan's new price. A payment taken at the kiosk or till after a failed one
// still uses the plan's price, so the hint only speaks for automatic renewals
// and does not promise the signed price until the contract ends.

import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const dialog = readFileSync('resources/js/plans/components/PlanDialog.jsx', 'utf8');

/** The hint text of the Price field. */
function priceHint() {
    const match = dialog.match(/label="Price"\s+hint="([^"]*)"/);
    assert.ok(match, 'The plan form should have a Price field with a hint.');

    return match[1];
}

test('the price hint says automatic renewals inside a contract are capped at the signed price', () => {
    const hint = priceHint();

    assert.match(hint, /Automatic renewals for members inside a contract/);
    assert.match(hint, /no more than the price they signed up at/);
});

test('the price hint does not promise that members keep their price', () => {
    const hint = priceHint();

    assert.doesNotMatch(hint, /existing members keep/i);
    assert.doesNotMatch(hint, /keep the price/i);
    assert.doesNotMatch(hint, /until the contract ends/i);
});
