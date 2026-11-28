const csrfToken = () => document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';

class RequestError extends Error {
    constructor(message, errors = {}) {
        super(message);
        this.name = 'RequestError';
        this.errors = errors;
    }
}

const parse = async (response) => {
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

    return parse(await window.fetch(url, {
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

const get = async (url) => {
    if (!url) {
        throw new RequestError('That action is not available on this page.');
    }

    return parse(await window.fetch(url, {
        credentials: 'same-origin',
        headers: {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
        },
    }));
};

const appendBoolean = (body, key, value) => body.append(key, value ? '1' : '0');

export const saveBillingSettings = (url, { form, period }) => {
    const body = new FormData();
    body.append('_method', 'PUT');
    body.append('period', period ?? '');
    body.append('currency', form.currency ?? '');

    (form.accepted_methods ?? []).forEach((method) => body.append('accepted_methods[]', method));
    if ((form.accepted_methods ?? []).length === 0) {
        // FormData cannot send an empty array and the rule set expects the key,
        // so an empty value stands in for "none". It reaches the server as null,
        // which it accepts and turns into cash only.
        body.append('accepted_methods', '');
    }

    body.append('billing[default_method]', form.billing?.default_method ?? '');
    body.append('billing[retry_rule]', form.billing?.retry_rule ?? '');
    ['auto_select_recurring', 'partial_payments', 'require_billing_address', 'automatic_receipts', 'store_cards']
        .forEach((key) => appendBoolean(body, `billing[${key}]`, form.billing?.[key]));

    body.append('tax[percentage]', String(form.tax?.percentage ?? 0));
    body.append('tax[label]', form.tax?.label ?? '');
    body.append('tax[invoice_prefix]', form.tax?.invoice_prefix ?? '');
    body.append('tax[receipt_prefix]', form.tax?.receipt_prefix ?? '');
    body.append('tax[next_invoice_number]', String(form.tax?.next_invoice_number ?? 1));
    body.append('tax[next_receipt_number]', String(form.tax?.next_receipt_number ?? 1));
    appendBoolean(body, 'tax[inclusive_pricing]', form.tax?.inclusive_pricing);
    appendBoolean(body, 'tax[pdf_receipts]', form.tax?.pdf_receipts);
    appendBoolean(body, 'tax[show_on_receipts]', form.tax?.show_on_receipts);
    body.append('tax[vat_number]', form.tax?.vat_number ?? '');

    body.append('direct_debit[collection_schedule_days]', String(form.direct_debit?.collection_schedule_days ?? 0));
    body.append('direct_debit[prenotification_days]', String(form.direct_debit?.prenotification_days ?? 2));
    body.append('direct_debit[grace_period_days]', String(form.direct_debit?.grace_period_days ?? 0));
    body.append('direct_debit[cancel_rule]', form.direct_debit?.cancel_rule ?? '');
    body.append('direct_debit[refund_policy]', form.direct_debit?.refund_policy ?? '');
    appendBoolean(body, 'direct_debit[retry_failed]', form.direct_debit?.retry_failed);

    return post(url, body);
};

export const fetchSummary = (url, { period, refresh = false }) => {
    const target = new URL(url, window.location.origin);
    target.searchParams.set('period', period ?? '');
    if (refresh) {
        target.searchParams.set('refresh', '1');
    }

    return get(target.toString());
};

export const testProviders = (url) => post(url, new FormData());
