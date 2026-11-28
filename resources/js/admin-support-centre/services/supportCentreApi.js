const fallbackApi = {
    index: '/api/super-admin/support-centre',
    tickets: '/api/super-admin/support-centre/tickets',
    bulkUpdate: '/api/super-admin/support-centre/tickets/bulk',
};

const cleanParams = (params = {}) => Object.fromEntries(
    Object.entries(params).filter(([, value]) => value !== null && value !== undefined && value !== '')
);

export const resolveSupportApi = (api = {}) => ({
    ...fallbackApi,
    ...api,
    bulkUpdate: api.bulkUpdate ?? api.bulk_update ?? fallbackApi.bulkUpdate,
});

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

const csrfToken = () => document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';

// axios rejects with "Request failed with status code 422"; the reason is in the body.
// A cancelled or unanswered request has no response and is passed on as it is.
const axiosError = (error) => {
    const data = error?.response?.data;
    const errors = data?.errors ? Object.values(data.errors).flat().join(' ') : '';
    const message = errors || data?.message;

    return message ? new Error(String(message)) : error;
};

export const getJson = async (url, params = {}, signal) => {
    const target = withQuery(url, params);

    if (window.axios) {
        try {
            const response = await window.axios.get(target, { signal });
            return response.data;
        } catch (error) {
            throw axiosError(error);
        }
    }

    const response = await fetch(target, {
        headers: { Accept: 'application/json' },
        signal,
    });

    if (!response.ok) {
        throw new Error(`Request failed with ${response.status}`);
    }

    return response.json();
};

export const sendJson = async (url, method, body = {}, signal) => {
    if (window.axios) {
        try {
            const response = await window.axios.request({ url, method, data: body, signal });
            return response.data;
        } catch (error) {
            throw axiosError(error);
        }
    }

    const response = await fetch(url, {
        method,
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-CSRF-TOKEN': csrfToken(),
        },
        body: JSON.stringify(body),
        signal,
    });

    if (!response.ok) {
        const message = await response.text();
        throw new Error(message || `Request failed with ${response.status}`);
    }

    return response.json();
};

export const fetchSupportCentre = (api, filters, signal) => (
    getJson(resolveSupportApi(api).index, filters, signal)
);

export const fetchTicketDetail = (ticket, signal) => (
    getJson(ticket.apiUrl ?? `${fallbackApi.tickets}/${ticket.id}`, {}, signal)
);

export const createSupportTicket = (api, payload, signal) => (
    sendJson(resolveSupportApi(api).tickets, 'POST', payload, signal)
);

export const bulkUpdateSupportTickets = (api, payload, signal) => (
    sendJson(resolveSupportApi(api).bulkUpdate, 'PATCH', payload, signal)
);

export const syncSupportUrl = (baseUrl, filters = {}) => {
    const browserParams = {
        search: filters.search,
        status: filters.status,
        priority: filters.priority,
        assignee: filters.assignee,
        product_area: filters.productArea ?? filters.product_area,
        from: filters.from,
        to: filters.to,
        page: filters.page > 1 ? filters.page : '',
        per_page: filters.perPage && filters.perPage !== 10 ? filters.perPage : '',
    };

    const nextUrl = withQuery(baseUrl, browserParams);
    window.history.replaceState({}, '', nextUrl);
};
