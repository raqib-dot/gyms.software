// @ts-check
import { cartStore } from './posIdb.js';

/**
 * Persist the active cart UI state to IndexedDB so an in-progress sale
 * survives a refresh / browser kill / PWA eviction.
 *
 * This is **separate from the outbox** — outbox events are the audit log
 * the server replays for parity with the kiosk offline engine, and the cart
 * blob is what the cashier sees in the UI. They drift back into agreement
 * on next bootstrap because the cashier's actions are deterministic.
 *
 * Keyed by `gym-register:v1:<id>` so two cashiers on the same browser profile
 * but different registers do not collide. The `v1` is the shape of the blob
 * below: bump it whenever a field is added or removed, so a till that ran an
 * older build reads nothing instead of restoring fields the cart no longer
 * understands.
 */

// v2 — a cart line now carries `priceIncludesTax` (whether `unitPrice` already
// has the tax inside it) and the member-pricing fields the totals selector
// prices a member's basket from. A v1 line restores with neither, which prices
// a tax-inclusive line as a net one and charges a member the walk-in price.
const CART_KEY_VERSION = 'v2';

/** @param {string|number} registerId */
function cartKeyFor(registerId) {
    return `gym-register:${CART_KEY_VERSION}:${registerId}`;
}

/**
 * The only fields that survive a save/restore round trip. Anything else in a
 * stored blob is ignored on the way back in.
 */
const PERSISTED_FIELDS = [
    'cartId',
    'lines',
    'discount',
    'orderNoteDraft',
    'salesChannelCode',
    'holdSaleId',
    'holdId',
    'holdSourceType',
    'holdExternalReference',
    'holdPaymentStatus',
    // Added without a version bump, like the ones below: an older blob has
    // neither key and restores with nothing to check a kiosk order against,
    // which is how that build treated it.
    'holdOrderPlanId',
    'holdOrderTotal',
    // Added without a version bump for the same reason as renewMembershipId:
    // an older blob has no key and restores as "no note", which is right.
    'heldDiscountNotice',
    'customerId',
    'customerSummary',
    // Added without bumping CART_KEY_VERSION on purpose. The version guards
    // against a stored blob being MISREAD, and a v2 blob simply has no key
    // here, which restores as "not a renewal" — correct, because no cart
    // written by a build without this field could have been one. Bumping
    // would have thrown away every in-progress sale on deploy for nothing.
    'renewMembershipId',
];

const SAVE_DEBOUNCE_MS = 300;

let timer = null;
let lastSnapshot = '';

/** @param {Object} cartState  Plain serializable cart slice fields */
function snapshotFromState(cartState) {
    if (!cartState) return null;
    return {
        cartId: cartState.cartId,
        lines: cartState.lines || [],
        discount: cartState.discount || { type: 'none', value: '' },
        orderNoteDraft: cartState.orderNoteDraft,
        salesChannelCode: cartState.salesChannelCode,
        holdSaleId: cartState.holdSaleId,
        holdId: cartState.holdId,
        holdSourceType: cartState.holdSourceType,
        holdExternalReference: cartState.holdExternalReference,
        holdPaymentStatus: cartState.holdPaymentStatus,
        holdOrderPlanId: cartState.holdOrderPlanId ?? null,
        holdOrderTotal: cartState.holdOrderTotal ?? null,
        heldDiscountNotice: cartState.heldDiscountNotice ?? null,
        customerId: cartState.customerId,
        customerSummary: cartState.customerSummary,
        renewMembershipId: cartState.renewMembershipId,
    };
}

/**
 * Subscribe to a Zustand store and persist the cart slice on change.
 * Returns an unsubscribe fn.
 *
 * @param {Object} store  Zustand vanilla store with subscribe/getState
 * @param {string|number} registerId
 */
export function attachCartPersistence(store, registerId) {
    if (!store || !registerId) return () => {};
    const cartKey = cartKeyFor(registerId);

    const persistNow = () => {
        const state = store.getState?.();
        const snap = snapshotFromState(state?.cart);
        if (!snap) return;
        // Avoid IDB writes when nothing material changed (mostly cursor moves).
        const serialized = JSON.stringify(snap);
        if (serialized === lastSnapshot) return;
        lastSnapshot = serialized;
        cartStore.put(cartKey, snap).catch(() => {});
    };

    const schedule = () => {
        if (timer) return;
        timer = setTimeout(() => {
            timer = null;
            persistNow();
        }, SAVE_DEBOUNCE_MS);
    };

    // subscribeWithSelector is wired into createStore() so we can target the
    // cart slice directly instead of running this listener for every store
    // change (catalog updates, terminal poll ticks, ui flags, etc.).
    const unsubscribe = store.subscribe?.(
        (state) => state.cart,
        () => schedule(),
        { equalityFn: Object.is },
    );

    // Persist immediately on tab close to ensure the very last keystroke
    // makes it to disk. `pagehide` is the cross-browser equivalent of
    // beforeunload that fires on PWA dismissal too.
    const onHide = () => {
        if (timer) {
            clearTimeout(timer);
            timer = null;
        }
        persistNow();
    };
    if (typeof window !== 'undefined') {
        window.addEventListener('pagehide', onHide);
        window.addEventListener('beforeunload', onHide);
    }

    return () => {
        if (timer) {
            clearTimeout(timer);
            timer = null;
        }
        if (typeof window !== 'undefined') {
            window.removeEventListener('pagehide', onHide);
            window.removeEventListener('beforeunload', onHide);
        }
        if (typeof unsubscribe === 'function') unsubscribe();
    };
}

/**
 * Read the saved cart for a register. Returns null if nothing persisted.
 *
 * The blob is filtered down to PERSISTED_FIELDS on the way back in, so a
 * stored payload written by another build can only ever restore fields the
 * cart still has.
 *
 * @param {string|number} registerId
 */
export async function loadPersistedCart(registerId) {
    if (!registerId) return null;
    const row = await cartStore.get(cartKeyFor(registerId));
    const payload = row?.payload;
    if (!payload || typeof payload !== 'object') return null;
    const restored = {};
    for (const field of PERSISTED_FIELDS) {
        if (payload[field] !== undefined) restored[field] = payload[field];
    }
    return Object.keys(restored).length > 0 ? restored : null;
}

/** Clear after a completed checkout so the next session starts fresh. */
export async function clearPersistedCart(registerId) {
    if (!registerId) return;
    await cartStore.delete(cartKeyFor(registerId));
    lastSnapshot = '';
}
