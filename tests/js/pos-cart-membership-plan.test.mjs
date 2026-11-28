// @ts-check
//
// Selling a membership from its tile in the till's grid.
//
// A brand new membership is one period whatever quantity the line says, and
// the server rings a membership line at the price the till sends. So the cart
// has three jobs here: never let a second unit on, never let a second plan on,
// and move the line to the plan's new price when the catalogue refreshes under
// an open sale. Get any of them wrong and the member is charged the wrong money.

import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { produce } from 'immer';

import {
    CART_LINE_FIELDS,
    createCartSlice,
    selectCartTotals,
} from '../../resources/js/pos-register/store/slices/cart.slice.js';
import { createCheckoutSlice } from '../../resources/js/pos-register/store/slices/checkout.slice.js';
import { createCustomerSlice } from '../../resources/js/pos-register/store/slices/customer.slice.js';

/** Catalogue rows, as catalog.slice normalises snapshot `membership_plans`. */
const MONTHLY = { kind: 'membership', id: 7, name: 'Monthly', price: 35, unit_price: 35 };
const ANNUAL = { kind: 'membership', id: 9, name: 'Annual', price: 350, unit_price: 350 };

const MEMBER = {
    id: 42,
    name: 'Marcus Thorne',
    phone: null,
    email: null,
    member_pricing: { active: true, plan_discount_percentage: 10 },
};

function makeStore(
    config = {},
    catalog = { productsById: {} },
    offline = { syncClient: null, applyRuntimeState: () => {} },
) {
    let state = null;
    const toasts = [];
    const opened = [];
    const get = () => state;
    const set = (updater) => {
        state = typeof updater === 'function'
            ? produce(state, updater)
            : { ...state, ...updater };
    };

    state = {
        cart: createCartSlice(set, get, null),
        checkout: createCheckoutSlice(set, get, null),
        catalog,
        customer: { ...createCustomerSlice(set, get, null), openModal: () => opened.push('customer') },
        bootstrap: { config },
        ui: { toast: (tone, message) => toasts.push({ tone, message }), openModals: [] },
        offline,
    };

    return { get, toasts, opened };
}

test('a plan tile puts one membership line on the sale, in the shape every line has', () => {
    const { get } = makeStore();
    get().cart.addMembershipPlan(MONTHLY);

    const [line] = get().cart.lines;
    assert.equal(get().cart.lines.length, 1);
    assert.deepEqual(Object.keys(line).sort(), [...CART_LINE_FIELDS]);
    assert.equal(line.membershipPlanId, 7);
    assert.equal(line.productId, null);
    assert.equal(line.productName, 'Monthly');
    assert.equal(line.unitPrice, 35);
    assert.equal(line.quantity, 1);
    assert.equal(selectCartTotals(get()).total, 35);
});

test('a quantity typed ahead is not spent on a membership', () => {
    const { get } = makeStore();
    get().cart.appendPendingQuantityDigit(3);
    get().cart.addMembershipPlan(MONTHLY);

    assert.equal(get().cart.lines[0].quantity, 1);
    assert.equal(get().cart.pendingQuantity, 0);
});

test('tapping the same plan again does not double what the member pays', () => {
    const { get, toasts } = makeStore();
    get().cart.addMembershipPlan(MONTHLY);
    get().cart.addMembershipPlan(MONTHLY);

    assert.equal(get().cart.lines.length, 1);
    assert.equal(get().cart.lines[0].quantity, 1);
    assert.equal(toasts.at(-1).message, 'Monthly is already on this sale.');
});

test('the + on a membership line is refused', () => {
    const { get } = makeStore();
    get().cart.addMembershipPlan(MONTHLY);
    get().cart.adjustQuantity(get().cart.lines[0].localLineId, 1);

    assert.equal(get().cart.lines[0].quantity, 1);

    // Taking it off again still works.
    get().cart.adjustQuantity(get().cart.lines[0].localLineId, -1);
    assert.equal(get().cart.lines.length, 0);
});

test('a second plan is refused while one is on the sale', () => {
    const { get, toasts } = makeStore();
    get().cart.addMembershipPlan(MONTHLY);
    get().cart.addMembershipPlan(ANNUAL);

    assert.deepEqual(get().cart.lines.map((l) => l.membershipPlanId), [7]);
    assert.match(toasts.at(-1).message, /Remove Monthly to sell Annual/);
});

test('a member\'s shop discount does not come off their membership', () => {
    const { get } = makeStore();
    get().cart.setCustomer(MEMBER);
    get().cart.addMembershipPlan(MONTHLY);

    assert.equal(selectCartTotals(get()).total, 35);
});

test('a refreshed catalogue moves the line to the plan\'s new price', () => {
    const { get, toasts } = makeStore();
    get().cart.addMembershipPlan(MONTHLY);
    get().cart.repriceMembershipLines([{ ...MONTHLY, price: 39, unit_price: 39 }, ANNUAL]);

    assert.equal(get().cart.lines[0].unitPrice, 39);
    assert.equal(selectCartTotals(get()).total, 39);
    assert.match(toasts.at(-1).message, /price of Monthly has changed/);
});

test('an unchanged catalogue says nothing', () => {
    const { get, toasts } = makeStore();
    get().cart.addMembershipPlan(MONTHLY);
    get().cart.repriceMembershipLines([MONTHLY, ANNUAL]);

    assert.equal(get().cart.lines[0].unitPrice, 35);
    assert.equal(toasts.length, 0);
});

test('an order recalled from the kiosk keeps the price it was placed at', () => {
    const { get } = makeStore();
    get().cart.loadHeldSale({
        sale_id: 88,
        source_type: 'kiosk',
        items: [{ membership_plan_id: 7, name: 'Monthly', unit_price: 35, quantity: 1 }],
    });
    get().cart.repriceMembershipLines([{ ...MONTHLY, unit_price: 39 }]);

    assert.equal(get().cart.lines[0].unitPrice, 35);
});

test('a bill parked at this till follows its plan\'s new price', () => {
    // The server rings a parked bill's membership at the plan's price today,
    // so the cart has to show that price or the card is charged the old one
    // and the sale is refused.
    const { get } = makeStore();
    get().cart.loadHeldSale({
        sale_id: 89,
        source_type: 'pos',
        customer: MEMBER,
        items: [{ membership_plan_id: 7, name: 'Monthly', unit_price: 35, quantity: 1 }],
    });
    get().cart.repriceMembershipLines([{ ...MONTHLY, unit_price: 39 }]);

    assert.equal(get().cart.lines[0].unitPrice, 39);
});

test('an order recalled from the kiosk opens payment without a member on the till', () => {
    // The kiosk order already names the member, and the server uses it.
    const { get } = makeStore();
    get().cart.loadHeldSale({
        sale_id: 88,
        source_type: 'kiosk',
        items: [{ membership_plan_id: 7, name: 'Monthly', unit_price: 35, quantity: 1 }],
    });

    get().checkout.openForMethod('cash');
    assert.equal(get().checkout.open, true);
});

test('a membership added to a recalled till bill still needs a member', () => {
    // A bill parked with no member on it. Adding a membership afterwards used
    // to skip the member check because the cart came from a recall, and the
    // server then refused the sale after the card had been charged.
    const { get, toasts, opened } = makeStore();
    get().cart.loadHeldSale({
        sale_id: 90,
        source_type: 'pos',
        items: [{ product_id: null, name: 'Towel hire', unit_price: 3, quantity: 1 }],
    });
    get().cart.addMembershipPlan(MONTHLY);

    get().checkout.openForMethod('cash');
    assert.equal(get().checkout.open, false);
    assert.deepEqual(opened, ['customer']);
    assert.match(toasts.at(-1).message, /Choose the member/);
});

/** A past membership sale, as the Order Hub detail (saleDetail) sends it. */
const PAST_MEMBERSHIP_SALE = {
    id: 12,
    status: 'completed',
    items: [{
        id: 31,
        product_id: null,
        membership_plan_id: 7,
        product_name: 'Monthly',
        name: 'Monthly',
        sku: null,
        quantity: 1,
        unit_price: 35,
        tax_rate_percent: 0,
        price_includes_tax: false,
    }],
};

test('re-ordering a past membership sale puts a membership on the cart, not a typed-in charge', () => {
    // Without the plan the server rang the line as a custom amount: the
    // member paid the plan's price and got no membership time for it.
    const { get, toasts, opened } = makeStore();
    get().cart.cloneFromSale(PAST_MEMBERSHIP_SALE);

    assert.equal(get().cart.lines[0].membershipPlanId, 7);

    // And it is sold like one: no payment until the till knows whose it is.
    get().checkout.openForMethod('cash');
    assert.equal(get().checkout.open, false);
    assert.deepEqual(opened, ['customer']);
    assert.match(toasts.at(-1).message, /Choose the member/);
});

test('a re-ordered membership shows the plan\'s price today', () => {
    // The server rings a membership at the plan's price, not the one the old
    // sale was rung at.
    const { get } = makeStore({}, {
        ready: true,
        hydratedFromCache: false,
        productsById: {},
        membershipPlans: [{ ...MONTHLY, price: 39, unit_price: 39 }],
    });
    get().cart.cloneFromSale(PAST_MEMBERSHIP_SALE);

    assert.equal(get().cart.lines[0].unitPrice, 39);
    assert.equal(selectCartTotals(get()).total, 39);
});

test('payment does not open for a membership until a member is on the sale', () => {
    const { get, toasts, opened } = makeStore();
    get().cart.addMembershipPlan(MONTHLY);

    get().checkout.openForMethod('cash');
    assert.equal(get().checkout.open, false);
    assert.deepEqual(opened, ['customer']);
    assert.match(toasts.at(-1).message, /Choose the member/);

    get().cart.setCustomer(MEMBER);
    get().checkout.openForMethod('cash');
    assert.equal(get().checkout.open, true);
});

test('a recorded card sale gives the cart a new id, so the next sale is never taken for it', async () => {
    const { get } = makeStore({ registerId: 1 });
    get().cart.addMembershipPlan(MONTHLY);
    const soldUnder = get().cart.cartId;

    const posted = [];
    const realFetch = globalThis.fetch;
    globalThis.fetch = async (url, init) => {
        posted.push(JSON.parse(init.body));
        return new Response(JSON.stringify({ ok: true, sale: { id: 5, receipt_number: '1-005' } }), {
            status: 200,
            headers: { 'Content-Type': 'application/json' },
        });
    };

    try {
        await get().checkout.completeCardSale('pi_first');
    } finally {
        globalThis.fetch = realFetch;
    }

    assert.equal(posted[0].cart_id, soldUnder);
    assert.equal(get().checkout.completedSaleId, 5);
    assert.notEqual(get().cart.cartId, soldUnder, 'the next sale must not go up under the id this one was recorded as');
});

/** What "renew on the till" hands the cart (App\Services\Pos\PosTillDeepLink). */
const RENEWAL = {
    membership_id: 501,
    customer: MEMBER,
    line: { membership_plan_id: 7, name: 'Membership renewal - Monthly', unit_price: 35, quantity: 1 },
};

const WATER = { id: 3, name: 'Water', sku: 'W1', unit_price: 1, tax_rate_percent: 0, price_includes_tax: true };

test('Clear takes the renewal off the cart, so the next sale does not renew the membership', () => {
    const { get } = makeStore();
    get().cart.startRenewal(RENEWAL);
    assert.equal(get().cart.renewMembershipId, 501);

    get().cart.clearCart();
    get().cart.addProduct(WATER);

    assert.equal(get().cart.renewMembershipId, null);
});

test('removing the renewal line takes the renewal off the cart, and Undo puts both back', () => {
    const { get } = makeStore();
    get().cart.startRenewal(RENEWAL);
    get().cart.addProduct(WATER);
    const renewalLine = get().cart.lines.find((line) => line.membershipPlanId === 7);

    get().cart.removeLine(renewalLine.localLineId);
    assert.equal(get().cart.renewMembershipId, null);

    get().cart.undoLastRemove();
    assert.equal(get().cart.renewMembershipId, 501);
    assert.equal(get().cart.lines.some((line) => line.membershipPlanId === 7), true);
});

test('taking the renewal line down to nothing takes the renewal off the cart', () => {
    const { get } = makeStore();
    get().cart.startRenewal(RENEWAL);

    get().cart.adjustQuantity(get().cart.lines[0].localLineId, -1);

    assert.equal(get().cart.lines.length, 0);
    assert.equal(get().cart.renewMembershipId, null);
});

test('removing a product leaves the renewal on the cart', () => {
    const { get } = makeStore();
    get().cart.startRenewal(RENEWAL);
    get().cart.addProduct(WATER);
    const waterLine = get().cart.lines.find((line) => line.productId === 3);

    get().cart.removeLine(waterLine.localLineId);

    assert.equal(get().cart.renewMembershipId, 501);
});

// The server settles a recalled kiosk order as the kiosk wrote it and ignores
// what the till changed, so payment must not open on a cart that has moved.

function recallKioskOrder(get, price = 35) {
    get().cart.loadHeldSale({
        sale_id: 88,
        source_type: 'kiosk',
        external_order_reference: '0042',
        customer: MEMBER,
        total: price,
        items: [{ membership_plan_id: 7, name: 'Monthly', unit_price: price, quantity: 1 }],
    });
}

test('payment does not open on a kiosk order with a product added at the till', () => {
    const { get, toasts } = makeStore();
    recallKioskOrder(get);
    get().cart.addProduct(WATER);

    get().checkout.openForMethod('cash');

    assert.equal(get().checkout.open, false);
    assert.match(toasts.at(-1).message, /paid as it was placed/);
});

test('payment does not open on a kiosk order raised to two periods', () => {
    const { get } = makeStore();
    recallKioskOrder(get);
    get().cart.adjustQuantity(get().cart.lines[0].localLineId, 1);

    get().checkout.openForMethod('cash');

    assert.equal(get().checkout.open, false);
});

test('payment does not open on a kiosk order discounted at the till', () => {
    const { get } = makeStore();
    recallKioskOrder(get);
    get().cart.setOrderDiscount('amount', 5);

    get().checkout.openForMethod('cash');
    assert.equal(get().checkout.open, false);

    get().cart.setOrderDiscount('none', '');
    get().cart.applyLineDiscount(get().cart.lines[0].localLineId, 'percent', 10);

    get().checkout.openForMethod('cash');
    assert.equal(get().checkout.open, false);
});

test('payment opens on a kiosk order moved to another plan', () => {
    const { get } = makeStore();
    recallKioskOrder(get);
    get().cart.removeLine(get().cart.lines[0].localLineId, 'customer_changed');
    get().cart.addMembershipPlan(ANNUAL);

    get().checkout.openForMethod('cash');

    assert.equal(get().checkout.open, true);
});

test('payment opens on a kiosk order left as it was placed', () => {
    const { get } = makeStore();
    recallKioskOrder(get);

    get().checkout.openForMethod('cash');

    assert.equal(get().checkout.open, true);
});

test('Clear lets go of a kiosk order, so the next sale is not sent up as its payment', () => {
    // The member did not pay. The next customer's drink used to go up with
    // the order's id on it: the card was charged 1.00 and the server refused
    // the sale because the order is for 35.00.
    const { get } = makeStore();
    recallKioskOrder(get);

    get().cart.clearCart();
    get().cart.addProduct(WATER);

    assert.equal(get().cart.holdSaleId, null);
    assert.equal(get().cart.holdId, null);
    assert.equal(get().cart.holdSourceType, null);
    assert.equal(get().cart.holdExternalReference, null);
    assert.equal(get().cart.holdPaymentStatus, null);
    assert.equal(get().cart.customerId, null, 'the member came with the order and goes with it');
    assert.equal(get().cart.customerSummary, null);

    get().checkout.openForMethod('cash');
    assert.equal(get().checkout.open, true);
});

test('Clear leaves a bill parked at this till open on the cart', () => {
    const { get } = makeStore();
    get().cart.loadHeldSale({
        sale_id: 89,
        source_type: 'pos',
        customer: MEMBER,
        items: [{ membership_plan_id: 7, name: 'Monthly', unit_price: 35, quantity: 1 }],
    });

    get().cart.clearCart();

    assert.equal(get().cart.holdSaleId, 89);
    assert.equal(get().cart.customerId, 42);
});

test('payment does not open on a kiosk order whose membership was swapped for a product', () => {
    const { get, toasts } = makeStore();
    recallKioskOrder(get);
    get().cart.removeLine(get().cart.lines[0].localLineId, 'customer_changed');
    get().cart.addProduct(WATER);

    get().checkout.openForMethod('cash');

    assert.equal(get().checkout.open, false);
    assert.match(toasts.at(-1).message, /paid as it was placed/);
});

test('payment does not open when the plan on a kiosk order is put back at a different price', () => {
    // Placed at 30.00. The plan has gone up to 35.00 since, and the tile
    // rings it at that. The server keeps the order at 30.00 and refuses 35.00.
    const { get, toasts } = makeStore();
    recallKioskOrder(get, 30);
    get().cart.removeLine(get().cart.lines[0].localLineId, 'customer_changed');
    get().cart.addMembershipPlan(MONTHLY);
    assert.equal(selectCartTotals(get()).total, 35);

    get().checkout.openForMethod('cash');

    assert.equal(get().checkout.open, false);
    assert.match(toasts.at(-1).message, /This order is for £30\.00 but the till shows £35\.00/);
});

test('Undo puts a kiosk order back as it was placed, and payment opens', () => {
    const { get } = makeStore();
    recallKioskOrder(get, 30);
    get().cart.removeLine(get().cart.lines[0].localLineId, 'customer_changed');
    get().cart.undoLastRemove();

    get().checkout.openForMethod('cash');

    assert.equal(get().checkout.open, true);
});

test('what a kiosk order was placed as survives a reload of the till page', () => {
    const { get } = makeStore();
    recallKioskOrder(get, 30);
    const saved = JSON.parse(JSON.stringify(get().cart));
    const persisted = readFileSync(
        new URL('../../resources/js/pos-register/services/persistCart.js', import.meta.url),
        'utf8',
    );
    for (const field of ['holdOrderPlanId', 'holdOrderTotal']) {
        assert.match(persisted, new RegExp(`'${field}',`), `${field} is restored`);
        assert.match(persisted, new RegExp(`${field}: cartState\\.${field}`), `${field} is saved`);
    }

    get().cart.reset();
    assert.equal(get().cart.holdOrderTotal, null);
    get().cart.hydrateFromPersisted(saved);
    get().cart.removeLine(get().cart.lines[0].localLineId, 'customer_changed');
    get().cart.addMembershipPlan(MONTHLY);

    get().checkout.openForMethod('cash');

    assert.equal(get().checkout.open, false);
});

// A member whose Direct Debit or saved card pays for their plan. The server
// refuses the sale at ring-up, which on a card is after the reader has charged
// it, so payment must not open at all.

/** What customers/{id}/detail sends for such a member. */
const PAYS_BY_DIRECT_DEBIT = {
    id: 42,
    name: 'Marcus Thorne',
    till_payment_refusal: { membership_plan_id: 7, message: 'Direct Debit is active for this member.' },
};

const REGISTER = { registerId: 3 };

/** Answer the till's next requests the way the server would. */
function serverAnswers(answer) {
    const asked = [];
    globalThis.fetch = async (url, init = {}) => {
        asked.push(String(url));
        const payload = answer(String(url), init);
        return {
            ok: true,
            status: 200,
            headers: { get: () => 'application/json' },
            json: async () => payload,
        };
    };

    return asked;
}

/** Load a member's detail the way the cart chip does once they are attached. */
async function loadMemberDetail(get, detail) {
    serverAnswers(() => ({ ok: true, customer: detail }));
    await get().customer.loadDetail(detail.id);
}

test('payment does not open for the plan a member already pays for by Direct Debit', async () => {
    const { get, toasts } = makeStore(REGISTER);
    get().cart.setCustomer(MEMBER);
    await loadMemberDetail(get, PAYS_BY_DIRECT_DEBIT);
    get().cart.addMembershipPlan(MONTHLY);

    get().checkout.openForMethod('card');

    assert.equal(get().checkout.open, false);
    assert.equal(
        toasts.at(-1).message,
        'Direct Debit is active for this member. Their next payment is taken automatically, so take the membership off this sale.',
    );
});

test('closing the member card does not let the Direct Debit plan through', async () => {
    // Closing the member card empties customer.detail (CustomerModal calls
    // clearDetail), and the cart chip does not load it again for a member it
    // has already fetched.
    const { get } = makeStore(REGISTER);
    get().cart.setCustomer(MEMBER);
    await loadMemberDetail(get, PAYS_BY_DIRECT_DEBIT);
    get().customer.clearDetail();
    get().cart.addMembershipPlan(MONTHLY);

    get().checkout.openForMethod('card');

    assert.equal(get().customer.detail, null);
    assert.equal(get().checkout.open, false);
});

test("saving the member's details does not let the Direct Debit plan through", async () => {
    const { get } = makeStore(REGISTER);
    get().cart.setCustomer(MEMBER);
    await loadMemberDetail(get, PAYS_BY_DIRECT_DEBIT);
    serverAnswers(() => ({ ok: true, customer: { ...MEMBER, name: 'Marcus Thorn' } }));
    await get().customer.saveDetails({ name: 'Marcus Thorn' });
    get().cart.addMembershipPlan(MONTHLY);

    get().checkout.openForMethod('card');

    assert.equal(get().customer.detail.name, 'Marcus Thorn');
    assert.equal(get().checkout.open, false);
});

test('a member matched by quick-add has their Direct Debit checked', async () => {
    // Quick-add found an existing member and attached them. Their detail is
    // seeded from that answer, so nothing else would ask for it.
    const { get } = makeStore(REGISTER);
    const asked = serverAnswers((url) => (url.endsWith('/customers/quick-create')
        ? { ok: true, matched_existing: true, customer: MEMBER }
        : { ok: true, customer: PAYS_BY_DIRECT_DEBIT }));
    get().customer.setQuickField('name', 'Marcus Thorne');
    get().customer.clearQuickDuplicates();
    await get().customer.submitQuickCreate();
    await new Promise((resolve) => setTimeout(resolve, 0));
    get().cart.addMembershipPlan(MONTHLY);

    get().checkout.openForMethod('card');

    assert.equal(asked.at(-1), '/pos/register/3/customers/42/detail');
    assert.equal(get().checkout.open, false);
});

test('a Direct Debit member can still buy from the shop', async () => {
    const { get } = makeStore(REGISTER);
    get().cart.setCustomer(MEMBER);
    await loadMemberDetail(get, PAYS_BY_DIRECT_DEBIT);
    get().cart.addProduct(WATER);

    get().checkout.openForMethod('card');

    assert.equal(get().checkout.open, true);
});

test("another member's Direct Debit does not stop this member paying", async () => {
    // The Direct Debit member was on an earlier sale at this till.
    const { get } = makeStore(REGISTER);
    get().cart.setCustomer(MEMBER);
    await loadMemberDetail(get, PAYS_BY_DIRECT_DEBIT);
    get().cart.setCustomer({ ...MEMBER, id: 77 });
    get().cart.addMembershipPlan(MONTHLY);

    get().checkout.openForMethod('card');

    assert.equal(get().checkout.open, true);
});

test("payment opens again once the member's Direct Debit is cancelled", async () => {
    const { get } = makeStore(REGISTER);
    get().cart.setCustomer(MEMBER);
    await loadMemberDetail(get, PAYS_BY_DIRECT_DEBIT);
    get().cart.addMembershipPlan(MONTHLY);

    // A refused press asks the server again; it now says they may pay.
    serverAnswers(() => ({ ok: true, customer: { ...PAYS_BY_DIRECT_DEBIT, till_payment_refusal: null } }));
    get().checkout.openForMethod('card');
    assert.equal(get().checkout.open, false);
    await new Promise((resolve) => setTimeout(resolve, 0));

    get().checkout.openForMethod('card');

    assert.equal(get().checkout.open, true);
});

test('a bill parked at this till still takes extra products', () => {
    const { get } = makeStore();
    get().cart.loadHeldSale({
        sale_id: 89,
        source_type: 'pos',
        customer: MEMBER,
        items: [{ membership_plan_id: 7, name: 'Monthly', unit_price: 35, quantity: 1 }],
    });
    get().cart.addProduct(WATER);

    get().checkout.openForMethod('cash');

    assert.equal(get().checkout.open, true);
});

// A sale that is recorded or queued is finished with. The cart used to stay,
// on the till and in its saved copy, until "New sale" was pressed. A till
// closed or reloaded on the Sale complete screen opened with the paid basket
// back in the cart, renewal and member included, ready to be paid for again.

const MEMBER_WITH_CONTACT = { ...MEMBER, email: 'marcus@example.test', phone: '07700 900123' };
const RENEWAL_WITH_CONTACT = { ...RENEWAL, customer: MEMBER_WITH_CONTACT };

/** A till whose queued sale the server answers with this ack, or cannot be reached. */
function tillAnswering(ack, { online = true } = {}) {
    const queued = [];
    const syncClient = {
        enqueue: (type, payload) => {
            queued.push({ type, payload });
            return `event-${queued.length}`;
        },
        pendingCount: () => 0,
        flush: async () => {
            if (ack instanceof Error) throw ack;
            return { acks: [ack] };
        },
        getAckByEventId: (acks) => acks?.[0] ?? null,
    };
    const store = makeStore(
        { registerId: 1, cashConfirmRequired: false },
        { productsById: {} },
        { syncClient, online, applyRuntimeState: () => {}, applySyncState: () => {} },
    );

    return { ...store, sale: () => queued.find((event) => event.type === 'sale.checkout')?.payload };
}

function assertTillIsEmpty(get, soldUnder) {
    assert.deepEqual(get().cart.lines, []);
    assert.equal(get().cart.renewMembershipId, null);
    assert.equal(get().cart.customerId, null);
    assert.equal(get().cart.customerSummary, null);
    assert.notEqual(get().cart.cartId, soldUnder);
}

test('a recorded card sale empties the till without waiting for New sale', async () => {
    const { get } = makeStore({ registerId: 1 });
    get().cart.startRenewal(RENEWAL_WITH_CONTACT);
    const soldUnder = get().cart.cartId;
    serverAnswers(() => ({ ok: true, sale: { id: 5, receipt_number: '1-005' } }));

    await get().checkout.completeCardSale('pi_renewal');

    assert.equal(get().checkout.completedSaleId, 5);
    assertTillIsEmpty(get, soldUnder);
    // The Sale complete screen still knows where to send the receipt.
    assert.deepEqual(get().checkout.completedReceipt.customer, {
        email: 'marcus@example.test',
        phone: '07700 900123',
    });
    assert.equal(get().checkout.completedReceipt.total, 35);
});

test('a recorded cash sale empties the till without waiting for New sale', async () => {
    const { get, sale } = tillAnswering({ status: 'ok', sale_id: 9, order_number: '1-009' });
    get().cart.startRenewal(RENEWAL_WITH_CONTACT);
    const soldUnder = get().cart.cartId;
    serverAnswers(() => ({ ok: true }));
    get().checkout.openForMethod('cash');

    assert.equal(await get().checkout.completeCashSale(), 9);

    assert.equal(sale().renew_membership_id, 501);
    assertTillIsEmpty(get, soldUnder);
    assert.deepEqual(get().checkout.completedReceipt.customer, {
        email: 'marcus@example.test',
        phone: '07700 900123',
    });
    assert.equal(get().checkout.completedReceipt.orderNumber, '1-009');
});

test('a cash sale queued while the till is offline empties the till', async () => {
    const { get, sale } = tillAnswering(null, { online: false });
    get().cart.startRenewal(RENEWAL_WITH_CONTACT);
    const soldUnder = get().cart.cartId;
    get().checkout.openForMethod('cash');

    const saleId = await get().checkout.completeCashSale();

    assert.equal(saleId, sale().local_sale_id);
    assertTillIsEmpty(get, soldUnder);
});

test('a cash sale left queued when the connection drops empties the till', async () => {
    const { get, sale } = tillAnswering(new Error('Failed to fetch'));
    get().cart.startRenewal(RENEWAL_WITH_CONTACT);
    const soldUnder = get().cart.cartId;
    get().checkout.openForMethod('cash');

    const saleId = await get().checkout.completeCashSale();

    assert.equal(saleId, sale().local_sale_id);
    assertTillIsEmpty(get, soldUnder);
});

test('a cash sale the server refuses leaves the cart to be fixed and paid again', async () => {
    const { get } = tillAnswering({ status: 'conflict', error: 'Monthly is no longer on sale.' });
    get().cart.startRenewal(RENEWAL_WITH_CONTACT);
    const soldUnder = get().cart.cartId;
    get().checkout.openForMethod('cash');

    assert.equal(await get().checkout.completeCashSale(), null);

    assert.equal(get().checkout.completedReceipt, null);
    assert.match(get().checkout.error, /Monthly is no longer on sale\./);
    assert.equal(get().cart.lines.length, 1);
    assert.equal(get().cart.renewMembershipId, 501);
    assert.equal(get().cart.customerId, 42);
    assert.equal(get().cart.cartId, soldUnder);
});

test('the Sale complete screen sends the receipt to the customer the sale was for', () => {
    const modal = readFileSync(
        new URL('../../resources/js/pos-register/checkout/CheckoutModal.jsx', import.meta.url),
        'utf8',
    );
    const panel = modal.slice(modal.indexOf('function CompletedReceiptPanel'));

    // The cart is empty by the time this screen shows.
    assert.doesNotMatch(panel, /s\.cart\./);
    assert.match(panel, /receipt\.customer/);
});
