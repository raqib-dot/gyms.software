const csrfToken = () => document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';

const cleanParams = (params = {}) => Object.fromEntries(
    Object.entries(params).filter(([, value]) => value !== null && value !== undefined && value !== ''),
);

export const buildQueryString = (params = {}) => {
    const query = new URLSearchParams();

    Object.entries(cleanParams(params)).forEach(([key, value]) => {
        query.set(key, String(value));
    });

    return query.toString();
};

export const withQuery = (url, params = {}) => {
    const query = buildQueryString(params);

    return query ? `${url}${url.includes('?') ? '&' : '?'}${query}` : url;
};

const readMessage = (data, response) => {
    const errors = data?.errors ? Object.values(data.errors).flat().join(' ') : '';

    return errors || data?.message || `Request failed with ${response.status}`;
};

export const fetchJson = async (url, params, signal) => {
    const response = await window.fetch(withQuery(url, params), {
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

export const submitAction = async (url, body = {}) => {
    const response = await window.fetch(url, {
        method: 'POST',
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
        const error = new Error(readMessage(data, response));
        error.fields = data?.errors ?? {};
        throw error;
    }

    return data;
};

/**
 * Keeps the address bar in step with the table, so a reload or a shared link
 * lands on the same filters.
 */
export const syncUrl = (indexUrl, filters) => {
    const query = buildQueryString({
        ...filters,
        sort: filters.sort === 'newest' ? '' : filters.sort,
        page: filters.page === 1 ? '' : filters.page,
    });

    window.history.replaceState({}, '', query ? `${indexUrl}?${query}` : indexUrl);
};
