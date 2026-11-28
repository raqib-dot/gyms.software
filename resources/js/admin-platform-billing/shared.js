// Shared formatting helpers and chart palette for the Platform Billing island.

export const STATUS_COLORS = {
    active: 'var(--pbx-status-active)',
    trialing: 'var(--pbx-status-trialing)',
    past_due: 'var(--pbx-status-pastdue)',
    canceled: 'var(--pbx-status-canceled)',
};

export const formatMoney = (minor, currency = 'GBP') => {
    if (typeof minor !== 'number' || Number.isNaN(minor)) {
        return '—';
    }
    try {
        return new Intl.NumberFormat('en-GB', {
            style: 'currency',
            currency: currency || 'GBP',
        }).format(minor / 100);
    } catch {
        return `${(minor / 100).toFixed(2)} ${currency}`;
    }
};

export const formatDate = (value) => {
    if (!value) {
        return 'N/A';
    }
    const date = new Date(`${value}T00:00:00`);
    if (Number.isNaN(date.getTime())) {
        return 'N/A';
    }
    return date.toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' });
};

export const formatDateTime = (value) => {
    if (!value) {
        return 'N/A';
    }
    const date = new Date(value);
    if (Number.isNaN(date.getTime())) {
        return 'N/A';
    }
    return date.toLocaleString('en-GB', {
        day: 'numeric',
        month: 'short',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
    });
};

export const statusLabel = (status) => {
    const map = {
        active: 'Active',
        trial: 'Trialing',
        active_trial: 'Trialing',
        trialing: 'Trialing',
        past_due: 'Past Due',
        unpaid: 'Unpaid',
        cancelled: 'Canceled',
        canceled: 'Canceled',
        expired: 'Expired',
        incomplete: 'Incomplete',
        incomplete_expired: 'Incomplete',
        paused: 'Paused',
        open: 'Open',
        paid: 'Paid',
        draft: 'Draft',
        void: 'Void',
        uncollectible: 'Uncollectible',
    };
    if (map[status]) {
        return map[status];
    }
    return String(status || 'Unknown')
        .replaceAll('_', ' ')
        .replace(/^\w/, (c) => c.toUpperCase());
};

export const statusTone = (status) => {
    if (['active', 'paid', 'trial', 'active_trial', 'trialing'].includes(status)) {
        return ['active', 'paid'].includes(status) ? 'green' : 'blue';
    }
    if (['past_due', 'unpaid', 'open', 'uncollectible'].includes(status)) {
        return 'red';
    }
    if (['incomplete', 'incomplete_expired', 'paused', 'draft'].includes(status)) {
        return 'amber';
    }
    return 'gray';
};

export const cardBrandLabel = (brand) => {
    const map = {
        visa: 'VISA',
        mastercard: 'MC',
        amex: 'AMEX',
        american_express: 'AMEX',
        discover: 'DISC',
        diners: 'DINERS',
        jcb: 'JCB',
        unionpay: 'UP',
    };
    return map[String(brand || '').toLowerCase()] || String(brand || 'CARD').toUpperCase();
};
