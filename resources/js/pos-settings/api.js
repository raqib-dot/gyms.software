/**
 * Talking to the POS settings endpoints.
 *
 * Every one of them answers the same shape: a flat object with `ok`, and a
 * `message` written for the person reading it. On a failure that message is
 * what gets shown, so it is passed straight through rather than replaced.
 */

export const csrfToken = () => document.querySelector('meta[name="csrf-token"]')?.content ?? '';

/** Fill an id into a URL the server handed over as a template ending in /0. */
export const withId = (template, id) => String(template ?? '').replace(/\/0(\/|$)/, `/${id}$1`);

const readBody = async (response) => {
    try {
        return await response.json();
    } catch (error) {
        return null;
    }
};

const firstFieldError = (body) => {
    const errors = body?.errors ?? {};
    const keys = Object.keys(errors);
    if (keys.length === 0) {
        return null;
    }

    const messages = errors[keys[0]];

    return Array.isArray(messages) ? messages[0] : String(messages);
};

/**
 * @returns {Promise<object>} the response body on success
 * @throws {Error & {fieldErrors?: object}} with a message a person can act on
 */
export async function send(url, { method = 'POST', body = null, form = null } = {}) {
    const headers = {
        Accept: 'application/json',
        'X-CSRF-TOKEN': csrfToken(),
        'X-Requested-With': 'XMLHttpRequest',
    };

    if (form === null) {
        headers['Content-Type'] = 'application/json';
    }

    const response = await fetch(url, {
        method,
        headers,
        body: form ?? (body === null ? null : JSON.stringify(body)),
    });

    const payload = await readBody(response);

    if (response.ok && payload?.ok !== false) {
        return payload ?? {};
    }

    const failure = new Error(
        firstFieldError(payload)
            ?? payload?.message
            ?? 'That did not save. Try again in a moment.'
    );
    failure.fieldErrors = payload?.errors ?? {};
    failure.status = response.status;

    throw failure;
}

export const getJson = async (url) => {
    const response = await fetch(url, {
        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
    });

    const payload = await readBody(response);

    if (!response.ok || payload?.ok === false) {
        throw new Error(payload?.message ?? 'That could not be loaded. Try again in a moment.');
    }

    return payload ?? {};
};
