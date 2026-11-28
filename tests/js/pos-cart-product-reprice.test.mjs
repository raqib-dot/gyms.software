// @ts-check
//
// A product line has to follow the product's price.
//
// The server rings every product line at the product's own price and tax, and
// refuses the sale when the till's total is different. By then the card has
// been charged. A line used to keep the price it was built with: a shake added
// at 2.00 stayed at 2.00 after the owner moved it to 2.50, and so did a parked
// bill, a cart restored after a reload and a re-ordered past sale.

import test from 'node:test';
import assert from 'node:assert/strict';
import { produce } from 'immer';

import {
    createCartSlice,
    selectCartTotals,
} from '../../resources/js/pos-register/store/slices/cart.slice.js';
import { createCatalogSlice } from '../../resources/js/pos-register/store/slices/catalog.slice.js';

/** One product as the catalogue snapshot sends it (PosSyncService::productRow). */
function shake(overrides = {}) {
    return {
        id: 7,
        name: 'Protein shake',
        sku: 'SHAKE-1',
        price: 2,
        unit_price: 2,
        tax_rate: 0,
        tax_rate_percent: 0,
        price_includes_tax: true,
        eligible_for_member_discount: false,
        member_price: null,
        member_discount_percentage: null,
        display_order: 1,
        ...overrides,
    };
}

function snapshot(product) {
    return { products: product ? [product] : [], categories: [], membership_plans: [] };
}

/** The shake as a held bill or a past sale carries it: the price it was rung at. */
const SOLD_SHAKE = {
    id: 1,
    product_id: 7,
    membership_plan_id: null,
    product_name: 'Protein shake',
    name: 'Protein shake',
    sku: 'SHAKE-1',
    quantity: 1,
    unit_price: 2,
    tax_rate_percent: 0,
    price_includes_tax: true,
    eligible_for_member_discount: false,
    member_price: null,
    member_discount_percentage: null,
};

const MEMBER = {
    id: 42,
    name: 'Marcus Thorne',
    phone: null,
    email: null,
    member_pricing: { active: true, plan_discount_percentage: 0 },
};

/** The real cart and catalogue slices on a minimal store. */
function makeStore() {
    let state = null;
    const toasts = [];
    const get = () => state;
    const set = (updater) => {
        state = typeof updater === 'function'
            ? produce(state, updater)
            : { ...state, ...updater };
    };

    state = {
        cart: createCartSlice(set, get, null),
        catalog: createCatalogSlice(set, get, null),
        ui: { toast: (tone, message) => toasts.push({ tone, message }) },
        offline: { syncClient: null, applyRuntimeState: () => {} },
    };

    return { get, toasts };
}

test('a line on an open sale moves to the new price when the catalogue refreshes', () => {
    const { get, toasts } = makeStore();
    get().catalog.applySnapshot(snapshot(shake()));
    get().cart.addProduct(get().catalog.productsById['7']);
    assert.equal(selectCartTotals(get()).total, 2);

    get().catalog.applySnapshot(snapshot(shake({ price: 2.5, unit_price: 2.5 })));

    assert.equal(get().cart.lines[0].unitPrice, 2.5);
    assert.equal(selectCartTotals(get()).total, 2.5);
    assert.match(toasts.at(-1).message, /price of Protein shake has changed/);

    // A second tap adds to the same line at the new price.
    get().cart.addProduct(get().catalog.productsById['7']);
    assert.equal(selectCartTotals(get()).total, 5);
});

test('a line follows a tax change too', () => {
    const { get } = makeStore();
    get().catalog.applySnapshot(snapshot(shake()));
    get().cart.addProduct(get().catalog.productsById['7']);

    get().catalog.applySnapshot(snapshot(shake({
        tax_rate: 20,
        tax_rate_percent: 20,
        price_includes_tax: false,
    })));

    const [line] = get().cart.lines;
    assert.equal(line.taxRatePercent, 20);
    assert.equal(line.priceIncludesTax, false);
    assert.equal(selectCartTotals(get()).total, 2.4);
});

test('an unchanged catalogue says nothing', () => {
    const { get, toasts } = makeStore();
    get().catalog.applySnapshot(snapshot(shake()));
    get().cart.addProduct(get().catalog.productsById['7']);
    get().catalog.applySnapshot(snapshot(shake()));

    assert.equal(get().cart.lines[0].unitPrice, 2);
    assert.equal(toasts.length, 0);
});

test('a catalogue painted from the cache does not re-price the sale', () => {
    const { get } = makeStore();
    get().catalog.applySnapshot(snapshot(shake({ price: 2.5, unit_price: 2.5 })));
    get().cart.addProduct(get().catalog.productsById['7']);

    get().catalog.applySnapshot(snapshot(shake()), { fromCache: true });

    assert.equal(get().cart.lines[0].unitPrice, 2.5);
});

test('a line keeps its price when the catalogue no longer has the product', () => {
    // Hidden from the tills, or past the snapshot's row cap. There is nothing
    // to read a newer price from.
    const { get } = makeStore();
    get().catalog.applySnapshot(snapshot(shake()));
    get().cart.addProduct(get().catalog.productsById['7']);

    get().catalog.applySnapshot(snapshot(null));

    assert.equal(get().cart.lines[0].unitPrice, 2);
});

test('a parked bill comes back at the price the server will charge', () => {
    const { get, toasts } = makeStore();
    get().catalog.applySnapshot(snapshot(shake({ price: 2.5, unit_price: 2.5 })));

    get().cart.loadHeldSale({ sale_id: 90, source_type: 'pos', items: [SOLD_SHAKE] });

    assert.equal(get().cart.lines[0].unitPrice, 2.5);
    assert.equal(selectCartTotals(get()).total, 2.5);
    assert.match(toasts.at(-1).message, /price of Protein shake has changed/);
});

test('a parked bill still takes what a member pays from the bill itself', () => {
    // The server read the member price off the product row when it built the
    // bill. The till's catalogue can be a few seconds behind that.
    const { get } = makeStore();
    get().catalog.applySnapshot(snapshot(shake({ price: 2.5, unit_price: 2.5 })));

    get().cart.loadHeldSale({
        sale_id: 90,
        source_type: 'pos',
        customer: MEMBER,
        items: [{ ...SOLD_SHAKE, eligible_for_member_discount: true, member_price: 2.25 }],
    });

    const [line] = get().cart.lines;
    assert.equal(line.unitPrice, 2.5);
    assert.equal(line.memberPrice, 2.25);
    assert.equal(selectCartTotals(get()).total, 2.25);
});

test('an order placed at the kiosk keeps the price the member agreed', () => {
    const { get } = makeStore();
    get().catalog.applySnapshot(snapshot(shake({ price: 2.5, unit_price: 2.5 })));

    get().cart.loadHeldSale({ sale_id: 91, source_type: 'kiosk', items: [SOLD_SHAKE] });
    assert.equal(get().cart.lines[0].unitPrice, 2);

    get().catalog.applySnapshot(snapshot(shake({ price: 3, unit_price: 3 })));
    assert.equal(get().cart.lines[0].unitPrice, 2);
});

/** The cart blob persistCart wrote while the shake was 2.00. */
const PERSISTED_CART = {
    lines: [{
        localLineId: 'l1',
        productId: 7,
        productName: 'Protein shake',
        sku: 'SHAKE-1',
        unitPrice: 2,
        taxRatePercent: 0,
        priceIncludesTax: true,
        quantity: 1,
        addedAt: 0,
    }],
};

test('a cart restored after a reload moves to the new price', () => {
    const { get } = makeStore();
    get().catalog.applySnapshot(snapshot(shake({ price: 2.5, unit_price: 2.5 })));

    get().cart.hydrateFromPersisted(PERSISTED_CART);

    assert.equal(get().cart.lines[0].unitPrice, 2.5);
});

test('a cart restored before the fresh catalogue lands is re-priced when it does', () => {
    const { get } = makeStore();
    get().catalog.applySnapshot(snapshot(shake()), { fromCache: true });
    get().cart.hydrateFromPersisted(PERSISTED_CART);
    assert.equal(get().cart.lines[0].unitPrice, 2);

    get().catalog.applySnapshot(snapshot(shake({ price: 2.5, unit_price: 2.5 })));

    assert.equal(get().cart.lines[0].unitPrice, 2.5);
});

test('a re-ordered past sale comes back at the price today', () => {
    const { get } = makeStore();
    get().catalog.applySnapshot(snapshot(shake({ price: 2.5, unit_price: 2.5 })));

    get().cart.cloneFromSale({ id: 12, items: [SOLD_SHAKE] });

    assert.equal(get().cart.lines[0].unitPrice, 2.5);
    assert.equal(selectCartTotals(get()).total, 2.5);
});
