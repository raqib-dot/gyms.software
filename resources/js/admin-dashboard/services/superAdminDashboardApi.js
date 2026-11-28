const fallbackApi = {
    dashboard: '/api/super-admin/dashboard',
    export: '/api/super-admin/dashboard/export',
    search: '/api/super-admin/search',
    notifications: '/api/super-admin/notifications',
    markAllNotificationsRead: '/api/super-admin/notifications/mark-all-read',
    adminNodes: '/api/super-admin/admin-nodes',
    topGyms: '/api/super-admin/top-gyms',
    activity: '/api/super-admin/activity',
};

const cleanParams = (params = {}) => Object.fromEntries(
    Object.entries(params).filter(([, value]) => value !== null && value !== undefined && value !== '')
);

export const resolveApi = (api = {}) => ({
    ...fallbackApi,
    ...api,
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
    if (!query) {
        return url;
    }

    return `${url}${url.includes('?') ? '&' : '?'}${query}`;
};

export const getJson = async (url, params = {}, signal) => {
    const target = withQuery(url, params);

    if (window.axios) {
        const response = await window.axios.get(target, { signal });
        return response.data;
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

export const postJson = async (url, body = {}, signal) => {
    if (window.axios) {
        const response = await window.axios.post(url, body, { signal });
        return response.data;
    }

    const response = await fetch(url, {
        method: 'POST',
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
        },
        body: JSON.stringify(body),
        signal,
    });

    if (!response.ok) {
        throw new Error(`Request failed with ${response.status}`);
    }

    return response.json();
};

export const fetchSuperAdminDashboard = (api, filters, signal) => getJson(resolveApi(api).dashboard, filters, signal);

export const fetchTopGyms = (api, params, signal) => getJson(resolveApi(api).topGyms, params, signal);

export const fetchAdminNodes = (api, signal) => getJson(resolveApi(api).adminNodes, {}, signal);

export const exportDashboard = (api, filters) => {
    window.location.assign(withQuery(resolveApi(api).export, filters));
};
