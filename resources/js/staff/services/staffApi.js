const csrfToken = () => document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';

export const withQuery = (url, params = {}) => {
    const query = new URLSearchParams();

    Object.entries(params).forEach(([key, value]) => {
        if (value === null || value === undefined || value === '') {
            return;
        }

        query.set(key, String(value));
    });

    const search = query.toString();

    return search ? `${url}${url.includes('?') ? '&' : '?'}${search}` : url;
};

const readMessage = (data, response) => {
    const errors = data?.errors ? Object.values(data.errors).flat().join(' ') : '';

    return errors || data?.message || `Request failed with ${response.status}`;
};

export const fetchJson = async (url, signal) => {
    const response = await window.fetch(url, {
        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        credentials: 'same-origin',
        signal,
    });

    const data = await response.json().catch(() => ({}));

    if (!response.ok) {
        throw new Error(readMessage(data, response));
    }

    return data;
};

/**
 * The staff routes are the same endpoints the old forms posted to. They answer
 * JSON when the request asks for it, and a redirect otherwise.
 */
export const submitAction = async (url, { method = 'POST', body = {} } = {}) => {
    const response = await window.fetch(url, {
        method,
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-CSRF-TOKEN': csrfToken(),
        },
        credentials: 'same-origin',
        body: JSON.stringify(body),
    });

    const data = await response.json().catch(() => ({}));

    if (!response.ok) {
        throw new Error(readMessage(data, response));
    }

    return data;
};
