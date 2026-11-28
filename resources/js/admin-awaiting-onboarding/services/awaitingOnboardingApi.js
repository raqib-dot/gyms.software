const fallbackApi = {
    index: '/api/super-admin/gyms/awaiting-onboarding',
    export: '/api/super-admin/gyms/awaiting-onboarding/export',
    send_reminder: '/api/super-admin/gyms/onboarding/send-reminder',
    domain_instructions: '/api/super-admin/gyms/onboarding/resend-domain-instructions',
    review_billing: '/api/super-admin/gyms/onboarding/review-billing',
};

const cleanParams = (params = {}) => Object.fromEntries(
    Object.entries(params).filter(([, value]) => value !== null && value !== undefined && value !== '')
);

const csrfToken = () => document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';

export const resolveAwaitingOnboardingApi = (api = {}) => ({
    ...fallbackApi,
    ...api,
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

const apiError = async (response) => {
    try {
        const data = await response.json();
        const errors = data?.errors ? Object.values(data.errors).flat().join(' ') : '';
        return new Error(errors || data?.message || `Request failed with ${response.status}`);
    } catch {
        return new Error(`Request failed with ${response.status}`);
    }
};

export const getJson = async (url, params = {}, signal) => {
    const target = withQuery(url, params);

    if (window.axios?.get) {
        const response = await window.axios.get(target, { signal });
        return response.data;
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
        const response = await window.axios.request({ url, method, data: body, signal });
        return response.data;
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

export const fetchAwaitingOnboarding = (api, filters, signal) => (
    getJson(resolveAwaitingOnboardingApi(api).index, filters, signal)
);

export const sendAwaitingOnboardingAction = (url, payload = {}, signal) => (
    sendJson(url, 'POST', payload, signal)
);

export const downloadAwaitingOnboardingExport = async (api, filters = {}) => {
    const url = withQuery(resolveAwaitingOnboardingApi(api).export, filters);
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
    const filename = match?.[1] || `awaiting-onboarding-gyms-${new Date().toISOString().slice(0, 10)}.csv`;
    const objectUrl = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = objectUrl;
    link.download = filename;
    document.body.appendChild(link);
    link.click();
    link.remove();
    URL.revokeObjectURL(objectUrl);
};

export const syncAwaitingOnboardingUrl = (baseUrl, filters = {}) => {
    const nextUrl = withQuery(baseUrl || window.location.pathname, {
        search: filters.search,
        status: filters.status && filters.status !== 'all' ? filters.status : '',
        billing_status: filters.billing_status,
        domain_status: filters.domain_status,
        plan: filters.plan,
        activity: filters.activity,
        sort: filters.sort && filters.sort !== 'newest' ? filters.sort : '',
        date_from: filters.date_from,
        date_to: filters.date_to,
        page: filters.page > 1 ? filters.page : '',
        per_page: filters.per_page && filters.per_page !== 8 ? filters.per_page : '',
    });

    window.history.replaceState({}, '', nextUrl);
};
