// @ts-check
//
// Every way a line gets into the cart has to put the SAME line in the cart.
//
// Iron Paradise sells Whey Isolate at GBP 34.99 tax-inclusive, and a member
// pays GBP 31.99. Three tubs are GBP 95.97 for that member — whether the
// cashier tapped the tile, hit "Re-order" in the Order Hub, recalled a held
// bill, or the browser reloaded mid-sale. The Re-order button used to build
// its lines without the member-pricing fields, so it quoted GBP 104.97 while
// the server rang GBP 95.97 and the till took the wrong money.
//
// So this file walks all five builders through the real slice and asserts the
// line shape is identical, then prices each resulting cart. A builder added
// later that forgets a field fails here rather than at somebody's counter.

import test from 'node:test';
import assert from 'node:assert/strict';
import { produce } from 'immer';

import {
    CART_LINE_FIELDS,
    createCartSlice,
    selectCartTotals,
} from '../../resources/js/pos-register/store/slices/cart.slice.js';

/** The catalogue row the snapshot writes, for the one product this file sells. */
const WHEY = {
    id: 7,
    name: 'Whey Isolate',
    sku: 'WHEY-1',
    unit_price: 34.99,
    tax_rate_percent: 20,
    price_includes_tax: true,
    eligible_for_member_discount: true,
    member_price: 31.99,
    member_discount_percentage: 0,
    catalog_item_id: null,
    catalog_variant_id: null,
};

/** The member, as the customer payload spells their entitlement. */
const MEMBER = {
    id: 42,
    name: 'Marcus Thorne',
    phone: null,
    email: null,
    member_pricing: { active: true, plan_discount_percentage: 0 },
};

/** One line of a past sale / held bill, as the server publishes it. */
const SOLD_LINE = {
    product_id: 7,
    catalog_item_id: null,
    catalog_variant_id: null,
    product_name: 'Whey Isolate',
    name: 'Whey Isolate',
    sku: 'WHEY-1',
    unit_price: 34.99,
    tax_rate_percent: 20,
    price_includes_tax: true,
    quantity: 3,
};

/**
 * The real cart slice on a minimal store: immer's produce for `set`, the
 * catalogue the till would have loaded, and the sync client switched off so
 * nothing tries to reach the network.
 */
function makeStore() {
    let state = null;
    const get = () => state;
    const set = (updater) => {
        state = typeof updater === 'function'
            ? produce(state, updater)
            : { ...state, ...updater };
    };

    state = {
        cart: createCartSlice(set, get, null),
        catalog: { productsById: { 7: WHEY } },
        ui: { toast: () => {} },
        offline: { syncClient: null, applyRuntimeState: () => {} },
    };

    return { get, set };
}

/** Run one builder and hand back the cart it left behind. */
function cartFrom(build, { member = true } = {}) {
    const store = makeStore();
    if (member) store.get().cart.setCustomer(MEMBER);
    build(store.get().cart);
    return store.get().cart;
}

const BUILDERS = {
    addProduct: (cart) => {
        cart.addProduct(WHEY);
        cart.addProduct(WHEY);
        cart.addProduct(WHEY);
    },
    cloneFromSale: (cart) => {
        cart.cloneFromSale({ id: 1, items: [SOLD_LINE] });
    },
    replaceFromReorder: (cart) => {
        cart.replaceFromReorder({ source_sale_id: 1, items: [SOLD_LINE] });
    },
    loadHeldSale: (cart) => {
        cart.loadHeldSale({ sale_id: 1, customer: MEMBER, items: [SOLD_LINE] });
    },
    hydrateFromPersisted: (cart) => {
        // What persistCart wrote before the page reloaded.
        cart.hydrateFromPersisted({
            lines: [{
                localLineId: 'l1',
                productId: 7,
                catalogItemId: null,
                catalogVariantId: null,
                productName: 'Whey Isolate',
                sku: 'WHEY-1',
                unitPrice: 34.99,
                taxRatePercent: 20,
                priceIncludesTax: true,
                eligibleForMemberDiscount: true,
                memberPrice: 31.99,
                memberDiscountPercentage: 0,
                quantity: 3,
                lineDiscount: null,
                note: '',
                requiresSerial: false,
                serialNumbers: [],
                serialNumbersText: '',
                addedAt: 0,
            }],
        });
    },
};

// ── Every builder puts the same shape in the cart ─────────────────────────

test('every cart-line builder produces the same field list', () => {
    assert.ok(CART_LINE_FIELDS.includes('eligibleForMemberDiscount'));
    assert.ok(CART_LINE_FIELDS.includes('memberPrice'));
    assert.ok(CART_LINE_FIELDS.includes('memberDiscountPercentage'));

    for (const [name, build] of Object.entries(BUILDERS)) {
        const cart = cartFrom(build);
        assert.equal(cart.lines.length, 1, `${name} put one line in the cart`);
        assert.deepEqual(
            Object.keys(cart.lines[0]).sort(),
            [...CART_LINE_FIELDS],
            `${name} builds a line with the same fields as every other builder`,
        );
    }
});

test('every cart-line builder carries the member price onto the line', () => {
    for (const [name, build] of Object.entries(BUILDERS)) {
        const line = cartFrom(build).lines[0];
        assert.equal(line.eligibleForMemberDiscount, true, `${name} kept the eligibility flag`);
        assert.equal(line.memberPrice, 31.99, `${name} kept the member price`);
        assert.equal(line.unitPrice, 34.99, `${name} kept the shelf price`);
        assert.equal(line.quantity, 3, `${name} kept the quantity`);
        assert.equal(line.priceIncludesTax, true, `${name} kept the tax-inclusive flag`);
    }
});

// ── and therefore quotes the same money ──────────────────────────────────

test('three tubs cost a member GBP 95.97 however the basket was built', () => {
    for (const [name, build] of Object.entries(BUILDERS)) {
        const cart = cartFrom(build);
        const totals = selectCartTotals({
            cart: { lines: cart.lines, discount: cart.discount, customerSummary: cart.customerSummary },
        });
        assert.equal(totals.total, 95.97, `${name} quotes the member price`);
        assert.equal(totals.taxTotal, 15.99, `${name} works the VAT out of the member price`);
        assert.equal(totals.discountTotal, 9.00, `${name} shows the member what they saved`);
    }
});

test('three tubs cost a walk-in GBP 104.97 however the basket was built', () => {
    for (const [name, build] of Object.entries(BUILDERS)) {
        const cart = cartFrom(build, { member: false });
        const totals = selectCartTotals({
            cart: { lines: cart.lines, discount: cart.discount, customerSummary: null },
        });
        assert.equal(totals.total, 104.97, `${name} quotes the shelf price`);
        assert.equal(totals.taxTotal, 17.49, `${name} works the VAT out of the shelf price`);
    }
});

// ── a line with no catalogue row behind it is still a whole line ──────────

test('a product with no member pricing still builds every field', () => {
    const plain = { ...WHEY, eligible_for_member_discount: false, member_price: null };
    const store = makeStore();
    store.get().cart.addProduct(plain);
    const line = store.get().cart.lines[0];

    assert.deepEqual(Object.keys(line).sort(), [...CART_LINE_FIELDS]);
    assert.equal(line.eligibleForMemberDiscount, false);
    assert.equal(line.memberPrice, null);
    assert.equal(line.memberDiscountPercentage, 0);
});
