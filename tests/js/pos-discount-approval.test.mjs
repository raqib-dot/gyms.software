// @ts-check
//
// A cashier who is not allowed to give discounts on a till is asked for a
// manager's PIN for every discount, not only the big ones. The server
// refuses any discount from them that a manager did not approve, and on a
// card sale that refusal came after the reader had charged the card. The
// server half is tests/Feature/PosManagerApprovalOnceTest.php.

import test from 'node:test';
import assert from 'node:assert/strict';

import {
    cartDiscountBase,
    discountNeedsOverride,
    lineDiscountBase,
} from '../../resources/js/pos-register/cart/discountApproval.js';

/** A cart line as the store holds it. */
function cartLine({ price, qty = 1, discount = null, eligible = false, memberPrice = null }) {
    return {
        localLineId: `l${price}-${qty}`,
        productId: 1,
        productName: 'Item',
        sku: '',
        unitPrice: price,
        taxRatePercent: 20,
        priceIncludesTax: true,
        eligibleForMemberDiscount: eligible,
        memberPrice,
        memberDiscountPercentage: 0,
        quantity: qty,
        lineDiscount: discount,
        note: '',
    };
}

test('a cashier who may give discounts is only asked about the big ones', () => {
    assert.equal(discountNeedsOverride('percent', 10, 'cart'), false);
    assert.equal(discountNeedsOverride('percent', 25, 'cart'), true);
    assert.equal(discountNeedsOverride('amount', 5, 'line', true), false);
    assert.equal(discountNeedsOverride('amount', 20, 'line', true), true);
});

test('a cashier who may not give discounts is asked about every one', () => {
    assert.equal(discountNeedsOverride('percent', 10, 'cart', false), true);
    assert.equal(discountNeedsOverride('amount', 1, 'line', false), true);
    assert.equal(discountNeedsOverride('percent', '5', 'line', false), true);
});

test('no discount never asks, whoever is on the till', () => {
    assert.equal(discountNeedsOverride('none', 50, 'cart', false), false);
    assert.equal(discountNeedsOverride('percent', 0, 'cart', false), false);
    assert.equal(discountNeedsOverride('amount', '', 'line', false), false);
});

// A typed amount used to be held against a fixed figure only (50.00 on the
// cart, 20.00 on a line), so 9.99 off a 10.00 basket asked nobody while 25%
// off the same basket asked for a PIN. It is now also measured as its share
// of what it comes off.

test('an amount off the cart is asked about when it is a quarter of the basket', () => {
    assert.equal(discountNeedsOverride('amount', 9.99, 'cart', true, 10), true);
    assert.equal(discountNeedsOverride('amount', 2.5, 'cart', true, 10), true);
    assert.equal(discountNeedsOverride('amount', 0.7, 'cart', true, 2.8), true);
    assert.equal(discountNeedsOverride('amount', 2.49, 'cart', true, 10), false);
    assert.equal(discountNeedsOverride('amount', 20, 'cart', true, 200), false);
    // The fixed figure still counts on a big basket.
    assert.equal(discountNeedsOverride('amount', 50, 'cart', true, 1000), true);
});

test('an amount off a line is asked about when it is half the line', () => {
    assert.equal(discountNeedsOverride('amount', 15, 'line', true, 15), true);
    assert.equal(discountNeedsOverride('amount', 7.5, 'line', true, 15), true);
    assert.equal(discountNeedsOverride('amount', 19, 'line', true, 3), true);
    assert.equal(discountNeedsOverride('amount', 7.49, 'line', true, 15), false);
    assert.equal(discountNeedsOverride('amount', 1, 'line', true, 3), false);
});

test('an amount with nothing to measure it against is asked about', () => {
    // Set on an empty cart, it comes off whatever is rung up next.
    assert.equal(discountNeedsOverride('amount', 5, 'cart', true, 0), true);
    assert.equal(discountNeedsOverride('percent', 10, 'cart', true, 0), false);
});

test('the cart is measured after line discounts and member prices', () => {
    const cart = {
        customerSummary: null,
        lines: [
            cartLine({ price: 6, qty: 2 }),
            cartLine({ price: 10, discount: { type: 'amount', value: 2 } }),
        ],
    };
    assert.equal(cartDiscountBase(cart), 20);

    const member = { member_pricing: { active: true, plan_discount_percentage: 0 } };
    const tub = cartLine({ price: 30, eligible: true, memberPrice: 24 });
    assert.equal(cartDiscountBase({ customerSummary: member, lines: [tub] }), 24);
});

test('a line is measured without the discount already on it', () => {
    const shake = cartLine({ price: 4.5, qty: 2, discount: { type: 'percent', value: 100 } });
    assert.equal(lineDiscountBase(shake, null), 9);

    const member = { member_pricing: { active: true, plan_discount_percentage: 0 } };
    const tub = cartLine({ price: 30, eligible: true, memberPrice: 24 });
    assert.equal(lineDiscountBase(tub, member), 24);
});
