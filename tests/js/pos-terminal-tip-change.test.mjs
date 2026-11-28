// @ts-check
//
// A tip set while the card reader already has its amount.
//
// The reader is sent its amount once, when the reader payment is started. A
// till whose default tender is card opens checkout straight on the reader, so
// every tip there was set after the reader had its amount: the screen said
// 11.00, the reader took 10.00, the sale went up at 11.00 and the server
// refused it — card charged, nothing recorded. The other way round, a tip
// taken off after the reader started was still charged.
//
// So while the reader holds an amount the tip does not move. The cashier
// cancels the reader, sets the tip and sends it again.

import test from 'node:test';
import assert from 'node:assert/strict';
import { produce } from 'immer';

import { createCartSlice, selectCartTotals } from '../../resources/js/pos-register/store/slices/cart.slice.js';
import { createCheckoutSlice } from '../../resources/js/pos-register/store/slices/checkout.slice.js';
import { terminalTipLockForPhase } from '../../resources/js/pos-register/services/stripeTerminalState.js';
import { createTerminalController } from '../../resources/js/pos-register/services/stripeTerminal.js';

const DAY_PASS = {
    id: 3,
    name: 'Day pass',
    sku: 'DAY-1',
    unit_price: 10,
    tax_rate_percent: 20,
    price_includes_tax: true,
    eligible_for_member_discount: false,
    member_price: null,
    member_discount_percentage: 0,
    catalog_item_id: null,
    catalog_variant_id: null,
};

/** A till that leads with card and has a reader, holding one 10.00 line. */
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
        checkout: createCheckoutSlice(set, get, null),
        catalog: { productsById: { 3: DAY_PASS } },
        customer: { openModal: () => {} },
        bootstrap: {
            config: {
                enabledPaymentMethods: ['card', 'cash'],
                stripe: { terminal: { assigned: true } },
            },
        },
        ui: { toast: () => {}, openModals: [] },
        offline: { syncClient: null, applyRuntimeState: () => {} },
    };

    get().cart.addProduct(DAY_PASS);
    assert.equal(selectCartTotals(get()).total, 10);

    return { get };
}

/** What the terminal panel does as the reader payment moves on. */
function readerReaches(get, phase) {
    get().checkout.setTerminalTipLock(terminalTipLockForPhase(phase));
}

/** The amount the checkout POST would send for a card sale right now. */
function saleAmount(get) {
    return selectCartTotals(get()).total + get().checkout.tipAmount;
}

test('the reader holds its amount from the moment it is started until it is cancelled or fails', () => {
    assert.equal(terminalTipLockForPhase('idle'), null);
    assert.equal(terminalTipLockForPhase('starting'), 'reader');
    assert.equal(terminalTipLockForPhase('waiting'), 'reader');
    assert.equal(terminalTipLockForPhase('canceling'), 'reader');
    assert.equal(terminalTipLockForPhase('succeeded'), 'charged');
    assert.equal(terminalTipLockForPhase('canceled'), null);
    assert.equal(terminalTipLockForPhase('error'), null);
    assert.equal(terminalTipLockForPhase('busy'), null);
});

test('a tip tapped while the reader waits for the card does not change the sale', () => {
    const { get } = makeStore();
    get().checkout.openForMethod();
    assert.equal(get().checkout.paymentMethod, 'card_terminal');
    // The reader was started for 10.00.
    readerReaches(get, 'waiting');
    const nonce = get().checkout.terminalRetryNonce;

    get().checkout.setTipPercent(10);
    get().checkout.setTipCustom(2.5);

    assert.equal(get().checkout.tipMode, 'none');
    assert.equal(get().checkout.tipAmount, 0);
    assert.equal(get().checkout.paymentAmount, '10.00');
    assert.equal(saleAmount(get), 10);
    assert.equal(get().checkout.terminalRetryNonce, nonce);
});

test('a tip the reader was started with cannot be taken off while it waits', () => {
    const { get } = makeStore();
    get().checkout.openForMethod('cash');
    get().checkout.setTipPercent(10);
    get().checkout.setPaymentMethod('card_terminal');
    // The reader was started for 11.00.
    readerReaches(get, 'waiting');

    get().checkout.clearTip();
    get().checkout.setTipPercent(0);

    assert.equal(get().checkout.tipMode, 'percent');
    assert.equal(get().checkout.tipAmount, 1);
    assert.equal(saleAmount(get), 11);
});

test('once the reader is cancelled the tip can be set and goes on the next reader payment', () => {
    const { get } = makeStore();
    get().checkout.openForMethod();
    readerReaches(get, 'waiting');
    readerReaches(get, 'canceling');
    get().checkout.setTipPercent(10);
    assert.equal(get().checkout.tipAmount, 0);

    readerReaches(get, 'canceled');
    get().checkout.setTipPercent(10);

    assert.equal(get().checkout.tipAmount, 1);
    assert.equal(saleAmount(get), 11);
});

test('once the card is charged the tip cannot change', () => {
    const { get } = makeStore();
    get().checkout.openForMethod('cash');
    get().checkout.setTipPercent(10);
    get().checkout.setPaymentMethod('card_terminal');
    readerReaches(get, 'waiting');
    readerReaches(get, 'succeeded');

    get().checkout.clearTip();
    get().checkout.setTipPercent(20);
    get().checkout.setTipCustom(5);

    assert.equal(get().checkout.tipMode, 'percent');
    assert.equal(get().checkout.tipPercent, 10);
    assert.equal(get().checkout.tipAmount, 1);
    assert.equal(get().checkout.paymentAmount, '11.00');
});

test('a tip on a cash sale is not held by anything', () => {
    const { get } = makeStore();
    get().checkout.openForMethod('cash');

    get().checkout.setTipPercent(10);
    assert.equal(get().checkout.tipAmount, 1);
    get().checkout.setTipCustom(2.5);
    assert.equal(get().checkout.tipAmount, 2.5);
    get().checkout.clearTip();
    assert.equal(get().checkout.tipAmount, 0);
});

test('the next checkout starts with the tip free again', () => {
    const { get } = makeStore();
    get().checkout.openForMethod();
    readerReaches(get, 'succeeded');
    // The sale is recorded and checkout closes: the panel goes away and
    // gives the tip back on its way out.
    get().checkout.setTerminalTipLock(null);

    get().checkout.openForMethod('cash');
    get().checkout.setTipPercent(10);

    assert.equal(get().checkout.terminalTipLock, null);
    assert.equal(get().checkout.tipAmount, 1);
});

test('pressing the card key again while the reader waits changes nothing', () => {
    const { get } = makeStore();
    get().checkout.openForMethod();
    // The reader was started for 10.00 and the same panel is still up.
    readerReaches(get, 'waiting');
    const nonce = get().checkout.terminalRetryNonce;

    // F10, or F10 held a moment too long.
    get().checkout.openForMethod('card_terminal');
    get().checkout.openForMethod('card_terminal');

    assert.equal(get().checkout.terminalTipLock, 'reader');
    assert.equal(get().checkout.terminalRetryNonce, nonce);

    get().checkout.setTipPercent(10);
    assert.equal(get().checkout.tipAmount, 0);
    assert.equal(saleAmount(get), 10);
});

test('pressing the card key again after the card is charged keeps the same reader payment', () => {
    const { get } = makeStore();
    get().checkout.openForMethod('cash');
    get().checkout.setTipPercent(10);
    get().checkout.setPaymentMethod('card_terminal');
    readerReaches(get, 'succeeded');
    const nonce = get().checkout.terminalRetryNonce;

    get().checkout.openForMethod('card_terminal');

    assert.equal(get().checkout.terminalTipLock, 'charged');
    // A new nonce would throw the panel away, and the charged payment with it.
    assert.equal(get().checkout.terminalRetryNonce, nonce);
    assert.equal(get().checkout.tipAmount, 1);
    assert.equal(saleAmount(get), 11);
});

// ── The reader controller: Cancel pressed before the reader has its payment ──
//
// Starting a reader payment takes a second or two, and Cancel reader is on
// screen for all of it. Until the server answers there is no payment id, so
// there is nothing to cancel yet. The cancel has to wait for that answer and
// then take the payment back off the reader. When it gave up instead, the tip
// came free while the reader was about to be handed the old amount.

function jsonResponse(status, payload) {
    return new Response(JSON.stringify(payload), {
        status,
        headers: { 'content-type': 'application/json' },
    });
}

/**
 * A till server with one reader. The answer to "start a reader payment" is
 * held back until the test lets it go; cancel answers the way
 * PosPaymentsController::cancelTerminalAction does.
 */
function fakeTillServer({ cancelStatus = 'canceled' } = {}) {
    const cancels = [];
    let releaseIntent = () => {};
    const intentAnswer = new Promise((resolve) => { releaseIntent = resolve; });

    const realFetch = globalThis.fetch;
    globalThis.fetch = async (url, init = {}) => {
        const body = init.body ? JSON.parse(String(init.body)) : {};
        if (String(url).endsWith('/intent')) {
            await intentAnswer;
            return jsonResponse(200, { ok: true, payment_intent_id: 'pi_reader_1', status: 'requires_payment_method' });
        }
        if (String(url).endsWith('/cancel')) {
            cancels.push(body.payment_intent_id ?? null);
            if (!body.payment_intent_id) {
                return jsonResponse(422, { message: 'There is no reader payment to cancel.' });
            }
            return jsonResponse(200, { ok: true, intent_status: cancelStatus, status: cancelStatus });
        }
        // Status poll.
        return jsonResponse(200, { ok: true, status: 'requires_payment_method' });
    };

    return {
        cancels,
        releaseIntent,
        restore() { globalThis.fetch = realFetch; },
    };
}

function makeController() {
    return createTerminalController({
        intentUrl: 'https://till.test/pos/terminal/intent',
        statusUrlTemplate: 'https://till.test/pos/terminal/status/__INTENT_ID__',
        cancelUrl: 'https://till.test/pos/terminal/cancel',
        registerId: 1,
        readerId: 7,
    });
}

/** Every phase the controller reports, as the panel would see them. */
function watchPhases(ctrl) {
    const phases = [];
    ctrl.on((s) => {
        if (phases[phases.length - 1] !== s.phase) phases.push(s.phase);
    });
    return phases;
}

test('cancel pressed while the reader is being started keeps the tip held until the payment is off the reader', async () => {
    const server = fakeTillServer();
    const ctrl = makeController();
    const phases = watchPhases(ctrl);
    try {
        const started = ctrl.start({ amount: 10 });
        assert.equal(ctrl.getState().phase, 'starting');

        // Cancel reader, before the server has answered the start.
        await ctrl.cancel();
        // Let anything the cancel set going run.
        await new Promise((resolve) => setTimeout(resolve, 20));

        // The start is still out, so the reader may yet be handed 10.00:
        // the tip stays held.
        assert.equal(terminalTipLockForPhase(ctrl.getState().phase), 'reader');
        assert.deepEqual(server.cancels, [], 'no cancel can be sent before there is a payment to cancel');

        server.releaseIntent();
        await started;

        assert.deepEqual(server.cancels, ['pi_reader_1']);
        assert.equal(ctrl.getState().phase, 'canceled');
        assert.deepEqual(phases, ['idle', 'starting', 'canceling', 'canceled']);
        // From the start until the payment was off the reader, the tip was
        // never free and the reader was never left waiting for a card.
        const during = phases.slice(1, -1);
        assert.ok(during.every((phase) => terminalTipLockForPhase(phase) === 'reader'), phases.join(' > '));
    } finally {
        ctrl.dispose();
        server.restore();
    }
});

test('a card that went through during that cancel is reported as paid, with its payment id', async () => {
    const server = fakeTillServer({ cancelStatus: 'succeeded' });
    const ctrl = makeController();
    const phases = watchPhases(ctrl);
    try {
        const started = ctrl.start({ amount: 10 });
        await ctrl.cancel();
        server.releaseIntent();
        await started;

        assert.deepEqual(server.cancels, ['pi_reader_1']);
        assert.equal(ctrl.getState().phase, 'succeeded');
        // The panel records the sale from this id.
        assert.equal(ctrl.getState().intentId, 'pi_reader_1');
        assert.deepEqual(phases, ['idle', 'starting', 'canceling', 'succeeded']);
        assert.equal(terminalTipLockForPhase(ctrl.getState().phase), 'charged');
    } finally {
        ctrl.dispose();
        server.restore();
    }
});

test('a start that fails after cancel was pressed ends with the tip free and nothing on the reader', async () => {
    const server = fakeTillServer();
    const realFetch = globalThis.fetch;
    // The reader turns out to be busy on another till.
    globalThis.fetch = async (url, init) => (String(url).endsWith('/intent')
        ? jsonResponse(409, { message: 'This reader is busy.', busy: true, busy_by: 'Till 2' })
        : realFetch(url, init));
    const ctrl = makeController();
    try {
        const started = ctrl.start({ amount: 10 });
        await ctrl.cancel();
        await started;

        assert.equal(ctrl.getState().phase, 'busy');
        assert.deepEqual(server.cancels, []);

        // Nothing is left over from that cancel: a later start runs normally.
        globalThis.fetch = realFetch;
        const again = ctrl.start({ amount: 10 });
        server.releaseIntent();
        await again;
        assert.equal(ctrl.getState().phase, 'waiting');
        assert.deepEqual(server.cancels, []);
    } finally {
        ctrl.dispose();
        server.restore();
    }
});

test('cancel pressed once the reader is waiting still cancels straight away', async () => {
    const server = fakeTillServer();
    const ctrl = makeController();
    const phases = watchPhases(ctrl);
    try {
        const started = ctrl.start({ amount: 10 });
        server.releaseIntent();
        await started;
        assert.equal(ctrl.getState().phase, 'waiting');

        await ctrl.cancel();

        assert.deepEqual(server.cancels, ['pi_reader_1']);
        assert.deepEqual(phases, ['idle', 'starting', 'waiting', 'canceling', 'canceled']);
    } finally {
        ctrl.dispose();
        server.restore();
    }
});
