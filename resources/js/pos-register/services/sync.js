// @ts-check
import { postJson, getJson } from './api.js';
import { ensureClientId } from '../util/ids.js';
import { outboxStore, metaStore } from './posIdb.js';

const META_PULL_CURSOR = 'pull_cursor';

const FLUSH_BATCH_SIZE = 25;

/**
 * A row the server keeps refusing is PARKED after this many failed attempts:
 * it stays in the outbox (the sync log still lists it, and an operator can
 * discard it there) but it stops taking a slot at the head of every batch, so
 * one bad event cannot hold up everything queued behind it.
 */
const MAX_FLUSH_ATTEMPTS = 5;

/**
 * A parked row is not given up on: a parked sale that is never sent is cash
 * in the drawer with no sale behind it. Each one is sent again by itself this
 * long after it last failed, and straight away when a flush asks for it (the
 * page loading, the till coming back online, Send again in the sync log).
 * By itself, so a request the server refuses whole cannot take the rows that
 * were parked alongside it down too.
 */
const PARKED_RETRY_MS = 5 * 60 * 1000;
const PARKED_RETRIES_PER_FLUSH = 25;

/**
 * The only failed replies that say something about the events in the request:
 * the server read it and refused it. Any other status (signed out, not
 * allowed on this till, rate limited, a 5xx during a deploy) is about the
 * session or the server, and the same events go through once that is put
 * right.
 */
const REFUSED_REQUEST_STATUSES = new Set([400, 413, 422]);

/**
 * Event types this till no longer sends. A device that ran an older build can
 * still have them sitting in its IndexedDB outbox, and the server has no
 * handler for them, so they are dropped when the outbox is read back rather
 * than replayed until the operator notices.
 */
const RETIRED_EVENT_TYPES = new Set([
    'order.table_set',
    'cart.line_seat_set',
    'order.service_mode_set',
    'order.delivery_address_updated',
    'order.sales_channel_set',
]);

/**
 * Ack statuses that mean "the server will never accept this event" — an event
 * type it does not know, or one it refuses outright. Same treatment as a
 * retired type: drop the row instead of retrying it forever.
 */
const UNSUPPORTED_ACK_STATUSES = new Set([
    'unknown_event_type',
    'unsupported',
    'unsupported_event_type',
    'rejected',
    'ignored',
]);

function isUnsupportedAck(ack) {
    if (!ack) return false;
    if (UNSUPPORTED_ACK_STATUSES.has(String(ack.status ?? ''))) return true;
    // Some servers answer with a plain error ack and say why in the text.
    const reason = `${ack.code ?? ''} ${ack.error ?? ''}`.toLowerCase();
    return reason.includes('unknown event type')
        || reason.includes('unknown_event_type')
        || reason.includes('unsupported event type')
        || reason.includes('unsupported_event_type');
}

/**
 * Owner-mode sync client. Outbox + pull cursor are persisted to IndexedDB so
 * events survive page reload, browser crash, or PWA eviction — a tap that
 * produced a queued `cart.line_added` event always reaches the server, and
 * the next pull resumes from the right slot in the change log instead of
 * re-applying everything from cursor 0. Cart UI state itself is persisted
 * by `persistCart.js`.
 */
/**
 * @param {Object} options
 * @param {string} options.bootstrapUrl
 * @param {string} options.syncUrl
 * @param {string} options.pullUrl
 * @param {(conflicts: Array<Object>) => void} [options.onConflicts]
 *   Invoked synchronously after every flush that produced conflict acks.
 *   Receives the conflict ack rows enriched with the original event row
 *   so the consumer can show meaningful UI ("hold #123 was already
 *   finalised", etc.) without re-walking the outbox.
 * @param {(acks: Array<Object>) => void} [options.onAcks]
 *   Invoked after every flush with the raw ack list. Used to feed
 *   server-assigned sale ids into the offline order-number tracker, even
 *   for background flushes the checkout flow never sees.
 * @param {(pending: number) => void} [options.onFlushed]
 *   Invoked when a flush finishes, sent or failed, with how many events are
 *   still queued, so the pending count on screen follows background flushes.
 */
export function createSyncClient({ bootstrapUrl, syncUrl, pullUrl, onConflicts, onAcks, onFlushed }) {
    let clientId = ensureClientId();
    let deviceId = clientId; // owner-mode: one cashier = one device
    let pullCursor = 0;
    let pullCursorPersistTimer = null;

    function setCursor(next) {
        if (typeof next !== 'number' || next <= pullCursor) return;
        pullCursor = next;
        // Debounce IDB writes — many flush/pull cycles can fire in quick
        // succession; we only need eventual durability of the latest cursor.
        if (pullCursorPersistTimer) return;
        pullCursorPersistTimer = setTimeout(() => {
            pullCursorPersistTimer = null;
            metaStore.put(META_PULL_CURSOR, pullCursor).catch(() => {});
        }, 250);
    }

    const outbox = [];
    let sequenceNo = 0;
    let hydrated = false;
    let hydratePromise = null;

    function persist(row) {
        // Fire and forget. Persistence failure must not break the in-memory
        // flow; the row still flushes from RAM on the next sync.
        outboxStore.put(row).catch(() => {});
    }

    function dropPersisted(eventIds) {
        if (!eventIds.length) return;
        outboxStore.deleteMany(eventIds).catch(() => {});
    }

    async function hydrateFromIdb() {
        if (hydrated) return;
        if (hydratePromise) return hydratePromise;
        hydratePromise = (async () => {
            const [rows, savedCursor] = await Promise.all([
                outboxStore.getAll(),
                metaStore.get(META_PULL_CURSOR),
            ]);
            if (Array.isArray(rows) && rows.length > 0) {
                rows.sort((a, b) => (a.sequence_no ?? 0) - (b.sequence_no ?? 0));
                const retired = rows.filter((r) => RETIRED_EVENT_TYPES.has(String(r?.event_type ?? '')));
                const live = retired.length > 0
                    ? rows.filter((r) => !RETIRED_EVENT_TYPES.has(String(r?.event_type ?? '')))
                    : rows;
                if (retired.length > 0) {
                    outboxStore.deleteMany(retired.map((r) => r.event_id)).catch(() => {});
                }
                outbox.splice(0, outbox.length, ...live);
                sequenceNo = rows.reduce((max, r) => Math.max(max, r.sequence_no ?? 0), 0);
            }
            if (typeof savedCursor === 'number' && savedCursor > pullCursor) {
                pullCursor = savedCursor;
            }
            hydrated = true;
        })();
        return hydratePromise;
    }

    function getCursor() {
        return pullCursor;
    }

    /** One more failed attempt for `row`; the fifth parks it until its next turn. */
    function countFailure(row, message) {
        row.attempts = (row.attempts || 0) + 1;
        row.last_error = message;
        if (row.attempts >= MAX_FLUSH_ATTEMPTS) {
            row.retry_after = Date.now() + PARKED_RETRY_MS;
        }
        persist(row);
    }

    /** One /sync request for `batch`: settles what the server answered for. */
    async function sendBatch(batch) {
        // After draining `batch`, the device's pending count is the remaining
        // outbox depth. We pass that to the server so the offline-device row
        // (and the /pos/settings/registers health pill) reflects current state.
        const remainingAfter = Math.max(0, outbox.length - batch.length);
        let res;
        try {
            res = await postJson(syncUrl, {
                client: clientId,
                device_id: deviceId,
                events: batch,
                pending_outbox_count: remainingAfter,
                // What this tablet's clock reads now. A queued sale's
                // occurred_at comes off the same clock, so the server can
                // tell when it was rung up by its own clock and match the
                // manager's approval that went with it.
                sent_at: new Date().toISOString(),
            });
        } catch (err) {
            // A request the server read and refused means these events are
            // the problem — count an attempt against each so a poison event
            // parks after MAX_FLUSH_ATTEMPTS instead of blocking everything
            // behind it. Nothing else counts: a dropped connection, an
            // expired sign-in or a 5xx during a deploy is not the events'
            // fault, and counting those parked every queued sale within a
            // few taps of the cart.
            if (err && REFUSED_REQUEST_STATUSES.has(err.status)) {
                const message = err.message || `sync failed with ${err.status}`;
                for (const row of batch) countFailure(row, message);
            }
            throw err;
        }
        const acks = Array.isArray(res?.acks) ? res.acks : [];
        if (onAcks && acks.length > 0) {
            try { onAcks(acks); } catch (_e) { /* never let UI break sync */ }
        }
        // Snapshot conflict acks BEFORE we splice the rows out of the
        // outbox, so the consumer callback can include the original
        // event_type + payload in the surface ("kiosk hold #123 was
        // already finalised" beats "sync conflict on event abc-123").
        const conflictsForCallback = [];
        if (onConflicts) {
            const conflictAckList = acks.filter((a) => a.status === 'conflict');
            if (conflictAckList.length > 0) {
                const rowsById = new Map(outbox.map((r) => [r.event_id, r]));
                for (const ack of conflictAckList) {
                    const row = rowsById.get(ack.event_id);
                    conflictsForCallback.push({
                        ...ack,
                        event_type: row?.event_type ?? null,
                        payload: row?.payload ?? null,
                    });
                }
            }
        }
        // Drop applied + duplicate + conflict acks from the outbox. Conflict
        // acks are server-recorded — replaying the same payload will keep
        // failing, so keeping them on the device just inflates pending count.
        // An event the server cannot handle at all (an event type it does
        // not know) goes the same way: it will never apply, so it is
        // dropped rather than left to block the queue.
        const settledIds = new Set(acks
            .filter((a) => ['applied', 'duplicate', 'conflict'].includes(a.status) || isUnsupportedAck(a))
            .map((a) => a.event_id));
        const settledList = [];
        for (let i = outbox.length - 1; i >= 0; i--) {
            if (settledIds.has(outbox[i].event_id)) {
                settledList.push(outbox[i].event_id);
                outbox.splice(i, 1);
            }
        }
        dropPersisted(settledList);
        if (onConflicts && conflictsForCallback.length > 0) {
            try { onConflicts(conflictsForCallback); } catch (_e) { /* never let UI break sync */ }
        }
        // Track attempts on error-acked rows so callers can surface "stuck"
        // events and operators can intervene.
        const errorById = new Map(acks.filter((a) => a.status === 'error' && !isUnsupportedAck(a)).map((a) => [a.event_id, a.error || 'sync error']));
        for (const row of outbox) {
            if (errorById.has(row.event_id)) {
                countFailure(row, errorById.get(row.event_id));
            }
        }
        if (typeof res?.next_cursor === 'number') {
            setCursor(res.next_cursor);
        }
        return res;
    }

    let flushInFlight = null;
    let retryParkedNow = false;

    /**
     * Send everything that is waiting, a batch at a time, until nothing is
     * left to send. Each row goes once per run: one the server answered with
     * an error waits for the next flush rather than using up its attempts in
     * a loop. Parked rows whose turn has come go last, one request each.
     * Returns the last reply with the acks of every batch.
     */
    async function drain() {
        // Wait a tick so `flushInFlight` is set before the first row is read.
        await null;
        try {
            const sent = new Set();
            const acks = [];
            let last = null;
            let anySent = false;
            let parkedSent = 0;
            for (;;) {
                // Parked rows are skipped so the rest of the queue keeps moving.
                const batch = outbox
                    .filter((r) => (r.attempts || 0) < MAX_FLUSH_ATTEMPTS && !sent.has(r.event_id))
                    .slice(0, FLUSH_BATCH_SIZE);
                if (batch.length > 0) {
                    for (const row of batch) sent.add(row.event_id);
                    try {
                        last = await sendBatch(batch);
                    } catch (err) {
                        // The acks already collected still have to reach the
                        // caller, so only a failure on the first batch throws.
                        // The rows left behind stay queued for the next flush.
                        if (!anySent) throw err;
                        break;
                    }
                    anySent = true;
                    if (Array.isArray(last?.acks)) acks.push(...last.acks);
                    continue;
                }
                if (parkedSent >= PARKED_RETRIES_PER_FLUSH) break;
                // A row parked by a build that never retried has no
                // retry_after, so it goes on the first flush after this loads.
                const now = Date.now();
                const parked = outbox.find((r) => (r.attempts || 0) >= MAX_FLUSH_ATTEMPTS
                    && !sent.has(r.event_id)
                    && (retryParkedNow || (r.retry_after || 0) <= now));
                if (!parked) break;
                sent.add(parked.event_id);
                parkedSent += 1;
                try {
                    const res = await sendBatch([parked]);
                    anySent = true;
                    if (!last) last = res;
                    if (Array.isArray(res?.acks)) acks.push(...res.acks);
                } catch (err) {
                    // Refused again: it has been counted, try the next one.
                    // Anything else is the connection or the server, so the
                    // rest wait for the next flush, and this row goes to the
                    // back so it cannot keep the others from their turn.
                    // Never thrown: the rows the caller queued were sent above.
                    if (!REFUSED_REQUEST_STATUSES.has(err?.status)) {
                        parked.retry_after = Date.now() + PARKED_RETRY_MS;
                        persist(parked);
                        break;
                    }
                }
            }
            return { ...(last || {}), acks, next_cursor: pullCursor };
        } finally {
            // Cleared in the same tick as the last look at the outbox, so a
            // row queued after it starts a new run instead of joining this
            // finished one.
            flushInFlight = null;
            retryParkedNow = false;
            if (onFlushed) {
                try { onFlushed(outbox.length); } catch (_e) { /* never let UI break sync */ }
            }
        }
    }

    return {
        getClientId: () => clientId,
        getDeviceId: () => deviceId,
        hydrate: hydrateFromIdb,

        async bootstrap(lastCursor = 0, deviceLabel = '') {
            const res = await postJson(bootstrapUrl, {
                client: clientId,
                device_id: deviceId,
                device_label: deviceLabel || undefined,
                last_cursor: lastCursor,
            });
            if (res?.snapshot?.cursor) {
                setCursor(res.snapshot.cursor);
            }
            return res;
        },

        /**
         * Enqueue an event in the in-memory outbox.
         * Returns the assigned event_id so optimistic UI can correlate acks.
         *
         * @param {string} eventType
         * @param {Object} payload
         */
        enqueue(eventType, payload) {
            const eventId = (typeof crypto !== 'undefined' && crypto.randomUUID)
                ? crypto.randomUUID()
                : `${Date.now()}-${Math.random().toString(36).slice(2, 10)}`;
            sequenceNo += 1;
            const row = {
                event_id: eventId,
                event_type: eventType,
                sequence_no: sequenceNo,
                created_at: new Date().toISOString(),
                payload,
                attempts: 0,
            };
            outbox.push(row);
            persist(row);
            return eventId;
        },

        pendingCount() {
            return outbox.length;
        },

        /** How many queued events of one type are still waiting to be sent. */
        pendingCountOf(eventType) {
            return outbox.filter((r) => r.event_type === eventType).length;
        },

        /** Whether this event is still in the outbox (not yet settled). */
        isQueued(eventId) {
            return outbox.some((r) => r.event_id === eventId);
        },

        /** Rows with attempts >= threshold — events the device couldn't sync
         *  through and are now "stuck" until an operator intervenes. */
        stuckRows(threshold = 3) {
            return outbox
                .filter((r) => (r.attempts || 0) >= threshold)
                .map((r) => ({
                    event_id: r.event_id,
                    event_type: r.event_type,
                    attempts: r.attempts || 0,
                    last_error: r.last_error || null,
                    created_at: r.created_at,
                    payload: r.payload,
                }));
        },

        /** Drop a single event from both RAM and IDB. Used by the sync log
         *  when an operator decides a stuck event isn't worth retrying. */
        async discardEvent(eventId) {
            if (!eventId) return false;
            for (let i = outbox.length - 1; i >= 0; i--) {
                if (outbox[i].event_id === eventId) {
                    outbox.splice(i, 1);
                    break;
                }
            }
            await outboxStore.delete(eventId);
            return true;
        },

        /**
         * Flush the outbox. Only one runs at a time: a call made while one
         * is under way joins it, and that run also sends whatever was queued
         * in the meantime, so the same rows never go out twice at once.
         *
         * @param {{retryParked?: boolean}} [options]
         *   retryParked sends every parked row now instead of when its turn
         *   comes round.
         */
        flush({ retryParked = false } = {}) {
            if (retryParked) retryParkedNow = true;
            if (!flushInFlight) flushInFlight = drain();
            return flushInFlight;
        },

        getAckByEventId(acks, eventId) {
            if (!Array.isArray(acks) || !eventId) return null;
            return acks.find((a) => a.event_id === eventId) || null;
        },

        /**
         * Lightweight ping that bumps `pos_offline_devices.last_seen_at` on the
         * server so the device row stays "live" while the cashier is on the
         * page. Used by the React POS heartbeat — separate from `flush()`
         * because flush short-circuits on an empty outbox (we don't want to
         * round-trip just because there's data, but we DO want to round-trip
         * to keep the row warm).
         */
        async heartbeat() {
            try {
                const res = await postJson(syncUrl, {
                    client: clientId,
                    device_id: deviceId,
                    events: [],
                    pending_outbox_count: outbox.length,
                });
                if (typeof res?.next_cursor === 'number') {
                    setCursor(res.next_cursor);
                }
                return res;
            } catch (_e) {
                return null;
            }
        },

        async pull() {
            const res = await getJson(`${pullUrl}?cursor=${pullCursor}&client=${encodeURIComponent(clientId)}&device_id=${encodeURIComponent(deviceId)}`);
            if (typeof res?.next_cursor === 'number') {
                setCursor(res.next_cursor);
            }
            return res;
        },

        getCursor,
    };
}
