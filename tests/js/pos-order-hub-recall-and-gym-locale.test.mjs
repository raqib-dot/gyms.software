// @ts-check
//
// Three till bugs that all came from the till not using what the server told
// it.
//
// 1. Recalling a held bill or a kiosk order from the Order Hub rebuilt each
//    line from a hand-picked list of fields. It left out price_includes_tax,
//    the membership plan and the member, so a GBP 10.00 tax-inclusive shelf
//    item came back as GBP 12.00. The card was charged 12.00 and the server,
//    pricing the same basket at 10.00, refused the sale: money taken, no sale.
//
// 2. Every price showed in pounds whatever the gym traded in.
//
// 3. The Z-report opened on the UTC date, not the gym's date.

import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { produce } from 'immer';

import {
    createCartSlice,
    selectCartTotals,
} from '../../resources/js/pos-register/store/slices/cart.slice.js';
import {
    createOrderHubSlice,
    heldBillItems,
    heldDiscountNotice,
    heldSaleFromDetail,
    holdNeedsMember,
} from '../../resources/js/pos-register/store/slices/orderHub.slice.js';
import { createBootstrapSlice } from '../../resources/js/pos-register/store/slices/bootstrap.slice.js';
import { createCatalogSlice } from '../../resources/js/pos-register/store/slices/catalog.slice.js';
import {
    breakdownChange,
    cashDenominations,
    currencySymbol,
    formatMoney,
    formatMoneyShort,
    setTillCurrency,
    tillCurrencyCode,
} from '../../resources/js/pos-register/util/money.js';
import { todayInTimeZone } from '../../resources/js/pos-register/util/time.js';

/** A kiosk order waiting at the counter, as GET /orders/{sale} sends it. */
const KIOSK_ORDER = {
    id: 812,
    status: 'held',
    source_type: 'kiosk',
    payment_status: 'unpaid',
    receipt_number: '0042',
    external_order_reference: '0042',
    note: null,
    customer: {
        id: 42,
        name: 'Marcus Thorne',
        phone: null,
        email: 'marcus@example.test',
        member_pricing: { active: true, plan_discount_percentage: 0 },
    },
    items: [
        {
            id: 1,
            product_id: 7,
            membership_plan_id: null,
            product_name: 'Shaker bottle',
            name: 'Shaker bottle',
            sku: 'SHAKE-1',
            quantity: 1,
            unit_price: 10,
            tax_rate_percent: 20,
            price_includes_tax: true,
            tax_amount: 1.67,
            discount_amount: 0,
            line_total: 10,
            catalog_item_id: null,
            catalog_variant_id: null,
            eligible_for_member_discount: false,
            member_price: null,
            member_discount_percentage: null,
        },
        {
            id: 2,
            product_id: null,
            membership_plan_id: 5,
            product_name: 'Monthly membership',
            name: 'Monthly membership',
            sku: null,
            quantity: 1,
            unit_price: 30,
            tax_rate_percent: 0,
            price_includes_tax: false,
            tax_amount: 0,
            discount_amount: 0,
            line_total: 30,
            catalog_item_id: null,
            catalog_variant_id: null,
            eligible_for_member_discount: false,
            member_price: null,
            member_discount_percentage: null,
        },
    ],
};

/** The real cart, order hub, bootstrap and catalogue slices on a small store. */
function makeStore({ registerId = 3, timezone = '', catalog = null } = {}) {
    let state = null;
    const get = () => state;
    const set = (updater) => {
        state = typeof updater === 'function'
            ? produce(state, updater)
            : { ...state, ...updater };
    };

    const toasts = [];
    state = {
        bootstrap: { ...createBootstrapSlice(set, get, null), config: { registerId, timezone } },
        cart: createCartSlice(set, get, null),
        orderHub: createOrderHubSlice(set, get, null),
        catalog: catalog ?? { productsById: {}, snapshot: null },
        checkout: { openForMethod: () => {} },
        ui: { openModals: [], toast: (tone, message) => toasts.push({ tone, message }) },
        offline: { syncClient: null, applyRuntimeState: () => {} },
    };

    return { get, toasts };
}

/** Answer every GET with this body, and remember the URLs asked for. */
function stubFetch(body) {
    const urls = [];
    globalThis.fetch = async (url) => {
        urls.push(String(url));
        return {
            ok: true,
            status: 200,
            headers: { get: () => 'application/json' },
            json: async () => body,
        };
    };
    return urls;
}

// ── Recall ──────────────────────────────────────────────────────────────

test('a recalled kiosk order is quoted at the price the server will charge', async () => {
    stubFetch({ sale: KIOSK_ORDER });
    const { get } = makeStore();

    await get().orderHub.recall(812);

    const totals = selectCartTotals(get());
    // 10.00 with the tax inside it, plus the 30.00 membership. The old rebuild
    // put 20% on top of the shaker and quoted 42.00.
    assert.equal(totals.total, 40);
});

test('the member on a recalled order comes back with their member pricing', async () => {
    stubFetch({ sale: KIOSK_ORDER });
    const { get } = makeStore();

    await get().orderHub.recall(812);

    const cart = get().cart;
    assert.equal(cart.customerId, 42);
    assert.equal(cart.customerSummary?.name, 'Marcus Thorne');
    assert.equal(cart.customerSummary?.member_pricing.active, true);
});

test('a recalled membership line still sells its plan', async () => {
    stubFetch({ sale: KIOSK_ORDER });
    const { get } = makeStore();

    await get().orderHub.recall(812);

    const membership = get().cart.lines.find((line) => line.productName === 'Monthly membership');
    assert.equal(membership?.membershipPlanId, 5);
    const shaker = get().cart.lines.find((line) => line.productName === 'Shaker bottle');
    assert.equal(shaker?.priceIncludesTax, true);
});

test('the held-bill shape keeps the member-pricing facts the server put on each line', () => {
    const held = heldSaleFromDetail({
        ...KIOSK_ORDER,
        items: [{ ...KIOSK_ORDER.items[0], eligible_for_member_discount: true, member_price: 8 }],
    });

    assert.equal(held.items[0].eligible_for_member_discount, true);
    assert.equal(held.items[0].member_price, 8);
    assert.equal(held.items[0].price_includes_tax, true);
    assert.equal(held.customer?.id, 42);
    // Not brought back: only staff with discount rights may send one.
    assert.equal(held.cart_discount_type, 'none');
});

// ── Discounts on a recalled bill ────────────────────────────────────────
//
// A held bill's discounts are not put back on recall. They used to drop off
// with nothing said, so a customer promised money off paid the full price.

/** A bill parked at this till, with the discounts the server says it had. */
const HELD_BILL = {
    ...KIOSK_ORDER,
    id: 905,
    source_type: 'pos',
    receipt_number: null,
    external_order_reference: null,
    held_discounts: [
        { scope: 'cart', type: 'percent', value: 10, name: '' },
        { scope: 'line', type: 'amount', value: 2, name: 'Shaker bottle' },
    ],
};

test('recalling a held bill says which discounts it was held with', async () => {
    stubFetch({ sale: HELD_BILL });
    const { get, toasts } = makeStore();

    await get().orderHub.recall(905);

    // Still not put back...
    assert.equal(get().cart.discount.type, 'none');
    assert.equal(selectCartTotals(get()).total, 40);

    // ...but the cashier is told, in the one toast that shows.
    assert.equal(toasts.length, 1);
    assert.equal(toasts[0].tone, 'warning');
    assert.equal(
        toasts[0].message,
        'Recalled bill #905. This bill was held with 10% off the whole bill and £2.00 off Shaker bottle. '
            + 'Discounts do not come back with a held bill, so add them again if they still apply.',
    );
});

test('a bill held with no discounts is recalled with no warning', async () => {
    stubFetch({ sale: { ...HELD_BILL, held_discounts: [] } });
    const { get, toasts } = makeStore();

    await get().orderHub.recall(905);

    assert.deepEqual(toasts, [{ tone: 'info', message: 'Recalled bill #905.' }]);
    assert.equal(get().cart.heldDiscountNotice, null);
});

test('the note about dropped discounts stays on the cart after the toast is gone', async () => {
    stubFetch({ sale: HELD_BILL });
    const { get } = makeStore();

    await get().orderHub.recall(905);

    // The toast slot holds one toast, and the next one replaces it. The note
    // stays on the cart, above Pay, until the sale is done.
    assert.equal(
        get().cart.heldDiscountNotice,
        'This bill was held with 10% off the whole bill and £2.00 off Shaker bottle. '
            + 'Discounts do not come back with a held bill, so add them again if they still apply.',
    );

    get().cart.dismissHeldDiscountNotice();
    assert.equal(get().cart.heldDiscountNotice, null);

    await get().orderHub.recall(905);
    get().cart.clearCart();
    assert.equal(get().cart.heldDiscountNotice, null, 'a cleared cart keeps no note');

    await get().orderHub.recall(905);
    get().cart.reset();
    assert.equal(get().cart.heldDiscountNotice, null, 'a finished or new sale keeps no note');
});

test('the note survives a reload of the till page', async () => {
    stubFetch({ sale: HELD_BILL });
    const { get } = makeStore();

    await get().orderHub.recall(905);
    const note = get().cart.heldDiscountNotice;

    get().cart.reset();
    get().cart.hydrateFromPersisted({ cartId: 'cart-restored', lines: [], heldDiscountNotice: note });
    assert.equal(get().cart.heldDiscountNotice, note);

    // A blob saved before the note existed restores as no note.
    get().cart.reset();
    get().cart.hydrateFromPersisted({ cartId: 'cart-older', lines: [] });
    assert.equal(get().cart.heldDiscountNotice, null);
});

test('a warning toast has a colour of its own', () => {
    const css = readFileSync(new URL('../../resources/css/pos-register-react.css', import.meta.url), 'utf8');

    // Without a rule the 'warning' toast fell back to the plain dark pill and
    // looked like any other message.
    assert.match(css, /\.pos-react-toast--warning\s*\{[^}]*background:\s*var\(--pos-react-warn\)/);
});

test('a counter order that lost a discount waits for the cashier instead of opening the payment screen', async () => {
    stubFetch({ sale: { ...KIOSK_ORDER, held_discounts: [{ scope: 'cart', type: 'amount', value: 5 }] } });
    const { get, toasts } = makeStore();
    let opened = 0;
    get().checkout.openForMethod = () => { opened += 1; };

    await get().orderHub.recall(812);

    assert.equal(opened, 0);
    assert.equal(toasts[0].tone, 'warning');
    assert.match(toasts[0].message, /£5\.00 off the whole bill\. .*add it again if it still applies\.$/);
});

test('the discount notice names a line with no name as one item, and sums up a long list', () => {
    assert.equal(heldDiscountNotice({}), null);
    assert.equal(heldDiscountNotice({ held_discounts: [{ scope: 'line', type: 'percent', value: 0 }] }), null);

    assert.equal(
        heldDiscountNotice({ held_discounts: [{ scope: 'line', type: 'percent', value: 50, name: '' }] }),
        'This bill was held with 50% off one item. Discounts do not come back with a held bill, so add it again if it still applies.',
    );

    const long = heldDiscountNotice({
        held_discounts: ['A', 'B', 'C', 'D', 'E'].map((name) => ({ scope: 'line', type: 'amount', value: 1, name })),
    });
    assert.equal(
        long,
        'This bill was held with £1.00 off A, £1.00 off B, £1.00 off C and 2 more. '
            + 'Discounts do not come back with a held bill, so add them again if they still apply.',
    );
});

// ── Currency ────────────────────────────────────────────────────────────

test('prices show in the gym currency the till was booted with', () => {
    const { get } = makeStore();
    get().bootstrap.init({ registerId: 3, currency: 'eur' });

    try {
        assert.equal(tillCurrencyCode(), 'EUR');
        assert.equal(formatMoney(12.5), '€12.50');
        assert.equal(formatMoneyShort(5), '€5');
        assert.equal(currencySymbol(), '€');
        assert.deepEqual(breakdownChange(25.4).map((d) => d.label), ['€20', '€5', '20c']);
    } finally {
        setTillCurrency('GBP');
    }
});

test('a catalogue snapshot sets the currency for a till that booted from cache', () => {
    let state = null;
    const get = () => state;
    const set = (updater) => { state = produce(state, updater); };
    state = { catalog: createCatalogSlice(set, get, null), cart: {}, ui: {} };

    try {
        get().catalog.applySnapshot({ currency: 'USD', products: [], categories: [] }, { fromCache: true });

        assert.equal(formatMoney(3), '$3.00');
        // A US drawer has quarters and no 2-dollar coin to count.
        const coins = cashDenominations().map((d) => d.label);
        assert.ok(coins.includes('25¢'));
        assert.ok(!coins.some((label) => label.startsWith('$2 ')));
        assert.deepEqual(breakdownChange(0.3).map((d) => d.label), ['25¢', '5¢']);
    } finally {
        setTillCurrency('GBP');
    }
});

test('pounds stay exactly as they were, and a bad code changes nothing', () => {
    setTillCurrency('GBP');
    setTillCurrency('not-a-currency');

    assert.equal(formatMoney(104.97), '£104.97');
    assert.deepEqual(breakdownChange(25.4).map((d) => d.label), ['£20', '£5', '20p']);
    assert.deepEqual(
        cashDenominations().slice(3, 7).map((d) => d.label),
        ['£5 note', '£2 coin', '£1 coin', '50p'],
    );
});

// ── Z-report date ───────────────────────────────────────────────────────

test('today is the gym day, not the UTC day', () => {
    // 01:30 UTC on the 27th is still the evening of the 26th in New York.
    assert.equal(todayInTimeZone('America/New_York', new Date('2026-09-27T01:30:00Z')), '2026-09-26');
    // 23:30 UTC on 1 July is already 2 July in London (summer time).
    assert.equal(todayInTimeZone('Europe/London', new Date('2026-07-01T23:30:00Z')), '2026-07-02');
});

test('an unknown zone falls back to the device day', () => {
    const now = new Date('2026-09-27T12:00:00Z');
    const pad = (n) => String(n).padStart(2, '0');
    const deviceDay = `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())}`;

    assert.equal(todayInTimeZone('Not/AZone', now), deviceDay);
    assert.equal(todayInTimeZone('', now), deviceDay);
});

test('the Z-report asks for the gym day', async () => {
    const urls = stubFetch({ date: 'x' });
    const { get } = makeStore({ timezone: 'Pacific/Kiritimati' });

    // Noon UTC on the 27th is already 02:00 on the 28th in Kiritimati
    // (UTC+14). A till that went by the UTC day, or by this machine's own
    // day, asks for the 27th. The clock is fixed so that is true whenever the
    // test runs.
    const RealDate = globalThis.Date;
    const fixed = RealDate.parse('2026-09-27T12:00:00Z');
    globalThis.Date = class extends RealDate {
        constructor(...args) {
            if (args.length === 0) super(fixed);
            else super(...args);
        }

        static now() {
            return fixed;
        }
    };

    try {
        await get().orderHub.openZReport();
    } finally {
        globalThis.Date = RealDate;
    }

    assert.equal(get().orderHub.zReportDate, '2026-09-28');
    assert.ok(urls[0].endsWith('/reports/z-report?date=2026-09-28'), urls[0]);
});

// ── Holding a bill at the till ──────────────────────────────────────────

/** A cart line as cart.slice builds it. */
function cartLine(fields) {
    return {
        productId: null,
        membershipPlanId: null,
        productName: 'Item',
        sku: null,
        unitPrice: 0,
        taxRatePercent: 0,
        priceIncludesTax: false,
        quantity: 1,
        lineDiscount: null,
        note: null,
        ...fields,
    };
}

test('a parked bill keeps the plan and the tax flag on each line', () => {
    const items = heldBillItems([
        cartLine({ membershipPlanId: 5, productName: 'Monthly membership', unitPrice: 30 }),
        cartLine({ productName: 'Towel hire', unitPrice: 3, taxRatePercent: 20, priceIncludesTax: true }),
    ]);

    // Without the plan the membership came back as a custom amount and the
    // member paid without getting the membership.
    assert.equal(items[0].membership_plan_id, 5);
    assert.equal(items[1].membership_plan_id, null);
    // Without the flag the towel came back at 3.60.
    assert.equal(items[1].price_includes_tax, true);
    assert.equal(items[0].price_includes_tax, false);
});

test('a membership cannot be parked without a member', () => {
    const membership = [cartLine({ membershipPlanId: 5 })];

    assert.equal(holdNeedsMember(membership, null), true);
    assert.equal(holdNeedsMember(membership, 42), false);
    assert.equal(holdNeedsMember([cartLine({ productId: 7 })], null), false);
});

/** A bill a cashier parked at this till, as GET /orders/{sale} sends it. */
const TILL_BILL = {
    ...KIOSK_ORDER,
    id: 913,
    source_type: 'pos',
    payment_status: 'unpaid',
    items: [KIOSK_ORDER.items[1]],
};

/** A catalogue that has loaded, with the plan now at 35.00. */
function catalogWithPlanAt(price) {
    return {
        ready: true,
        hydratedFromCache: false,
        productsById: {},
        snapshot: null,
        membershipPlans: [{ kind: 'membership', id: 5, name: 'Monthly membership', price, unit_price: price }],
    };
}

test('a parked renewal comes back as a renewal of the same membership', async () => {
    stubFetch({ sale: { ...TILL_BILL, renew_membership_id: 77 } });
    const { get } = makeStore();

    await get().orderHub.recall(913);

    // Without it the server sells a second membership and the expired one
    // stays expired.
    assert.equal(get().cart.renewMembershipId, 77);
});

test('recalling another bill drops the renewal that was on the cart', async () => {
    stubFetch({ sale: TILL_BILL });
    const { get } = makeStore();
    get().cart.startRenewal({
        membership_id: 77,
        customer: { id: 9, name: 'Someone Else' },
        line: { membership_plan_id: 5, name: 'Monthly membership', unit_price: 30, quantity: 1 },
    });
    assert.equal(get().cart.renewMembershipId, 77);

    await get().orderHub.recall(913);

    assert.equal(get().cart.renewMembershipId, null);
});

test('the Hold button parks the renewal with the bill', () => {
    const source = readFileSync(new URL('../../resources/js/pos-register/cart/CartActions.jsx', import.meta.url), 'utf8');

    assert.match(source, /renew_membership_id: renewMembershipId,/);
});

test('a membership parked at the till comes back at the plan price the server will charge', async () => {
    stubFetch({ sale: TILL_BILL });
    const { get, toasts } = makeStore({ catalog: catalogWithPlanAt(35) });

    await get().orderHub.recall(913);

    const [line] = get().cart.lines;
    assert.equal(line.membershipPlanId, 5);
    // The server rings a till bill's membership at the plan's price today.
    assert.equal(line.unitPrice, 35);
    assert.equal(selectCartTotals(get()).total, 35);
    assert.ok(toasts.some((t) => /price of Monthly membership has changed/.test(t.message)));
});

test('a kiosk order keeps the price the member agreed at the kiosk', async () => {
    stubFetch({ sale: { ...KIOSK_ORDER, items: [KIOSK_ORDER.items[1]] } });
    const { get } = makeStore({ catalog: catalogWithPlanAt(35) });

    await get().orderHub.recall(812);

    // The server settles a kiosk order at the price on the order.
    assert.equal(get().cart.lines[0].unitPrice, 30);
    get().cart.repriceMembershipLines(catalogWithPlanAt(39).membershipPlans);
    assert.equal(get().cart.lines[0].unitPrice, 30);
});

test('a recalled kiosk order brings the plan and the total the server settles it at', async () => {
    stubFetch({ sale: { ...KIOSK_ORDER, total: 30, items: [KIOSK_ORDER.items[1]] } });
    const { get } = makeStore();

    await get().orderHub.recall(812);

    // Checkout holds the cart against these before any money is taken.
    assert.equal(get().cart.holdOrderPlanId, 5);
    assert.equal(get().cart.holdOrderTotal, 30);

    // A bill parked at this till can be changed freely, so it carries neither.
    stubFetch({ sale: { ...TILL_BILL, total: 30 } });
    await get().orderHub.recall(913);
    assert.equal(get().cart.holdOrderPlanId, null);
    assert.equal(get().cart.holdOrderTotal, null);
});
