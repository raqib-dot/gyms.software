// @ts-check

/**
 * Tiny IndexedDB helper scoped to the React register. Two stores:
 *   - `outbox`     keyPath:event_id    pending sync events (sale.checkout,
 *                  cart.line_*, etc.) that survive reload so a cashier never
 *                  loses a tap because they refreshed or the kiosk PWA was
 *                  evicted from memory.
 *   - `cart_state` keyPath:cart_key    JSON blobs of "the current cart"
 *                  (one per register/device pair) so an in-progress sale
 *                  hydrates on next boot.
 *
 * Why a hand-rolled wrapper over Dexie: bundle stays lean and the engine
 * already exists in pos-offline-engine.js but is wired to the kiosk flow;
 * the React register only needs these two narrow stores, not the engine's
 * snapshot + conflict + pull machinery.
 */

const DB_NAME = 'pos-register';
const DB_VERSION = 2;
const STORE_OUTBOX = 'outbox';
const STORE_CART = 'cart_state';
const STORE_META = 'sync_meta';  // pull_cursor, last_sync_at, etc.

let dbPromise = null;

function openDb() {
    if (dbPromise) return dbPromise;
    if (typeof indexedDB === 'undefined') {
        // SSR / very old browser — fall back to in-memory. Callers swallow.
        dbPromise = Promise.reject(new Error('IndexedDB not available'));
        return dbPromise;
    }
    dbPromise = new Promise((resolve, reject) => {
        const req = indexedDB.open(DB_NAME, DB_VERSION);
        req.onupgradeneeded = () => {
            const db = req.result;
            if (!db.objectStoreNames.contains(STORE_OUTBOX)) {
                const store = db.createObjectStore(STORE_OUTBOX, { keyPath: 'event_id' });
                store.createIndex('sequence_no', 'sequence_no', { unique: false });
            }
            if (!db.objectStoreNames.contains(STORE_CART)) {
                db.createObjectStore(STORE_CART, { keyPath: 'cart_key' });
            }
            if (!db.objectStoreNames.contains(STORE_META)) {
                db.createObjectStore(STORE_META, { keyPath: 'key' });
            }
        };
        req.onsuccess = () => resolve(req.result);
        req.onerror = () => reject(req.error);
        req.onblocked = () => reject(new Error('IndexedDB open blocked by another tab'));
    });
    return dbPromise;
}

function tx(storeName, mode, fn) {
    return openDb().then((db) => new Promise((resolve, reject) => {
        const transaction = db.transaction(storeName, mode);
        const store = transaction.objectStore(storeName);
        let result;
        try {
            result = fn(store);
        } catch (err) {
            reject(err);
            return;
        }
        transaction.oncomplete = () => resolve(result);
        transaction.onerror = () => reject(transaction.error);
        transaction.onabort = () => reject(transaction.error || new Error('IDB transaction aborted'));
    }));
}

function reqAsPromise(request) {
    return new Promise((resolve, reject) => {
        request.onsuccess = () => resolve(request.result);
        request.onerror = () => reject(request.error);
    });
}

export const outboxStore = {
    async getAll() {
        try {
            return await tx(STORE_OUTBOX, 'readonly', (store) => {
                return reqAsPromise(store.getAll());
            });
        } catch (_err) {
            return [];
        }
    },
    async put(row) {
        try {
            await tx(STORE_OUTBOX, 'readwrite', (store) => store.put(row));
        } catch (_err) { /* best effort */ }
    },
    async putMany(rows) {
        if (!rows?.length) return;
        try {
            await tx(STORE_OUTBOX, 'readwrite', (store) => {
                for (const row of rows) store.put(row);
            });
        } catch (_err) { /* best effort */ }
    },
    async delete(eventId) {
        try {
            await tx(STORE_OUTBOX, 'readwrite', (store) => store.delete(eventId));
        } catch (_err) { /* best effort */ }
    },
    async deleteMany(eventIds) {
        if (!eventIds?.length) return;
        try {
            await tx(STORE_OUTBOX, 'readwrite', (store) => {
                for (const id of eventIds) store.delete(id);
            });
        } catch (_err) { /* best effort */ }
    },
    async clear() {
        try {
            await tx(STORE_OUTBOX, 'readwrite', (store) => store.clear());
        } catch (_err) { /* best effort */ }
    },
};

export const metaStore = {
    async get(key) {
        try {
            const row = await tx(STORE_META, 'readonly', (store) => reqAsPromise(store.get(key)));
            return row?.value ?? null;
        } catch (_err) {
            return null;
        }
    },
    async put(key, value) {
        try {
            await tx(STORE_META, 'readwrite', (store) => store.put({ key, value, saved_at: Date.now() }));
        } catch (_err) { /* best effort */ }
    },
};

export const cartStore = {
    async get(cartKey) {
        try {
            return await tx(STORE_CART, 'readonly', (store) => {
                return reqAsPromise(store.get(cartKey));
            });
        } catch (_err) {
            return null;
        }
    },
    async put(cartKey, payload) {
        try {
            await tx(STORE_CART, 'readwrite', (store) => store.put({
                cart_key: cartKey,
                saved_at: Date.now(),
                payload,
            }));
        } catch (_err) { /* best effort */ }
    },
    async delete(cartKey) {
        try {
            await tx(STORE_CART, 'readwrite', (store) => store.delete(cartKey));
        } catch (_err) { /* best effort */ }
    },
};
