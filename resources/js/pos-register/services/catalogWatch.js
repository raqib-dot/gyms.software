// @ts-check
import { getJson } from './api.js';
import { writeSnapshotCache } from './snapshotCache.js';

/**
 * Keeps an open till's catalogue current.
 *
 * The till fetches its products and membership plans once, at boot. Without
 * this a till opened in the morning sells the morning's prices all day: a plan
 * the owner adds at lunchtime never appears, and one they take off sale keeps
 * selling until somebody reloads the page.
 *
 * checkCatalogVersion() asks the server for a short stamp of what the till
 * sells. When the stamp is not the one the catalogue slice is holding, it
 * fetches the snapshot again and applies it the same way boot does. The stamp
 * costs the server two aggregates and one small select, so it is asked often;
 * the snapshot is only fetched when something has actually changed.
 *
 * Best-effort throughout: offline, a 419 or a timeout leaves the catalogue the
 * till already has, and the next tick tries again.
 */

/** How often an open, visible till asks. */
export const CATALOG_WATCH_INTERVAL_MS = 10000;

let inFlight = false;

/**
 * @param {() => any} getState  zustand-style getter, e.g. `useStore.getState`
 * @returns {Promise<boolean>} true when a fresh catalogue was applied
 */
export async function checkCatalogVersion(getState) {
    if (inFlight) return false;
    if (typeof navigator !== 'undefined' && navigator.onLine === false) return false;

    const state = getState?.();
    const registerId = state?.bootstrap?.config?.registerId;
    const sync = state?.offline?.syncClient;
    // Nothing to compare against until the boot snapshot has landed.
    if (!registerId || !sync?.bootstrap || !state?.catalog?.ready) return false;

    inFlight = true;
    try {
        const res = await getJson(`/pos/register/${registerId}/catalog-version`);
        const live = String(res?.catalog_version ?? '');
        if (!live || live === String(getState()?.catalog?.catalogVersion ?? '')) return false;

        const cursor = typeof sync.getCursor === 'function' ? sync.getCursor() : 0;
        const fresh = await sync.bootstrap(cursor);
        const snapshot = fresh?.snapshot;
        if (!snapshot || !Array.isArray(snapshot.products)) return false;

        const after = getState();
        after?.catalog?.applySnapshot?.(snapshot);
        // The snapshot carries its own stamp. Hold the polled one if it somehow
        // did not, so one odd answer cannot turn into a re-fetch every tick.
        if (!snapshot.catalog_version) after?.catalog?.setCatalogVersion?.(live);
        writeSnapshotCache(registerId, snapshot);
        return true;
    } catch (_e) {
        return false;
    } finally {
        inFlight = false;
    }
}
