const csrfToken = () => document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';

class RequestError extends Error {
    constructor(message, errors = {}) {
        super(message);
        this.name = 'RequestError';
        this.errors = errors;
    }
}

const send = async (url, body) => {
    if (!url) {
        throw new RequestError('That action is not available on this page.');
    }

    const response = await window.fetch(url, {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-CSRF-TOKEN': csrfToken(),
        },
        body,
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

const appendBoolean = (body, key, value) => body.append(key, value ? '1' : '0');

// `logos` is keyed by upload field: `logo` (the dark logo) and `logo_light`.
export const saveGeneralSettings = (url, { form, logos }) => {
    const body = new FormData();
    body.append('_method', 'PUT');

    [
        'name', 'email', 'phone', 'website',
        'address_line_1', 'address_line_2', 'city', 'postcode', 'country',
        'timezone', 'currency', 'locale',
    ].forEach((field) => body.append(field, form[field] ?? ''));

    Object.entries(form.opening_hours ?? {}).forEach(([day, entry]) => {
        body.append(`opening_hours[${day}][open]`, entry.open ?? '');
        body.append(`opening_hours[${day}][close]`, entry.close ?? '');
        appendBoolean(body, `opening_hours[${day}][closed]`, entry.closed);
    });

    appendBoolean(body, 'open_24_hours', form.open_24_hours);

    Object.entries(form.social ?? {}).forEach(([network, value]) => {
        body.append(`social[${network}]`, value ?? '');
    });

    Object.entries(form.preferences ?? {}).forEach(([key, value]) => {
        body.append(`preferences[${key}]`, value ?? '');
    });

    appendBoolean(body, 'member_ids[auto_generate]', form.member_ids?.auto_generate);
    body.append('member_ids[prefix]', form.member_ids?.prefix ?? '');
    body.append('member_ids[next_number]', String(form.member_ids?.next_number ?? 1));

    Object.entries(logos ?? {}).forEach(([field, edit]) => {
        if (edit?.file) {
            body.append(field, edit.file);
        }

        if (edit?.remove) {
            body.append(`remove_${field}`, '1');
        }
    });

    return send(url, body);
};

export const resetGeneralSettings = (url) => send(url, new FormData());
