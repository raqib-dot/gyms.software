// @ts-check

/**
 * localStorage-backed cache for the bootstrap snapshot. Lets the React POS
 * paint the cart + product grid instantly on repeat visits while a fresh
 * snapshot is fetched in the background ("stale-while-revalidate").
 *
 * Keyed per register so different tills on the same device don't pollute
 * each other.
 */
// The key carries a version. Bump it whenever the snapshot shape changes so
// a till that cached the previous shape paints nothing from cache instead of
// painting stale rows the catalog no longer understands.
//
// v1 — first gym till release.
// v2 — money contract change: a product row's `unit_price` became the
//      product's OWN price (the shelf price when the tax is inside it) rather
//      than a net one, `price_includes_tax` became the product's real flag,
//      and `member_price` is published in the same money as `unit_price`. A v1
//      row painted through the new engine rings three GBP 34.99 tubs at
//      GBP 104.98 and the server then refuses the sale.
const KEY_PREFIX = 'gym.pos.register.snapshot.v2.';
const MAX_AGE_MS = 24 * 60 * 60 * 1000;     // 24h — stale after this anyway
const MAX_BYTES = 1.5 * 1024 * 1024;        // soft cap, larger snapshots skip caching

function key(registerId) {
    return `${KEY_PREFIX}${registerId || 'none'}`;
}

export function readSnapshotCache(registerId) {
    if (!registerId || typeof localStorage === 'undefined') return null;
    try {
        const raw = localStorage.getItem(key(registerId));
        if (!raw) return null;
        const parsed = JSON.parse(raw);
        if (!parsed || typeof parsed !== 'object') return null;
        const age = Date.now() - Number(parsed.savedAt || 0);
        if (!Number.isFinite(age) || age > MAX_AGE_MS) {
            localStorage.removeItem(key(registerId));
            return null;
        }
        return parsed.snapshot || null;
    } catch (_e) {
        return null;
    }
}

export function writeSnapshotCache(registerId, snapshot) {
    if (!registerId || !snapshot || typeof localStorage === 'undefined') return;
    try {
        const payload = JSON.stringify({ savedAt: Date.now(), snapshot });
        if (payload.length > MAX_BYTES) {
            // Skip caching huge catalogs — localStorage quota varies and we
            // don't want to evict the user's other state to fit one snapshot.
            return;
        }
        localStorage.setItem(key(registerId), payload);
    } catch (_e) {
        // QuotaExceededError or private-mode block — fall back to no cache.
    }
}

export function clearSnapshotCache(registerId) {
    if (!registerId || typeof localStorage === 'undefined') return;
    try {
        localStorage.removeItem(key(registerId));
    } catch (_e) { /* ignore */ }
}
