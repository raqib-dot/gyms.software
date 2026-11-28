const csrfToken = () => document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';

const cleanParams = (params = {}) => Object.fromEntries(
    Object.entries(params).filter(([, value]) => value !== null && value !== undefined && value !== ''),
);

export const buildQueryString = (params = {}) => {
    const query = new URLSearchParams();

    Object.entries(cleanParams(params)).forEach(([key, value]) => {
        if (Array.isArray(value)) {
            value.forEach((item) => query.append(`${key}[]`, String(item)));
            return;
        }

        query.set(key, String(value));
    });

    return query.toString();
};

export const withQuery = (url, params = {}) => {
    const query = buildQueryString(params);

    return query ? `${url}${url.includes('?') ? '&' : '?'}${query}` : url;
};

const readError = async (response) => {
    try {
        const data = await response.json();
        const errors = data?.errors ? Object.values(data.errors).flat().join(' ') : '';

        return new Error(errors || data?.message || `Request failed with ${response.status}`);
    } catch {
        return new Error(`Request failed with ${response.status}`);
    }
};

export const fetchMembers = async (url, filters, signal) => {
    const response = await window.fetch(withQuery(url, filters), {
        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        credentials: 'same-origin',
        signal,
    });

    if (!response.ok) {
        throw await readError(response);
    }

    return response.json();
};

export const postBulkAction = async (url, payload) => {
    const response = await window.fetch(url, {
        method: 'POST',
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-CSRF-TOKEN': csrfToken(),
        },
        credentials: 'same-origin',
        body: JSON.stringify(payload),
    });

    const data = await response.json().catch(() => ({}));

    if (!response.ok) {
        throw Object.assign(new Error(data?.message || `Request failed with ${response.status}`), {
            skipped: data?.skipped ?? [],
        });
    }

    return data;
};

export const postCheckIn = async (url) => {
    const response = await window.fetch(url, {
        method: 'POST',
        headers: {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-CSRF-TOKEN': csrfToken(),
        },
        credentials: 'same-origin',
    });

    const data = await response.json().catch(() => ({}));

    if (!response.ok || data?.success === false) {
        throw new Error(data?.message || `Check-in failed with ${response.status}`);
    }

    return data;
};

/**
 * The export route streams a CSV, so we hand it to the browser rather than
 * reading it into memory.
 */
export const downloadExport = (url, ids = []) => {
    window.location.assign(withQuery(url, ids.length > 0 ? { ids } : {}));
};

/**
 * Keeps the address bar in step with the table so a reload, a bookmark or a
 * shared link lands on the same view.
 */
export const syncUrl = (indexUrl, filters) => {
    const query = buildQueryString({
        ...filters,
        page: filters.page > 1 ? filters.page : '',
        sort: filters.sort === 'recently_active' ? '' : filters.sort,
        per_page: filters.per_page === 20 ? '' : filters.per_page,
    });

    window.history.replaceState({}, '', query ? `${indexUrl}?${query}` : indexUrl);
};
