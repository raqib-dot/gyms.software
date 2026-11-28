// @ts-check
//
// The till's queue after a spell offline.
//
// A flush used to send 25 queued items and stop. Nothing sent the rest until
// the cashier next touched the cart, so a till that came back online at
// closing time still held most of the evening's cash sales when End day was
// pressed, and the end of day figures left them out.
//
// A flush now keeps going until the queue is empty, only one runs at a time,
// and End day waits for the queued sales before it closes the shift.
//
// When End day is held back it has to say why. "Check the internet
// connection" is only right when the till got no answer. A sale the server
// answered with an error is not helped by pressing End day again, so the
// cashier is sent to the sync log, where it can be sent again or discarded.

import test from 'node:test';
import assert from 'node:assert/strict';
import { produce } from 'immer';

import { createSyncClient } from '../../resources/js/pos-register/services/sync.js';
import { createShiftSlice } from '../../resources/js/pos-register/store/slices/shift.slice.js';
import { createOfflineSlice } from '../../resources/js/pos-register/store/slices/offline.slice.js';

const SYNC_URL = '/pos/register/1/offline/sync';

function jsonReply(status, body) {
    return new Response(JSON.stringify(body), {
        status,
        headers: { 'content-type': 'application/json' },
    });
}

/**
 * Stands in for the server. `answer(events)` gives the ack for each event;
 * by default everything is applied. `fail()` makes every /sync request fail:
 * return a status and message for a failed reply, or throw for no reply.
 */
function fakeServer({ answer, fail } = {}) {
    const posts = [];
    globalThis.fetch = async (url, init) => {
        const body = init?.body ? JSON.parse(String(init.body)) : {};
        posts.push({ url: String(url), body });
        if (String(url) !== SYNC_URL) {
            return jsonReply(200, { ok: true });
        }
        if (fail) {
            const failed = fail();
            return jsonReply(failed.status, { message: failed.message });
        }
        const events = Array.isArray(body.events) ? body.events : [];
        const acks = events.map((e) => (answer ? answer(e) : { event_id: e.event_id, status: 'applied' }));
        return jsonReply(200, { ok: true, acks, next_cursor: 1 });
    };
    return {
        posts,
        syncPosts: () => posts.filter((p) => p.url === SYNC_URL),
    };
}

function makeClient(extra = {}) {
    return createSyncClient({
        bootstrapUrl: '/pos/register/1/offline/bootstrap',
        syncUrl: SYNC_URL,
        pullUrl: '/pos/register/1/offline/pull',
        ...extra,
    });
}

test('one flush sends the whole queue, 25 at a time', async () => {
    const server = fakeServer();
    const sync = makeClient();
    for (let i = 0; i < 60; i++) sync.enqueue('cart.line_added', { line_id: `l${i}` });

    await sync.flush();

    assert.equal(sync.pendingCount(), 0);
    const sizes = server.syncPosts().map((p) => p.body.events.length);
    assert.deepEqual(sizes, [25, 25, 10]);
});

test('a sale rung up behind a long queue gets its own answer back', async () => {
    fakeServer({
        answer: (e) => (e.event_type === 'sale.checkout'
            ? { event_id: e.event_id, status: 'applied', sale_id: 77 }
            : { event_id: e.event_id, status: 'applied' }),
    });
    const sync = makeClient();
    for (let i = 0; i < 30; i++) sync.enqueue('cart.line_added', { line_id: `l${i}` });
    const saleEvent = sync.enqueue('sale.checkout', { total: 10 });

    const res = await sync.flush();

    const ack = sync.getAckByEventId(res?.acks, saleEvent);
    assert.equal(ack?.status, 'applied');
    assert.equal(ack?.sale_id, 77);
});

test('two flushes started together send each item once', async () => {
    const server = fakeServer();
    const sync = makeClient();
    for (let i = 0; i < 10; i++) sync.enqueue('cart.line_added', { line_id: `l${i}` });

    await Promise.all([sync.flush(), sync.flush()]);

    const sentIds = server.syncPosts().flatMap((p) => p.body.events.map((e) => e.event_id));
    assert.equal(sentIds.length, 10);
    assert.equal(new Set(sentIds).size, 10);
});

test('an item the server could not save is sent once per flush, not over and over', async () => {
    const server = fakeServer({
        answer: (e) => ({ event_id: e.event_id, status: 'error', error: 'That could not be saved just now.' }),
    });
    const sync = makeClient();
    sync.enqueue('sale.checkout', { total: 10 });

    await sync.flush();

    assert.equal(server.syncPosts().length, 1);
    assert.equal(sync.stuckRows(1)[0].attempts, 1);
    assert.equal(sync.pendingCount(), 1);
});

test('the till is told how much is still queued after every flush', async () => {
    fakeServer();
    const seen = [];
    const sync = makeClient({ onFlushed: (pending) => seen.push(pending) });
    for (let i = 0; i < 30; i++) sync.enqueue('cart.line_added', { line_id: `l${i}` });

    await sync.flush();

    assert.deepEqual(seen, [0]);
});

/** A till with an open shift and the given sync client. */
function makeTill(sync) {
    let state = null;
    const toasts = [];
    const get = () => state;
    const set = (updater) => {
        state = typeof updater === 'function'
            ? produce(state, updater)
            : { ...state, ...updater };
    };
    state = {
        shift: createShiftSlice(set, get, null),
        bootstrap: { config: { registerId: 1 } },
        ui: { toast: (level, message) => toasts.push({ level, message }) },
        // The real offline slice, so the stuck list is the one the top bar shows.
        offline: { ...createOfflineSlice(set, get, null), online: true, syncClient: sync },
    };
    return { get, toasts };
}

test('End day sends the queued sales first, then closes the shift', async () => {
    const server = fakeServer();
    const sync = makeClient();
    for (let i = 0; i < 40; i++) sync.enqueue('cart.line_added', { line_id: `l${i}` });
    sync.enqueue('sale.checkout', { total: 10 });
    const { get } = makeTill(sync);

    const closed = await get().shift.closeShift({ closingFloat: 50 });

    assert.equal(closed, true);
    assert.equal(sync.pendingCount(), 0);
    const urls = server.posts.map((p) => p.url);
    assert.equal(urls[urls.length - 1], '/pos/register/1/shift/end-day');
    assert.equal(urls.filter((u) => u === SYNC_URL).length, 2);
});

const SERVER_ERROR = 'That could not be saved just now. The till will send it again.';

/** The server saves everything except sales, which it answers with an error. */
function serverThatCannotSaveSales() {
    return fakeServer({
        answer: (e) => (e.event_type === 'sale.checkout'
            ? { event_id: e.event_id, status: 'error', error: SERVER_ERROR }
            : { event_id: e.event_id, status: 'applied' }),
    });
}

test('End day is refused while a sale is still queued on the till', async () => {
    const server = serverThatCannotSaveSales();
    const sync = makeClient();
    sync.enqueue('sale.checkout', { total: 10 });
    const { get, toasts } = makeTill(sync);

    const closed = await get().shift.closeShift({ closingFloat: 50 });

    assert.equal(closed, false);
    assert.equal(server.posts.some((p) => p.url === '/pos/register/1/shift/end-day'), false);
    assert.equal(toasts.length, 1);
    assert.equal(toasts[0].message, get().shift.error);
});

test('a sale the server could not save is not blamed on the internet connection', async () => {
    serverThatCannotSaveSales();
    const sync = makeClient();
    sync.enqueue('sale.checkout', { total: 10 });
    const { get } = makeTill(sync);

    await get().shift.closeShift({ closingFloat: 50 });

    const said = get().shift.error;
    assert.match(said, /1 sale taken on this till was sent but could not be saved/);
    assert.ok(said.includes(SERVER_ERROR));
    assert.ok(said.endsWith(' Try again in a minute.'));
    assert.doesNotMatch(said, /internet connection/);
    // Not on the sync log's list yet, so the cashier is not sent there.
    assert.doesNotMatch(said, /sync log/);
});

test('once the sale is on the stuck list, End day points to the sync log', async () => {
    serverThatCannotSaveSales();
    const sync = makeClient();
    sync.enqueue('sale.checkout', { total: 10 });
    const { get } = makeTill(sync);
    await sync.flush();
    await sync.flush();

    await get().shift.closeShift({ closingFloat: 50 });

    assert.equal(get().offline.stuckEvents.length, 1);
    const said = get().shift.error;
    assert.match(said, /was sent but could not be saved/);
    assert.ok(said.endsWith(' Open the sync log (“stuck” in the top bar) to send it again or discard it.'));
    assert.doesNotMatch(said, /internet connection/);
});

test('End day says to check the connection when the till gets no answer', async () => {
    const server = fakeServer({ fail: () => { throw new TypeError('Failed to fetch'); } });
    const sync = makeClient();
    sync.enqueue('sale.checkout', { total: 10 });
    sync.enqueue('sale.checkout', { total: 12 });
    const { get } = makeTill(sync);

    const closed = await get().shift.closeShift({ closingFloat: 50 });

    assert.equal(closed, false);
    assert.equal(server.posts.some((p) => p.url === '/pos/register/1/shift/end-day'), false);
    assert.match(get().shift.error, /^2 sales taken on this till have not been sent yet/);
    assert.ok(get().shift.error.endsWith(' Check the internet connection and try again.'));
});

test('End day says to sign in again when the till has been signed out', async () => {
    fakeServer({ fail: () => ({ status: 401, message: 'Unauthenticated.' }) });
    const sync = makeClient();
    sync.enqueue('sale.checkout', { total: 10 });
    const { get } = makeTill(sync);

    await get().shift.closeShift({ closingFloat: 50 });

    assert.ok(get().shift.error.endsWith(' This till has been signed out. Sign in again, then close the shift.'));
    assert.doesNotMatch(get().shift.error, /internet connection|Unauthenticated/);
});

test('End day does not blame the connection when the server is down', async () => {
    fakeServer({ fail: () => ({ status: 502, message: undefined }) });
    const sync = makeClient();
    sync.enqueue('sale.checkout', { total: 10 });
    const { get } = makeTill(sync);

    await get().shift.closeShift({ closingFloat: 50 });

    assert.ok(get().shift.error.endsWith(' The server could not take it just now. Try again in a minute.'));
    assert.doesNotMatch(get().shift.error, /internet connection/);
});
