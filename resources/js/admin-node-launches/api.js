export class LaunchApiError extends Error {
    constructor(message, { status = 0, payload = null } = {}) {
        super(message);
        this.name = 'LaunchApiError';
        this.status = status;
        this.payload = payload;
    }
}

const csrfToken = (fallback) => (
    document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || fallback || ''
);

const parseBody = async (response) => {
    const text = await response.text();
    if (!text) {
        return null;
    }
    try {
        return JSON.parse(text);
    } catch {
        return null;
    }
};

export const fetchJson = async (url, { signal } = {}) => {
    const response = await fetch(url, {
        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        credentials: 'same-origin',
        signal,
    });
    const body = await parseBody(response);
    if (!response.ok) {
        throw new LaunchApiError(body?.message || `Request failed (HTTP ${response.status}).`, {
            status: response.status,
            payload: body,
        });
    }
    return body;
};

export const postJson = async (url, { csrf, data } = {}) => {
    const response = await fetch(url, {
        method: 'POST',
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-CSRF-TOKEN': csrfToken(csrf),
        },
        credentials: 'same-origin',
        body: JSON.stringify(data ?? {}),
    });
    const body = await parseBody(response);
    if (!response.ok) {
        const message = response.status === 419
            ? 'Your session expired. Reload the page and try again.'
            : body?.message || `Request failed (HTTP ${response.status}).`;
        throw new LaunchApiError(message, { status: response.status, payload: body });
    }
    return body;
};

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
    const ok = document.execCommand('copy');
    document.body.removeChild(area);
    return ok;
};
