const fallbackApi = {
    index: '/api/super-admin/users',
    activity: '/api/super-admin/users/activity',
    export: '/api/super-admin/users/export',
    bulk: '/api/super-admin/users/bulk-action',
};

const cleanParams = (params = {}) => Object.fromEntries(
    Object.entries(params).filter(([, value]) => value !== null && value !== undefined && value !== '')
);

export const resolveAdminUsersApi = (api = {}) => ({
    ...fallbackApi,
    ...api,
    bulk: api.bulk ?? api.bulk_action ?? fallbackApi.bulk,
});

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

const csrfToken = () => document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';

const apiError = async (response) => {
    try {
        const data = await response.json();
        const errors = data?.errors ? Object.values(data.errors).flat().join(' ') : '';
        return new Error(errors || data?.message || `Request failed with ${response.status}`);
    } catch {
        return new Error(`Request failed with ${response.status}`);
    }
};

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

    if (window.axios?.get) {
        try {
            const response = await window.axios.get(target, { signal });
            return response.data;
        } catch (error) {
            throw axiosError(error);
        }
    }

    const response = await window.fetch(target, {
        headers: { Accept: 'application/json' },
        credentials: 'same-origin',
        signal,
    });

    if (!response.ok) {
        throw await apiError(response);
    }

    return response.json();
};

export const sendJson = async (url, method, body = {}, signal) => {
    if (window.axios?.request) {
        try {
            const response = await window.axios.request({ url, method, data: body, signal });
            return response.data;
        } catch (error) {
            throw axiosError(error);
        }
    }

    const response = await window.fetch(url, {
        method,
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-CSRF-TOKEN': csrfToken(),
        },
        credentials: 'same-origin',
        body: JSON.stringify(body),
        signal,
    });

    if (!response.ok) {
        throw await apiError(response);
    }

    return response.json();
};

export const fetchAdminUsers = (api, filters, signal) => (
    getJson(resolveAdminUsersApi(api).index, filters, signal)
);

export const fetchAdminUser = (api, userId, signal) => (
    getJson(`${resolveAdminUsersApi(api).index}/${userId}`, {}, signal)
);

export const createAdminUser = (api, payload, signal) => (
    sendJson(resolveAdminUsersApi(api).index, 'POST', payload, signal)
);

export const updateAdminUser = (api, userId, payload, signal) => (
    sendJson(`${resolveAdminUsersApi(api).index}/${userId}`, 'PATCH', payload, signal)
);

export const deleteAdminUser = (api, userId, signal) => (
    sendJson(`${resolveAdminUsersApi(api).index}/${userId}`, 'DELETE', {}, signal)
);

export const restoreAdminUser = (api, userId, signal) => (
    sendJson(`${resolveAdminUsersApi(api).index}/${userId}/restore`, 'POST', {}, signal)
);

export const bulkAdminUserAction = (api, payload, signal) => (
    sendJson(resolveAdminUsersApi(api).bulk, 'POST', payload, signal)
);

export const downloadAdminUsersExport = async (api, filters = {}) => {
    const url = withQuery(resolveAdminUsersApi(api).export, filters);
    const response = await window.fetch(url, {
        headers: { Accept: 'text/csv' },
        credentials: 'same-origin',
    });

    if (!response.ok) {
        throw await apiError(response);
    }

    const blob = await response.blob();
    const disposition = response.headers.get('content-disposition') || '';
    const match = disposition.match(/filename="?([^"]+)"?/i);
    const filename = match?.[1] || `gym-software-users-${new Date().toISOString().slice(0, 10)}.csv`;
    const objectUrl = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = objectUrl;
    link.download = filename;
    document.body.appendChild(link);
    link.click();
    link.remove();
    URL.revokeObjectURL(objectUrl);
};

export const syncAdminUsersUrl = (baseUrl, filters = {}) => {
    const nextUrl = withQuery(baseUrl || window.location.pathname, {
        search: filters.search,
        role: filters.role,
        gym_id: filters.gym_id,
        status: filters.status,
        sort: filters.sort && filters.sort !== 'recently_active' ? filters.sort : '',
        direction: filters.direction && filters.direction !== 'desc' ? filters.direction : '',
        page: filters.page > 1 ? filters.page : '',
        per_page: filters.per_page && filters.per_page !== 10 ? filters.per_page : '',
        include_trashed: filters.include_trashed ? 1 : '',
    });

    window.history.replaceState({}, '', nextUrl);
};
