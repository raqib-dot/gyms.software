const csrfToken = () => document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';

class RequestError extends Error {
    constructor(message, errors = {}) {
        super(message);
        this.name = 'RequestError';
        this.errors = errors;
    }
}

/**
 * Persist the whole localization form. The server validates, saves and
 * returns the full refreshed payload.
 */
export const saveLocalizationSettings = async (url, form) => {
    if (!url) {
        throw new RequestError('That action is not available on this page.');
    }

    const response = await window.fetch(url, {
        method: 'PUT',
        credentials: 'same-origin',
        headers: {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-CSRF-TOKEN': csrfToken(),
        },
        body: JSON.stringify(form),
    });

    const data = await response.json().catch(() => ({}));

    if (!response.ok) {
        const errors = data?.errors ?? {};
        const first = Object.values(errors).flat()[0];

        throw new RequestError(
            first || data?.message || `Request failed with ${response.status}`,
            errors
        );
    }

    return data;
};
