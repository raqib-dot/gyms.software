const csrfToken = (fallback = '') => (
    document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || fallback
);

export class ServerNodeApiError extends Error {
    constructor(message, { status = 0, errors = {}, payload = null } = {}) {
        super(message);
        this.name = 'ServerNodeApiError';
        this.status = status;
        this.errors = errors;
        this.payload = payload;
    }
}

/**
 * JSON round-trip to a Laravel route. Resolves with the parsed body, rejects with
 * ServerNodeApiError carrying { status, errors } so callers can map 422s onto fields.
 */
export async function requestJson(url, { method = 'GET', data, csrf, signal } = {}) {
    const headers = {
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
        'X-CSRF-TOKEN': csrfToken(csrf),
    };
    const init = { method, headers, credentials: 'same-origin', signal };
    if (data !== undefined) {
        headers['Content-Type'] = 'application/json';
        init.body = JSON.stringify(data);
    }

    const response = await fetch(url, init);
    let body = null;
    try {
        body = await response.json();
    } catch {
        body = null;
    }

    if (!response.ok) {
        const message = body?.message
            || (response.status === 419 ? 'Your session expired. Reload the page and try again.' : `Request failed (HTTP ${response.status}).`);
        throw new ServerNodeApiError(message, {
            status: response.status,
            errors: body?.errors || {},
            payload: body,
        });
    }

    return body;
}

export const updateServerNode = (url, data, csrf) => requestJson(url, { method: 'PUT', data, csrf });

export const copyText = async (text) => {
    if (navigator.clipboard?.writeText) {
        await navigator.clipboard.writeText(text);
        return true;
    }
    const area = document.createElement('textarea');
    area.value = text;
    area.setAttribute('readonly', '');
    area.style.position = 'fixed';
    area.style.opacity = '0';
    document.body.appendChild(area);
    area.select();
    let ok = false;
    try {
        ok = document.execCommand('copy');
    } finally {
        area.remove();
    }
    return ok;
};
