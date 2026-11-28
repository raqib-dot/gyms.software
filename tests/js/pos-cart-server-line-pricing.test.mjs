// @ts-check
//
// A member has to be quoted the member price even when the till's catalogue
// has never heard of the product.
//
// `catalog.productsById` is a FILTERED mirror of the product table —
// Product::forPos() capped at 2,000 rows — while the server prices from the
// table itself with no filter at all. So the builders that looked the member
// price up in the catalogue quoted the walk-in price for any product hidden
// from the tills since it was sold, or sitting past the row cap: GBP 104.97 on
// the screen against GBP 95.97 in the row, with the 9.00 gap booked as change
// handed back.
//
// Two fixes are pinned here. The recalled bill and the re-order now carry the
// member-pricing facts on the line, because the server building those payloads
// already has the product row; and the reload path refreshes its facts off the
// catalogue like every other builder instead of trusting a blob that is only as
// fresh as the moment it was written.

import test from 'node:test';
import assert from 'node:assert/strict';
import { produce } from 'immer';

import {
    createCartSlice,
    selectCartTotals,
} from '../../resources/js/pos-register/store/slices/cart.slice.js';

/** Iron Paradise's Whey Isolate: GBP 34.99 on the shelf, GBP 31.99 to a member. */
const WHEY_CATALOGUE_ROW = {
    id: 7,
    name: 'Whey Isolate',
    sku: 'WHEY-1',
    unit_price: 34.99,
    tax_rate_percent: 20,
    price_includes_tax: true,
    eligible_for_member_discount: true,
    member_price: 31.99,
    member_discount_percentage: 0,
};

/** The member, as the customer payload spells their entitlement. */
const MEMBER = {
    id: 42,
    name: 'Marcus Thorne',
    phone: null,
    email: null,
    member_pricing: { active: true, plan_discount_percentage: 0 },
};

/**
 * One line of a recalled bill / past sale / re-order, as the server publishes
 * it now: the money it was rung at PLUS what it costs a member.
 */
const SERVER_LINE = {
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
    eligible_for_member_discount: true,
    member_price: 31.99,
    member_discount_percentage: null,
};

/** The same line as an older server sent it: no member-pricing keys at all. */
const SERVER_LINE_WITHOUT_FACTS = (() => {
    const {
        eligible_for_member_discount: _a,
        member_price: _b,
        member_discount_percentage: _c,
        ...rest
    } = SERVER_LINE;
    return rest;
})();

/** The cart blob persistCart wrote, without the member fields on the line. */
const PERSISTED_LINE_WITHOUT_FACTS = {
    localLineId: 'l1',
    productId: 7,
    catalogItemId: null,
    catalogVariantId: null,
    productName: 'Whey Isolate',
    sku: 'WHEY-1',
    unitPrice: 34.99,
    taxRatePercent: 20,
    priceIncludesTax: true,
    quantity: 3,
    lineDiscount: null,
    note: '',
    requiresSerial: false,
    serialNumbers: [],
    serialNumbersText: '',
    addedAt: 0,
};

/**
 * The real cart slice on a minimal store. `catalogue` is what
 * catalog.slice.applySnapshot left behind — pass `{}` for the till that has
 * never seen this product.
 */
function makeStore(catalogue) {
    let state = null;
    const get = () => state;
    const set = (updater) => {
        state = typeof updater === 'function'
            ? produce(state, updater)
            : { ...state, ...updater };
    };

    state = {
        cart: createCartSlice(set, get, null),
        catalog: { productsById: catalogue },
        ui: { toast: () => {} },
        offline: { syncClient: null, applyRuntimeState: () => {} },
    };

    return { get };
}

/** What the Pay button would show for this cart. */
function quote(cart) {
    return selectCartTotals({
        cart: {
            lines: cart.lines,
            discount: cart.discount,
            customerSummary: cart.customerSummary,
        },
    });
}

// ── The facts travel with the line ───────────────────────────────────────

/** The three builders that are handed lines the SERVER built. */
const SERVER_BUILDERS = {
    'Re-order from the Order Hub': (cart, line) => {
        cart.cloneFromSale({ id: 1, items: [line] });
    },
    'Re-order from the customer card': (cart, line) => {
        cart.replaceFromReorder({ source_sale_id: 1, items: [line] });
    },
    'a recalled held bill': (cart, line) => {
        cart.loadHeldSale({ sale_id: 1, customer: MEMBER, items: [line] });
    },
};

test('a member is quoted the member price even when the catalogue has no such product', () => {
    for (const [name, build] of Object.entries(SERVER_BUILDERS)) {
        // An EMPTY catalogue: show_on_pos is off, or the product sits past the
        // snapshot's 2,000-row cap. The old lookup had nothing to find.
        const store = makeStore({});
        store.get().cart.setCustomer(MEMBER);
        build(store.get().cart, SERVER_LINE);

        const line = store.get().cart.lines[0];
        assert.equal(line.eligibleForMemberDiscount, true, `${name} took the eligibility off the line`);
        assert.equal(line.memberPrice, 31.99, `${name} took the member price off the line`);

        const totals = quote(store.get().cart);
        assert.equal(totals.total, 95.97, `${name} quotes the member the figure the server will ring`);
        assert.equal(totals.discountTotal, 9.00, `${name} shows the member what they saved`);
    }
});

test('a walk-in is still quoted the shelf price on a server-built line', () => {
    for (const [name, build] of Object.entries(SERVER_BUILDERS)) {
        const store = makeStore({});
        build(store.get().cart, SERVER_LINE);
        // loadHeldSale attaches the bill's own customer, so clear it to get a
        // walk-in on every builder alike.
        store.get().cart.setCustomer(null);

        const totals = quote(store.get().cart);
        assert.equal(totals.total, 104.97, `${name} quotes a walk-in the shelf price`);
        assert.equal(totals.discountTotal, 0, `${name} takes nothing off a walk-in`);
    }
});

test('the catalogue is still the fallback when the line says nothing', () => {
    // An older server, or a payload that predates this. The lookup has to keep
    // working, or the fix would be a regression on every ordinary product.
    for (const [name, build] of Object.entries(SERVER_BUILDERS)) {
        const store = makeStore({ 7: WHEY_CATALOGUE_ROW });
        store.get().cart.setCustomer(MEMBER);
        build(store.get().cart, SERVER_LINE_WITHOUT_FACTS);

        assert.equal(quote(store.get().cart).total, 95.97, `${name} falls back to the catalogue`);
    }
});

test('a server line that says there is no member pricing is believed over the catalogue', () => {
    // The server has the product row; the catalogue is a copy that can be
    // stale. When the two disagree, the one the sale will be priced from wins —
    // otherwise the till quotes a saving the server will not give.
    const store = makeStore({ 7: WHEY_CATALOGUE_ROW });
    store.get().cart.setCustomer(MEMBER);
    store.get().cart.cloneFromSale({
        id: 1,
        items: [{ ...SERVER_LINE, eligible_for_member_discount: false, member_price: null }],
    });

    const line = store.get().cart.lines[0];
    assert.equal(line.eligibleForMemberDiscount, false);
    assert.equal(line.memberPrice, null);
    assert.equal(quote(store.get().cart).total, 104.97);
});

// ── and the reload path refreshes them ───────────────────────────────────

test('a cart restored after a reload re-reads the member price from the catalogue', () => {
    // The blob was written by a build that did not carry these fields — the
    // deploy window — or before the owner set the member price. The member is
    // still attached, so the till must not go back to quoting the walk-in
    // price while the server rings 95.97.
    const store = makeStore({ 7: WHEY_CATALOGUE_ROW });
    store.get().cart.hydrateFromPersisted({
        lines: [PERSISTED_LINE_WITHOUT_FACTS],
        customerId: MEMBER.id,
        customerSummary: {
            id: MEMBER.id,
            name: MEMBER.name,
            member_pricing: { active: true, plan_discount_percentage: 0 },
        },
    });

    const line = store.get().cart.lines[0];
    assert.equal(line.eligibleForMemberDiscount, true, 'the restored line picked the eligibility back up');
    assert.equal(line.memberPrice, 31.99, 'the restored line picked the member price back up');
    assert.equal(quote(store.get().cart).total, 95.97);
});

test('a restored line keeps its own facts when the catalogue has no such product', () => {
    // Nothing to refresh from — hidden product, or past the row cap. What the
    // blob recorded is a better answer than none, so it stays.
    const store = makeStore({});
    store.get().cart.hydrateFromPersisted({
        lines: [{
            ...PERSISTED_LINE_WITHOUT_FACTS,
            eligibleForMemberDiscount: true,
            memberPrice: 31.99,
            memberDiscountPercentage: 0,
        }],
        customerId: MEMBER.id,
        customerSummary: {
            id: MEMBER.id,
            name: MEMBER.name,
            member_pricing: { active: true, plan_discount_percentage: 0 },
        },
    });

    assert.equal(store.get().cart.lines[0].memberPrice, 31.99);
    assert.equal(quote(store.get().cart).total, 95.97);
});

test('a restored line takes the catalogue price over a stale one on the blob', () => {
    // The owner changed the member price while the cart sat in IndexedDB. The
    // catalogue is what the server prices from today, so it wins.
    const store = makeStore({ 7: { ...WHEY_CATALOGUE_ROW, member_price: 29.99 } });
    store.get().cart.hydrateFromPersisted({
        lines: [{
            ...PERSISTED_LINE_WITHOUT_FACTS,
            eligibleForMemberDiscount: true,
            memberPrice: 31.99,
            memberDiscountPercentage: 0,
        }],
        customerId: MEMBER.id,
        customerSummary: {
            id: MEMBER.id,
            name: MEMBER.name,
            member_pricing: { active: true, plan_discount_percentage: 0 },
        },
    });

    assert.equal(store.get().cart.lines[0].memberPrice, 29.99);
    assert.equal(quote(store.get().cart).total, 89.97);
});
