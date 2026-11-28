const csrfToken = () => document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

const absoluteUrl = (url) => {
    const value = String(url || '').trim();
    if (value === '') {
        throw new Error('Missing admin gyms API URL.');
    }

    return new URL(value, window.location.origin).toString();
};

export class AdminGymApiError extends Error {
    constructor(message, { status = 0, errors = {}, payload = null } = {}) {
        super(message);
        this.name = 'AdminGymApiError';
        this.status = status;
        this.errors = errors;
        this.payload = payload;
    }
}

const normaliseError = (error) => {
    const response = error?.response;
    const payload = response?.data || null;
    const message = payload?.message || error?.message || 'Request failed.';

    return new AdminGymApiError(message, {
        status: response?.status || 0,
        errors: payload?.errors || {},
        payload,
    });
};

export async function requestJson(url, { method = 'GET', data = undefined, signal = undefined, headers = {} } = {}) {
    const requestUrl = absoluteUrl(url);
    const requestHeaders = {
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
        ...headers,
    };

    if (csrfToken()) {
        requestHeaders['X-CSRF-TOKEN'] = csrfToken();
    }

    if (window.axios?.request) {
        try {
            const response = await window.axios.request({
                url: requestUrl,
                method,
                data,
                signal,
                headers: requestHeaders,
            });

            return response.data;
        } catch (error) {
            throw normaliseError(error);
        }
    }

    const response = await window.fetch(requestUrl, {
        method,
        signal,
        credentials: 'same-origin',
        headers: {
            ...requestHeaders,
            ...(data === undefined ? {} : { 'Content-Type': 'application/json' }),
        },
        body: data === undefined ? undefined : JSON.stringify(data),
    });

    const contentType = response.headers.get('content-type') || '';
    const payload = contentType.includes('application/json') ? await response.json() : null;

    if (!response.ok) {
        throw new AdminGymApiError(payload?.message || `Request failed with status ${response.status}.`, {
            status: response.status,
            errors: payload?.errors || {},
            payload,
        });
    }

    return payload;
}

export function fetchAdminPayload(url, signal) {
    return requestJson(url, { signal });
}

export function updateGym(url, payload) {
    return requestJson(url, {
        method: 'PUT',
        data: payload,
    });
}

export function deleteGym(url) {
    return requestJson(url, {
        method: 'DELETE',
    });
}

// The pages hand over a signed link that dies ten minutes after they load.
// The same path takes a POST on the admin session alone, so drop the
// signature and the modal works however long the page has been open.
const magicSsoGenerationUrl = (url) => String(url || '').split('?')[0];

export async function generateMagicSso(request) {
    const generationUrl = magicSsoGenerationUrl(request?.generateUrl || request?.loginUrl);
    const payload = await requestJson(generationUrl, { method: 'POST' });
    const loginUrl = payload?.loginUrl || payload?.redirectUrl || payload?.url || '';

    if (!loginUrl) {
        throw new AdminGymApiError('Magic SSO did not return a login URL.', { payload });
    }

    return {
        loginUrl,
        expiresAt: payload?.expiresAt || null,
        expiresIn: payload?.expiresIn || null,
        targetUrl: payload?.targetUrl || payload?.tenantUrl || request?.targetUrl || '',
        tenantUrl: payload?.tenantUrl || request?.tenantUrl || '',
        audit: payload?.audit || null,
    };
}
