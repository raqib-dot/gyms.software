// @ts-check
//
// The till has to ring up pounds and pennies.
//
// Iron Paradise prices its stock tax-inclusive: Whey Isolate is GBP 34.99 on
// the shelf at 20% VAT, so three tubs are GBP 104.97 and nothing else. The
// engine used to turn 34.99 into a net 29.16, multiply THAT by three and add
// the VAT back, which charged GBP 104.98 — a rounding error multiplied by the
// quantity.
//
// These are the same figures tests/Feature/PosCartPenniesTest.php asserts
// against PosCartPricingService. The server decides the price, so if the two
// files ever disagree the till is a till that cannot sell.

import test from 'node:test';
import assert from 'node:assert/strict';

import {
    lineMoneyMinor,
    selectCartTotals,
} from '../../resources/js/pos-register/store/slices/cart.slice.js';
import {
    allocateCartDiscountMinor,
    divRoundHalfUp,
    netFromGrossMinor,
    percentOfMinor,
    taxFromGrossMinor,
    taxOnNetMinor,
    toMajor,
    toMinor,
} from '../../resources/js/pos-register/util/money.js';

/** A cart line as the store holds it. */
function line({
    price,
    qty = 1,
    rate = 20,
    includesTax = true,
    discount = null,
    eligible = false,
    memberPrice = null,
    memberPercent = 0,
}) {
    return {
        localLineId: `l${price}-${qty}-${rate}-${includesTax}-${memberPrice}`,
        productId: 1,
        productName: 'Item',
        sku: '',
        unitPrice: price,
        taxRatePercent: rate,
        priceIncludesTax: includesTax,
        eligibleForMemberDiscount: eligible,
        memberPrice,
        memberDiscountPercentage: memberPercent,
        quantity: qty,
        lineDiscount: discount,
        note: '',
    };
}

/** An attached member, as the customer payload spells their entitlement. */
function member({ planPercent = 0 } = {}) {
    return {
        id: 1,
        name: 'Member',
        member_pricing: { active: true, plan_discount_percentage: planPercent },
    };
}

function totalsFor(lines, discount = { type: 'none', value: '' }, customerSummary = null) {
    return selectCartTotals({ cart: { lines, discount, customerSummary } });
}

// ── The pence primitives ─────────────────────────────────────────────────

test('money helpers round a half up on integer pence', () => {
    assert.equal(toMinor(34.99), 3499);
    assert.equal(toMinor('2.60'), 260);
    assert.equal(toMajor(10497), 104.97);

    // 8748.5 tenths of a penny must go UP, which is where a float
    // Math.round(87.475 * ...) quietly goes down.
    assert.equal(divRoundHalfUp(104970000, 12000), 8748);
    assert.equal(divRoundHalfUp(5, 2), 3);
    assert.equal(divRoundHalfUp(4, 2), 2);

    assert.equal(netFromGrossMinor(3499, 20), 2916);
    assert.equal(netFromGrossMinor(10497, 20), 8748);
    assert.equal(taxFromGrossMinor(10497, 20), 1749);
    assert.equal(taxOnNetMinor(3000, 20), 600);
    assert.equal(percentOfMinor(1000, 12.5), 125);

    // A zero rate leaves the money alone.
    assert.equal(taxFromGrossMinor(1500, 0), 0);
    assert.equal(taxOnNetMinor(1500, 0), 0);
});

// ── The worked examples ──────────────────────────────────────────────────

test('a) three GBP 34.99 tubs come to GBP 104.97', () => {
    const t = totalsFor([line({ price: 34.99, qty: 3 })]);
    assert.equal(t.total, 104.97);
    assert.equal(t.taxTotal, 17.49);
    assert.equal(t.subtotal, 87.48);
    assert.deepEqual(t.taxByRate, { 20: 17.49 });
});

test('b) two GBP 2.60 drinks come to GBP 5.20', () => {
    const t = totalsFor([line({ price: 2.6, qty: 2 })]);
    assert.equal(t.total, 5.2);
    assert.equal(t.taxTotal, 0.87);
    assert.equal(t.subtotal, 4.33);
});

test('c) both in one cart come to GBP 110.17', () => {
    const t = totalsFor([
        line({ price: 34.99, qty: 3 }),
        line({ price: 2.6, qty: 2 }),
    ]);
    assert.equal(t.total, 110.17);
    assert.equal(t.taxTotal, 18.36);
    assert.equal(t.subtotal, 91.81);
});

test('d) GBP 19.99 plus GBP 8.50 comes to GBP 28.49', () => {
    const t = totalsFor([
        line({ price: 19.99 }),
        line({ price: 8.5 }),
    ]);
    assert.equal(t.total, 28.49);
});

test('e) seven GBP 2.60 drinks come to GBP 18.20', () => {
    const t = totalsFor([line({ price: 2.6, qty: 7 })]);
    assert.equal(t.total, 18.2);
});

test('f) a tax-exclusive line puts the tax on top', () => {
    const t = totalsFor([line({ price: 10, qty: 3, includesTax: false })]);
    assert.equal(t.subtotal, 30);
    assert.equal(t.taxTotal, 6);
    assert.equal(t.total, 36);
});

test('g) a zero-rated line carries no tax', () => {
    const t = totalsFor([line({ price: 5, qty: 3, rate: 0 })]);
    assert.equal(t.total, 15);
    assert.equal(t.taxTotal, 0);
    assert.equal(t.subtotal, 15);
    assert.deepEqual(t.taxByRate, {});
});

// ── The property the whole change exists for ─────────────────────────────

test('a tax-inclusive line is always quantity x the shelf price', () => {
    const shelfPrices = [34.99, 2.6, 19.99, 8.5, 1.05, 0.99, 12.5, 3.33, 45.0, 7.77];
    for (const price of shelfPrices) {
        for (let qty = 1; qty <= 20; qty++) {
            const t = totalsFor([line({ price, qty })]);
            const expected = Math.round(price * 100) * qty;
            assert.equal(
                toMinor(t.total),
                expected,
                `${qty} x GBP ${price} should be GBP ${toMajor(expected).toFixed(2)}, got GBP ${t.total.toFixed(2)}`
            );
            // And the tax still adds back up to the line.
            assert.equal(toMinor(t.subtotal) + toMinor(t.taxTotal), toMinor(t.total));
        }
    }
});

// ── Discounts ────────────────────────────────────────────────────────────

test('a line discount comes off the shelf price before the VAT is taken out', () => {
    // 3 x 34.99 = 104.97, less a GBP 4.97 line discount = 100.00 flat.
    const t = totalsFor([
        line({ price: 34.99, qty: 3, discount: { type: 'amount', value: 4.97 } }),
    ]);
    assert.equal(t.total, 100);
    assert.equal(t.taxTotal, 16.67); // 10000 - roundHalfUp(10000*100/120) = 10000 - 8333
    assert.equal(t.discountTotal, 4.97);
    // The one subtotal: total plus every discount less every tax, so
    // subtotal - discounts + tax is the total: 88.30 - 4.97 + 16.67 = 100.00.
    assert.equal(t.subtotal, 88.3);
    assert.equal(t.lineDiscounts, 4.97);
});

test('a percentage line discount is taken on the pence', () => {
    // 10% off 3 x 34.99 = 10.50 (1049.7p rounds half up to 1050p).
    const t = totalsFor([
        line({ price: 34.99, qty: 3, discount: { type: 'percent', value: 10 } }),
    ]);
    assert.equal(t.discountTotal, 10.5);
    assert.equal(t.total, 94.47);
});

test('a cart discount is shared out with no penny lost or invented', () => {
    // A GBP 10 cart discount across three lines that do not divide evenly.
    const lines = [
        line({ price: 34.99, qty: 3 }),
        line({ price: 2.6, qty: 2 }),
        line({ price: 19.99, qty: 1 }),
    ];
    const t = totalsFor(lines, { type: 'amount', value: 10 });

    assert.equal(t.orderDiscount, 10);
    assert.equal(t.discountTotal, 10);
    // 104.97 + 5.20 + 19.99 = 130.16, less the tenner.
    assert.equal(t.total, 120.16);
    assert.equal(t.taxTotal, 20.02);
    assert.equal(t.subtotal, 110.14);
    // The identity every surface reconciles against.
    assert.equal(
        toMinor(t.subtotal) - toMinor(t.discountTotal) + toMinor(t.taxTotal),
        toMinor(t.total)
    );
    // And the rows the cashier reads, where only the cart discount has a row
    // of its own, tie out against the subtotal the cart panel shows.
    assert.equal(
        toMinor(t.subtotal) - toMinor(t.lineDiscounts) - toMinor(t.orderDiscount) + toMinor(t.taxTotal),
        toMinor(t.total)
    );
});

test('a cart discount can never take a line below zero', () => {
    const t = totalsFor([line({ price: 5, qty: 1 })], { type: 'amount', value: 500 });
    assert.equal(t.total, 0);
    assert.equal(t.taxTotal, 0);
    assert.equal(t.orderDiscount, 5);
});

test('a percentage cart discount taxes only what is left', () => {
    // 50% off 2 x 2.60 = 2.60 to pay, VAT 0.43 of it.
    const t = totalsFor([line({ price: 2.6, qty: 2 })], { type: 'percent', value: 50 });
    assert.equal(t.orderDiscount, 2.6);
    assert.equal(t.total, 2.6);
    assert.equal(t.taxTotal, 0.43);
});

// ── Mixed rates ──────────────────────────────────────────────────────────

test('each VAT rate keeps its own bucket', () => {
    const t = totalsFor([
        line({ price: 34.99, qty: 3, rate: 20 }),
        line({ price: 5, qty: 2, rate: 5 }),
    ]);
    assert.equal(t.total, 114.97);
    assert.deepEqual(t.taxByRate, { 20: 17.49, 5: 0.48 }); // 1000 - roundHalfUp(1000*10000/10500)
    assert.equal(t.taxTotal, 17.97);
});

test('inclusive and exclusive lines live in the same cart', () => {
    const t = totalsFor([
        line({ price: 34.99, qty: 3, includesTax: true }),
        line({ price: 10, qty: 3, includesTax: false }),
    ]);
    assert.equal(t.total, 140.97);
    assert.equal(t.taxTotal, 23.49);
    assert.equal(t.subtotal, 117.48);
});

// ── Referential stability (React #185 guard) ─────────────────────────────

test('the same cart hands back the same totals object', () => {
    const lines = [line({ price: 34.99, qty: 3 })];
    const state = { cart: { lines, discount: { type: 'none', value: '' } } };
    const first = selectCartTotals(state);
    const second = selectCartTotals(state);
    assert.equal(first, second, 'totals must be reference-stable across calls');

    const changed = totalsFor([line({ price: 34.99, qty: 4 })]);
    assert.notEqual(changed, first);
    assert.equal(changed.total, 139.96);
});

test('an empty cart is zero and reference-stable', () => {
    const first = totalsFor([]);
    const second = totalsFor([]);
    assert.equal(first, second);
    assert.equal(first.total, 0);
    assert.equal(first.taxTotal, 0);
    assert.deepEqual(first.taxByRate, {});
});

// ── The cart discount comes off to the penny ─────────────────────────────
//
// Every case below rang a penny out on the old allocation, which added each
// line's share BEFORE clamping it, so the last line's "remainder" was measured
// against pence that were never actually given away.

test('a GBP 3.33 discount on a GBP 5.20 bill leaves GBP 1.87', () => {
    // Two GBP 2.60 drinks plus a GBP 5.00 item comped to nothing. The comped
    // line can absorb none of the discount, so the other two take all of it.
    const t = totalsFor(
        [
            line({ price: 2.6 }),
            line({ price: 2.6 }),
            line({ price: 5, discount: { type: 'percent', value: 100 } }),
        ],
        { type: 'amount', value: 3.33 }
    );

    assert.equal(t.total, 1.87);
    assert.equal(t.orderDiscount, 3.33);
    assert.equal(
        toMinor(t.subtotal) - toMinor(t.discountTotal) + toMinor(t.taxTotal),
        toMinor(t.total)
    );
});

test('a six-penny discount on a GBP 214.72 bill takes six pence', () => {
    const t = totalsFor(
        [
            line({ price: 25.26 }),
            line({ price: 32.52, qty: 5 }),
            line({ price: 21.96 }),
            line({ price: 2.45, qty: 2 }),
        ],
        { type: 'amount', value: 0.06 }
    );

    assert.equal(t.total, 214.66);
    assert.equal(t.orderDiscount, 0.06);
});

test('a discount that all but clears the bill leaves the last six pence', () => {
    const t = totalsFor(
        [
            line({ price: 24.63 }),
            line({ price: 10.96, qty: 3 }),
            line({ price: 5.16, qty: 4 }),
            line({ price: 0.23, qty: 2 }),
        ],
        { type: 'amount', value: 78.55 }
    );

    assert.equal(t.total, 0.06);
    assert.equal(t.orderDiscount, 78.55);
});

test('a discount bigger than the bill reports what actually came off', () => {
    const t = totalsFor([line({ price: 5 })], { type: 'amount', value: 500 });

    assert.equal(t.total, 0);
    // GBP 5 came off, not the GBP 500 the cashier typed.
    assert.equal(t.orderDiscount, 5);
    assert.equal(t.discountTotal, 5);
    assert.equal(
        toMinor(t.subtotal) - toMinor(t.discountTotal) + toMinor(t.taxTotal),
        toMinor(t.total)
    );
});

test('the shares always add up to what came off the bill', () => {
    // Capacities that do not divide evenly, including lines with no room.
    const cases = [
        [[260, 260, 0], 333],
        [[2526, 16260, 2196, 490], 6],
        [[2463, 3288, 2064, 46], 7855],
        [[1, 1, 500], 1],
        [[0, 0, 0], 100],
        [[100, 200, 300], 1000],
    ];
    for (const [capacities, amount] of cases) {
        const shares = allocateCartDiscountMinor(capacities, amount);
        const capacityTotal = capacities.reduce((a, b) => a + b, 0);
        const given = shares.reduce((a, b) => a + b, 0);
        assert.equal(given, Math.min(amount, capacityTotal), String(capacities) + ' / ' + amount);
        shares.forEach((share, i) => {
            assert.ok(share >= 0 && share <= capacities[i], 'line ' + i + ' took more than it had');
        });
    }
});

// ── Member pricing ───────────────────────────────────────────────────────
//
// The till has to quote what the server will charge. Before this, attaching a
// member left the Pay button on the walk-in price and the sale was rejected
// after the reader had taken the money.

test('attaching a member charges the product member price', () => {
    const lines = [line({ price: 34.99, qty: 3, eligible: true, memberPrice: 31.99 })];

    assert.equal(totalsFor(lines).total, 104.97);

    const t = totalsFor(lines, { type: 'none', value: '' }, member());
    assert.equal(t.total, 95.97);
    assert.equal(t.taxTotal, 15.99);
    assert.equal(t.discountTotal, 9);
});

test('a member with no product member price takes the bigger percentage', () => {
    const lines = [line({ price: 34.99, eligible: true, memberPercent: 5 })];

    // The plan's 10% beats the product's 5%.
    const t = totalsFor(lines, { type: 'none', value: '' }, member({ planPercent: 10 }));
    assert.equal(t.total, 31.49);
    assert.equal(t.discountTotal, 3.5);

    // The product's 5% stands when the plan offers nothing.
    const noPlan = totalsFor(lines, { type: 'none', value: '' }, member());
    assert.equal(noPlan.total, 33.24);
});

test('a member percentage that lands on a half penny rounds up', () => {
    // 2.65 less 10% is 2.385, held as 2.38499…. PosMoney::toMinor nudges it
    // the same way, so both sides charge 239p. Same figures as
    // tests/Feature/PosCartPenniesTest.php.
    for (const [price, percent, charged] of [[2.65, 10, 2.39], [1.5, 5, 1.43], [2.01, 50, 1.01]]) {
        const t = totalsFor(
            [line({ price, eligible: true })],
            { type: 'none', value: '' },
            member({ planPercent: percent })
        );
        assert.equal(t.total, charged, `${price} at ${percent}%`);
    }
});

test('a product that is not eligible charges a member the shelf price', () => {
    const t = totalsFor(
        [line({ price: 34.99, eligible: false, memberPrice: 19.99 })],
        { type: 'none', value: '' },
        member({ planPercent: 20 })
    );
    assert.equal(t.total, 34.99);
    assert.equal(t.discountTotal, 0);
});

test('a cashier discount comes off what is left after the member price', () => {
    // 34.99 shelf, 31.99 to a member, then 20% off the 31.99 = 6.40.
    const money = lineMoneyMinor(
        line({
            price: 34.99,
            eligible: true,
            memberPrice: 31.99,
            discount: { type: 'percent', value: 20 },
        }),
        { active: true, planDiscountPercent: 0 }
    );
    assert.equal(money.memberSavingMinor, 300);
    assert.equal(money.cashierDiscountMinor, 640);
    assert.equal(money.lineDiscountMinor, 940);
    assert.equal(money.afterLineMinor, 2559);
});

// ── Quantity zero ────────────────────────────────────────────────────────

test('a line with no quantity on it is not part of the sale', () => {
    const t = totalsFor([line({ price: 34.99, qty: 0 }), line({ price: 2.6, qty: 2 })]);
    assert.equal(t.total, 5.2);
});

// ── What the cart line prints ────────────────────────────────────────────
//
// CartLine.jsx derives its row from lineMoneyMinor, the same function the
// totals do, and branches on the line's own tax flag. It used to multiply the
// VAT back onto a price that already had it, printing GBP 125.96 against a
// correct GBP 104.97 total.

/** The two figures CartLine renders, by the rule CartLine follows. */
function rowMoney(cartLine, showTax, memberPricing = null) {
    const money = lineMoneyMinor(cartLine, memberPricing);
    const after = money.afterLineMinor;
    const tax = money.includesTax
        ? taxFromGrossMinor(after, money.taxRate)
        : taxOnNetMinor(after, money.taxRate);
    if (showTax) {
        return { unit: toMajor(money.chargedUnitMinor), lineTotal: toMajor(after) };
    }
    return {
        unit: toMajor(money.includesTax
            ? money.chargedUnitMinor
            : money.chargedUnitMinor + taxOnNetMinor(money.chargedUnitMinor, money.taxRate)),
        lineTotal: toMajor(money.includesTax ? after : after + tax),
    };
}

test('an inclusive line prints the shelf price in inclusive display mode', () => {
    const cartLine = line({ price: 34.99, qty: 3 });
    const row = rowMoney(cartLine, false);

    assert.equal(row.unit, 34.99);
    assert.equal(row.lineTotal, 104.97);
    // And it agrees with the total sitting underneath it.
    assert.equal(row.lineTotal, totalsFor([cartLine]).total);
});

test('an exclusive line prints its gross in inclusive display mode', () => {
    const cartLine = line({ price: 10, qty: 3, includesTax: false });
    const row = rowMoney(cartLine, false);

    assert.equal(row.unit, 12);
    assert.equal(row.lineTotal, 36);
    assert.equal(row.lineTotal, totalsFor([cartLine]).total);
});

test('show-tax mode prints each line in its own money', () => {
    assert.deepEqual(rowMoney(line({ price: 34.99, qty: 3 }), true), { unit: 34.99, lineTotal: 104.97 });
    assert.deepEqual(
        rowMoney(line({ price: 10, qty: 3, includesTax: false }), true),
        { unit: 10, lineTotal: 30 }
    );
});

test('a member sees the member price on the line', () => {
    const cartLine = line({ price: 34.99, qty: 3, eligible: true, memberPrice: 31.99 });
    const row = rowMoney(cartLine, false, { active: true, planDiscountPercent: 0 });

    assert.equal(row.unit, 31.99);
    assert.equal(row.lineTotal, 95.97);
    assert.equal(row.lineTotal, totalsFor([cartLine], { type: 'none', value: '' }, member()).total);
});
