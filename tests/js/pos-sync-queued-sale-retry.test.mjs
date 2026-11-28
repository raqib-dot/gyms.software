// @ts-check
//
// A queued sale the till could not send.
//
// Every failed reply from /sync used to count against each queued item, and
// an item with five failures was set aside for good. A ten second 502 during a
// deploy, or a staff session that had expired, used up the five in a few taps
// of the cart. The sale stayed on the tablet, nothing sent it again, and the
// only button offered was Discard.
//
// Now a reply that is about the server or the sign-in (401, 403, 429, 5xx)
// counts against nothing. An item is only set aside when the server refuses
// the item itself, and one that is set aside is sent again every few minutes
// and from the sync log's Send again button.

import test from 'node:test';
import assert from 'node:assert/strict';
import { produce } from 'immer';

import { createSyncClient } from '../../resources/js/pos-register/services/sync.js';
import { createOfflineSlice } from '../../resources/js/pos-register/store/slices/offline.slice.js';

const SYNC_URL = '/pos/register/1/offline/sync';

function jsonReply(status, body) {
    return new Response(JSON.stringify(body), {
        status,
        headers: { 'content-type': 'application/json' },
    });
}

/**
 * Stands in for the server. `server.reply` is called with the posted events
 * and returns either { status } for a failed request or { acks }.
 */
function fakeServer() {
    const server = {
        posts: [],
        reply: (events) => ({ acks: events.map((e) => ({ event_id: e.event_id, status: 'applied' })) }),
    };
    globalThis.fetch = async (_url, init) => {
        const body = init?.body ? JSON.parse(String(init.body)) : {};
        const events = Array.isArray(body.events) ? body.events : [];
        server.posts.push(events);
        const out = server.reply(events);
        if (out.status) {
            return jsonReply(out.status, { message: out.message || `Request failed with ${out.status}` });
        }
        return jsonReply(200, { ok: true, acks: out.acks, next_cursor: 1 });
    };
    return server;
}

function makeClient() {
    return createSyncClient({
        bootstrapUrl: '/pos/register/1/offline/bootstrap',
        syncUrl: SYNC_URL,
        pullUrl: '/pos/register/1/offline/pull',
    });
}

const errorAcks = (events) => ({
    acks: events.map((e) => ({ event_id: e.event_id, status: 'error', error: 'That could not be saved just now.' })),
});

/** Move the clock on without waiting. */
function later(t, ms) {
    const real = Date.now;
    const jumped = real() + ms;
    Date.now = () => jumped;
    t.after(() => { Date.now = real; });
}

for (const status of [401, 403, 429, 500, 502, 503]) {
    test(`a queued sale is still sent after the server answers ${status} many times`, async () => {
        const server = fakeServer();
        const sync = makeClient();
        sync.enqueue('sale.checkout', { total: 10 });

        server.reply = () => ({ status });
        for (let i = 0; i < 8; i++) {
            await assert.rejects(sync.flush());
        }
        assert.equal(sync.stuckRows(1).length, 0);

        server.reply = (events) => ({ acks: events.map((e) => ({ event_id: e.event_id, status: 'applied' })) });
        await sync.flush();

        assert.equal(sync.pendingCount(), 0);
    });
}

test('an item the server refuses five times stops holding up the queue', async () => {
    const server = fakeServer();
    const sync = makeClient();
    sync.enqueue('sale.checkout', { total: 10 });

    server.reply = errorAcks;
    for (let i = 0; i < 5; i++) await sync.flush();
    assert.equal(sync.stuckRows(5).length, 1);

    server.posts.length = 0;
    sync.enqueue('cart.line_added', { line_id: 'l1' });
    await sync.flush();

    // Only the new item went. The refused one waits for its next turn.
    assert.equal(server.posts.length, 1);
    assert.deepEqual(server.posts[0].map((e) => e.event_type), ['cart.line_added']);
});

test('a sale that was set aside is sent again a few minutes later', async (t) => {
    const server = fakeServer();
    const sync = makeClient();
    sync.enqueue('sale.checkout', { total: 10 });
    server.reply = errorAcks;
    for (let i = 0; i < 5; i++) await sync.flush();
    assert.equal(sync.stuckRows(5).length, 1);

    server.reply = (events) => ({ acks: events.map((e) => ({ event_id: e.event_id, status: 'applied' })) });
    later(t, 6 * 60 * 1000);
    await sync.flush();

    assert.equal(sync.pendingCount(), 0);
});

test('a sale that was set aside is sent straight away when asked', async () => {
    const server = fakeServer();
    const sync = makeClient();
    sync.enqueue('sale.checkout', { total: 10 });
    server.reply = errorAcks;
    for (let i = 0; i < 5; i++) await sync.flush();

    server.reply = (events) => ({ acks: events.map((e) => ({ event_id: e.event_id, status: 'applied' })) });
    await sync.flush({ retryParked: true });

    assert.equal(sync.pendingCount(), 0);
});

test('items set aside together are sent again one at a time, so one bad item cannot hold the rest', async () => {
    const server = fakeServer();
    const sync = makeClient();
    const bad = sync.enqueue('sale.checkout', { total: 10 });
    sync.enqueue('sale.checkout', { total: 20 });
    sync.enqueue('sale.checkout', { total: 30 });

    // The server refuses any request the bad item is in.
    server.reply = (events) => (events.some((e) => e.event_id === bad)
        ? { status: 422, message: 'The events field is invalid.' }
        : { acks: events.map((e) => ({ event_id: e.event_id, status: 'applied' })) });
    for (let i = 0; i < 5; i++) await assert.rejects(sync.flush());
    assert.equal(sync.stuckRows(5).length, 3);

    server.posts.length = 0;
    await sync.flush({ retryParked: true });

    assert.deepEqual(server.posts.map((events) => events.length), [1, 1, 1]);
    assert.equal(sync.pendingCount(), 1);
    assert.equal(sync.stuckRows(5)[0].event_id, bad);
});

test('Send again in the sync log sends the stuck items and clears them from the list', async () => {
    const server = fakeServer();
    const sync = makeClient();
    sync.enqueue('sale.checkout', { total: 10 });
    server.reply = errorAcks;
    for (let i = 0; i < 5; i++) await sync.flush();

    let state = null;
    const toasts = [];
    const get = () => state;
    const set = (updater) => {
        state = typeof updater === 'function' ? produce(state, updater) : { ...state, ...updater };
    };
    state = {
        offline: createOfflineSlice(set, get, null),
        ui: { toast: (level, message) => toasts.push({ level, message }) },
    };
    get().offline.attachSyncClient(sync);
    get().offline.refreshStuckEvents();
    assert.equal(get().offline.stuckEvents.length, 1);

    // Still refused: the cashier is told, and the item stays listed.
    await get().offline.retryStuckEvents();
    assert.equal(get().offline.stuckEvents.length, 1);
    assert.equal(toasts.length, 1);

    server.reply = (events) => ({ acks: events.map((e) => ({ event_id: e.event_id, status: 'applied' })) });
    await get().offline.retryStuckEvents();

    assert.equal(get().offline.stuckEvents.length, 0);
    assert.equal(get().offline.pendingOutboxCount, 0);
    assert.equal(toasts.length, 1);
});
