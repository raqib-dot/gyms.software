const csrfToken = () => document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';

class RequestError extends Error {
    constructor(message, errors = {}) {
        super(message);
        this.name = 'RequestError';
        this.errors = errors;
    }
}

const handle = async (response) => {
    const data = await response.json().catch(() => ({}));

    if (!response.ok) {
        const errors = data?.errors ?? {};
        const first = Object.values(errors).flat()[0];

        throw new RequestError(first || data?.message || `Request failed with ${response.status}`, errors);
    }

    return data;
};

const post = async (url, body) => {
    if (!url) {
        throw new RequestError('That action is not available on this page.');
    }

    return handle(await window.fetch(url, {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-CSRF-TOKEN': csrfToken(),
        },
        body,
    }));
};

const appendBoolean = (body, key, value) => body.append(key, value ? '1' : '0');

export const saveAccessSettings = (url, form) => {
    const body = new FormData();
    body.append('_method', 'PUT');

    const relay = form.relay ?? {};
    if (relay.terminal_id) {
        body.append('relay[terminal_id]', String(relay.terminal_id));
    }

    [
        'name', 'location', 'relay_driver', 'relay_gateway_url', 'relay_gateway_token',
        'mqtt_topic_prefix', 'relay_channel', 'relay_pulse_ms', 'relay_contact_mode',
        'kiosk_terminal_ids',
    ].forEach((field) => body.append(`relay[${field}]`, relay[field] ?? ''));

    const rules = form.rules ?? {};
    body.append('rules[pin_max_attempts]', String(rules.pin_max_attempts ?? ''));
    body.append('rules[pin_lockout_minutes]', String(rules.pin_lockout_minutes ?? ''));
    ['allow_guest_checkin', 'registration_fingerprint_precheck', 'registration_require_email_otp', 'registration_collect_photo']
        .forEach((field) => appendBoolean(body, `rules[${field}]`, rules[field]));

    return post(url, body);
};

export const testAccessServices = (url) => post(url, new FormData());

export const readAccessHealth = async (url, { probe = false } = {}) => {
    if (!url) {
        throw new RequestError('That action is not available on this page.');
    }

    const target = probe ? `${url}${url.includes('?') ? '&' : '?'}probe=1` : url;

    return handle(await window.fetch(target, {
        credentials: 'same-origin',
        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
    }));
};
