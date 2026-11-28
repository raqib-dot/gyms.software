/**
 * Form state helpers shared by the edit and register (create) server node pages.
 */

export const asString = (value) => (value === null || value === undefined ? '' : String(value));

export const buildFormState = (node) => ({
    uuid: asString(node.uuid),
    name: asString(node.name),
    url: asString(node.url),
    region: asString(node.region),
    status: asString(node.status || 'active'),
    is_default_assignment: Boolean(node.isDefaultAssignment),
    max_tenants: asString(node.maxTenants),
    request_timeout_seconds: asString(node.requestTimeoutSeconds),
    retry_attempts: asString(node.retryAttempts),
    rate_limit_per_minute: asString(node.rateLimitPerMinute),
    data_center: asString(node.dataCenter),
    availability_zone: asString(node.availabilityZone),
    internal_ip: asString(node.internalIp),
    tags: Array.isArray(node.tags) ? [...node.tags] : [],
    notes: asString(node.notes),
});

const intOrNull = (value) => {
    const trimmed = asString(value).trim();
    if (trimmed === '') {
        return null;
    }
    const number = Number(trimmed);
    return Number.isFinite(number) ? Math.trunc(number) : null;
};

export const toBackendPayload = (form) => ({
    name: form.name.trim(),
    url: form.url.trim(),
    region: form.region.trim() || null,
    status: form.status,
    is_default_assignment: Boolean(form.is_default_assignment),
    max_tenants: intOrNull(form.max_tenants),
    request_timeout_seconds: intOrNull(form.request_timeout_seconds),
    retry_attempts: intOrNull(form.retry_attempts),
    rate_limit_per_minute: intOrNull(form.rate_limit_per_minute),
    data_center: form.data_center.trim() || null,
    availability_zone: form.availability_zone.trim() || null,
    internal_ip: form.internal_ip.trim() || null,
    tags: form.tags,
    notes: form.notes.trim() || null,
});

const IPV4 = /^(25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)(\.(25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)){3}$/;
const IPV6 = /^[0-9a-f:]+$/i;
const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;

export const validateForm = (form, limits, { requireUuid = false } = {}) => {
    const errors = {};
    const add = (field, message) => {
        errors[field] = [...(errors[field] || []), message];
    };
    const intRange = (field, label, min, max) => {
        const raw = asString(form[field]).trim();
        if (raw === '') {
            return;
        }
        const number = Number(raw);
        if (!Number.isInteger(number) || number < min || number > max) {
            add(field, `${label} must be a whole number between ${min} and ${max}.`);
        }
    };

    if (requireUuid) {
        const uuid = form.uuid.trim();
        if (!uuid) {
            add('uuid', 'A cluster ID is required. Use the generate button if the node does not have one yet.');
        } else if (!UUID.test(uuid)) {
            add('uuid', 'Enter a valid UUID (8-4-4-4-12 hex characters).');
        }
    }
    if (!form.name.trim()) {
        add('name', 'Server name is required.');
    }
    const url = form.url.trim();
    if (!url) {
        add('url', 'Server URL is required.');
    } else {
        try {
            const parsed = new URL(url);
            if (!['http:', 'https:'].includes(parsed.protocol)) {
                add('url', 'Server URL must start with http:// or https://.');
            }
        } catch {
            add('url', 'Enter a valid URL, e.g. https://node.example.com.');
        }
    }
    if (!['active', 'maintenance', 'offline'].includes(form.status)) {
        add('status', 'Choose a status.');
    }
    intRange('max_tenants', 'Max tenants', 1, 100000);
    intRange('request_timeout_seconds', 'Request timeout', 1, 600);
    intRange('retry_attempts', 'Retry attempts', 0, 10);
    intRange('rate_limit_per_minute', 'Rate limit', 1, 1000000);

    const ip = form.internal_ip.trim();
    if (ip && !IPV4.test(ip) && !(ip.includes(':') && IPV6.test(ip))) {
        add('internal_ip', 'Enter a valid IPv4 or IPv6 address.');
    }
    if (form.tags.length > limits.tagsMax) {
        add('tags', `Use at most ${limits.tagsMax} tags.`);
    }
    if (form.notes.length > limits.notesMax) {
        add('notes', `Notes must be ${limits.notesMax} characters or fewer.`);
    }

    return errors;
};

export const showToast = (message, tone = 'success') => {
    const container = document.getElementById('toast-container') || document.body;
    const toast = document.createElement('div');
    toast.className = `sne-toast is-${tone}`;
    toast.setAttribute('role', tone === 'error' ? 'alert' : 'status');
    toast.textContent = message;
    container.appendChild(toast);
    window.setTimeout(() => toast.remove(), 4200);
};

export const serialiseForm = (form) => JSON.stringify({ uuid: form.uuid, ...toBackendPayload(form) });

export const FIELD_ORDER = [
    'uuid', 'name', 'url', 'region', 'status', 'max_tenants', 'request_timeout_seconds', 'retry_attempts',
    'rate_limit_per_minute', 'notes', 'data_center', 'availability_zone', 'internal_ip', 'tags',
];

export const ADVANCED_FIELDS = ['data_center', 'availability_zone', 'internal_ip', 'tags'];

/** Focus the first field with an error, expanding the advanced card if needed. */
export const focusFirstError = (errorMap, openAdvanced) => {
    const first = FIELD_ORDER.find((name) => errorMap[name]);
    if (!first) {
        return;
    }
    if (ADVANCED_FIELDS.includes(first)) {
        openAdvanced?.();
    }
    window.setTimeout(() => {
        const target = document.getElementById(first === 'tags' ? 'tags-input' : first);
        target?.focus?.();
        target?.scrollIntoView?.({ block: 'center', behavior: 'smooth' });
    }, 30);
};
