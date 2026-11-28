const csrfToken = () => document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';

const readMessage = (data, response) => {
    const errors = data?.errors ? Object.values(data.errors).flat().join(' ') : '';

    return errors || data?.message || `Request failed with ${response.status}`;
};

const request = async (url, { method = 'GET', signal } = {}) => {
    if (!url) {
        throw new Error('That action is not available on this page.');
    }

    const response = await window.fetch(url, {
        method,
        credentials: 'same-origin',
        signal,
        headers: {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            ...(method === 'GET' ? {} : { 'X-CSRF-TOKEN': csrfToken() }),
        },
    });

    const data = await response.json().catch(() => ({}));

    if (!response.ok) {
        throw new Error(readMessage(data, response));
    }

    return data;
};

export const runHealthCheck = (url) => request(url, { method: 'POST' });

export const refreshCachedFigures = (url) => request(url, { method: 'POST' });

export const fetchActivity = (url, signal) => request(url, { signal });
