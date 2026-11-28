// @ts-check
import { readCsrfToken } from '../bootstrap.js';

let csrfRefreshUrl = '';
let csrfInFlight = null;
let csrfLastRefreshAt = 0;

/**
 * Called once at bootstrap with the URL of the CSRF refresh endpoint, so
 * api.js can self-heal a 419 by fetching a fresh token and retrying once.
 */
export function configureCsrfRefresh(url) {
    csrfRefreshUrl = String(url || '');
}

function readBodyAttr(name) {
    if (typeof document === 'undefined' || !document.body) return '';
    return (document.body.getAttribute(name) || '').toString().trim();
}

function safeGetStorage(key) {
    const storageKey = (key || '').toString().trim();
    if (!storageKey || typeof window === 'undefined' || !window.localStorage) return '';
    try {
        return (window.localStorage.getItem(storageKey) || '').toString().trim();
    } catch (_e) {
        return '';
    }
}

function kioskCredentialHeaders() {
    const headers = {};

    if (readBodyAttr('data-pos-kiosk-mode') === '1') {
        const kioskToken = safeGetStorage(readBodyAttr('data-pos-kiosk-token-key'));
        const kioskClient = safeGetStorage(readBodyAttr('data-pos-kiosk-client-key'));
        if (kioskToken) {
            headers['X-POS-Kiosk-Token'] = kioskToken;
        }
        if (kioskClient) {
            headers['X-POS-Kiosk-Client'] = kioskClient;
        }
    }

    return headers;
}

function writeCsrfToken(token) {
    const nextToken = (token || '').toString().trim();
    if (!nextToken) return null;

    if (typeof document !== 'undefined') {
        let meta = document.querySelector('meta[name="csrf-token"]');
        if (!meta && document.head) {
            meta = document.createElement('meta');
            meta.setAttribute('name', 'csrf-token');
            document.head.appendChild(meta);
        }
        if (meta) meta.setAttribute('content', nextToken);
        if (document.body) document.body.setAttribute('data-pos-csrf', nextToken);

        try {
            const cookieParts = [
                `XSRF-TOKEN=${encodeURIComponent(nextToken)}`,
                'Path=/',
                'SameSite=Lax',
            ];
            if (typeof location !== 'undefined' && location.protocol === 'https:') {
                cookieParts.push('Secure');
            }
            document.cookie = cookieParts.join('; ');
        } catch (_e) {
            // If the browser refuses client-side cookie writes, the meta/body
            // fallback still carries the fresh token for later requests.
        }
    }

    if (typeof window !== 'undefined' && window.livewireScriptConfig && typeof window.livewireScriptConfig === 'object') {
        window.livewireScriptConfig.csrf = nextToken;
    }

    return nextToken;
}

function adoptCsrfTokenFromPayload(payload, { allowTokenAlias = false } = {}) {
    const token = (
        payload?.csrf_token
        || (allowTokenAlias ? payload?.token : '')
        || ''
    ).toString().trim();
    return writeCsrfToken(token);
}

function csrfRefreshHeaders() {
    const headers = {
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
        ...kioskCredentialHeaders(),
    };

    return headers;
}

export async function refreshCsrfToken({ force = false } = {}) {
    if (!csrfRefreshUrl) return null;
    if (!force && csrfLastRefreshAt > 0 && Date.now() - csrfLastRefreshAt < 5000) {
        return readCsrfToken() || null;
    }
    if (csrfInFlight) return csrfInFlight;
    csrfInFlight = (async () => {
        try {
            const res = await fetch(csrfRefreshUrl, {
                method: 'GET',
                headers: csrfRefreshHeaders(),
                credentials: 'same-origin',
                cache: 'no-store',
            });
            if (!res.ok) return null;
            const payload = await res.json().catch(() => null);
            const token = adoptCsrfTokenFromPayload(payload, { allowTokenAlias: true });
            if (!token) return null;
            csrfLastRefreshAt = Date.now();
            return token;
        } catch (_e) {
            return null;
        } finally {
            csrfInFlight = null;
        }
    })();
    return csrfInFlight;
}

export function scheduleCsrfRefresh(delayMs = 0, options = {}) {
    if (!csrfRefreshUrl) return;
    const delay = Math.max(0, Number(delayMs) || 0);
    window.setTimeout(() => {
        refreshCsrfToken(options).catch(() => null);
    }, delay);
}

/**
 * Thin wrapper around fetch. Re-reads the CSRF token on every call —
 * long-lived kiosk sessions rotate it server-side, snapshotting the bootstrap
 * value would 419 after hours.
 *
 * Defense in depth on POST: includes the token via X-CSRF-TOKEN header AND as
 * `_token` in the JSON body. Laravel reads from header or `_token` request
 * input; both match the same session token. If a corporate proxy strips the
 * X-CSRF-TOKEN header, the body field still satisfies CSRF.
 *
 * @param {string} url
 * @param {RequestInit & {json?: any, signal?: AbortSignal}} init
 */
export async function requestJson(url, init = {}) {
    return _send(url, init, /* allowCsrfRetry */ true);
}

async function _send(url, init, allowCsrfRetry) {
    const headers = {
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
        ...kioskCredentialHeaders(),
        ...(init.headers || {}),
    };

    const csrf = readCsrfToken();
    if (csrf) {
        headers['X-CSRF-TOKEN'] = csrf;
        headers['X-XSRF-TOKEN'] = csrf;
    }

    let body = init.body;
    if (init.json !== undefined) {
        headers['Content-Type'] = 'application/json';
        const method = String(init.method || 'GET').toUpperCase();
        const payload = (method !== 'GET' && csrf && init.json && typeof init.json === 'object' && !Array.isArray(init.json))
            ? { ...init.json, _token: csrf }
            : init.json;
        body = JSON.stringify(payload);
    }

    const response = await fetch(url, {
        ...init,
        headers,
        body,
        credentials: 'same-origin',
        cache: 'no-store',
    });

    if (response.status === 419 && allowCsrfRetry) {
        const fresh = await refreshCsrfToken({ force: true });
        if (fresh) {
            return _send(url, init, /* allowCsrfRetry */ false);
        }
    }

    const contentType = response.headers.get('content-type') || '';
    const payload = contentType.includes('application/json')
        ? await response.json().catch(() => null)
        : null;

    adoptCsrfTokenFromPayload(payload);

    if (!response.ok) {
        const err = new Error(payload?.message || `Request failed with ${response.status}`);
        err.status = response.status;
        err.payload = payload;
        throw err;
    }

    return payload;
}

export function postJson(url, json, init = {}) {
    return requestJson(url, { ...init, method: 'POST', json });
}

export function getJson(url, init = {}) {
    return requestJson(url, { ...init, method: 'GET' });
}
