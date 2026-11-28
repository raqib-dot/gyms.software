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

const readError = async (response) => {
    try {
        const data = await response.json();

        return new Error(data?.message || `Request failed with ${response.status}`);
    } catch {
        return new Error(`Request failed with ${response.status}`);
    }
};

export const fetchBoard = async (url, filters, signal) => {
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

/**
 * Keeps the address bar in step with the board so a reload or a shared link
 * lands on the same week and the same filters.
 */
export const syncUrl = (indexUrl, filters) => {
    const query = buildQueryString({
        ...filters,
        view: filters.view === 'calendar' ? '' : filters.view,
        // The table mode only means anything while the table is on screen.
        table: filters.view !== 'table' || filters.table === 'sessions' ? '' : filters.table,
    });

    window.history.replaceState({}, '', query ? `${indexUrl}?${query}` : indexUrl);
};
