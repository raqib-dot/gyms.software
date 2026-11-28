// @ts-check

const CLIENT_KEY_PREFIX = 'pos.register.client.';

export function newUuid() {
    if (typeof crypto !== 'undefined' && crypto.randomUUID) {
        return crypto.randomUUID();
    }
    return `${Date.now()}-${Math.random().toString(36).slice(2, 14)}`;
}

/**
 * Stable per-browser client id. Lives in localStorage, scoped by the
 * window's URL pathname so multiple registers on the same machine get
 * different ids and outbox flows don't cross.
 */
export function ensureClientId() {
    let key = CLIENT_KEY_PREFIX + (typeof location !== 'undefined' ? location.pathname : 'default');
    try {
        if (typeof localStorage !== 'undefined') {
            let id = localStorage.getItem(key);
            if (!id) {
                id = newUuid();
                localStorage.setItem(key, id);
            }
            return id;
        }
    } catch (_e) {
        // ignore
    }
    return newUuid();
}

export function buildLocalLineId() {
    return `ll_${newUuid()}`;
}

/**
 * Per-TAB session instance id. Unlike `ensureClientId` (per-browser,
 * localStorage-scoped — represents a "device"), this one is scoped to
 * the current tab via sessionStorage so two tabs in the same browser
 * look like two distinct sessions to the server. Drives the active-
 * session presence + takeover flow.
 */
const SESSION_INSTANCE_KEY = 'pos.register.session.instance';
export function ensureSessionInstanceId() {
    try {
        if (typeof sessionStorage !== 'undefined') {
            let id = sessionStorage.getItem(SESSION_INSTANCE_KEY);
            if (!id) {
                id = `tab_${newUuid()}`;
                sessionStorage.setItem(SESSION_INSTANCE_KEY, id);
            }
            return id;
        }
    } catch (_e) {
        // ignore — fall through to per-load
    }
    // Last-resort: per-load random id. Won't survive a soft refresh,
    // but does still solve the multi-tab case for browsers that block
    // sessionStorage.
    if (!globalThis.__POS_SESSION_INSTANCE_ID__) {
        globalThis.__POS_SESSION_INSTANCE_ID__ = `tab_${newUuid()}`;
    }
    return globalThis.__POS_SESSION_INSTANCE_ID__;
}

export function buildCartId() {
    return `cart_${newUuid()}`;
}
