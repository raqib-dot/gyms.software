export const formatNumber = (value) => new Intl.NumberFormat('en-GB').format(Number(value ?? 0));

export const formatCompact = (value) => new Intl.NumberFormat('en-GB', {
    notation: Number(value) >= 10000 ? 'compact' : 'standard',
    maximumFractionDigits: 1,
}).format(Number(value ?? 0));

export const formatCurrency = (value, currency = 'GBP') => new Intl.NumberFormat('en-GB', {
    style: 'currency',
    currency,
    maximumFractionDigits: Number(value) >= 1000 ? 0 : 2,
}).format(Number(value ?? 0));

export const formatMetricValue = (kpi) => {
    if (kpi?.currency) {
        return formatCurrency(kpi.value, kpi.currency);
    }

    if (kpi?.suffix) {
        return `${formatNumber(kpi.value)}${kpi.suffix}`;
    }

    return formatNumber(kpi?.value ?? 0);
};

export const formatEmptyMetricState = (metricKey, kpi = {}) => {
    const value = Number(kpi?.value ?? 0);
    const states = {
        totalGyms: value <= 0
            ? { subtitle: 'No gyms registered yet', trendLabel: 'Add the first gym' }
            : { subtitle: kpi.subtitle, trendLabel: 'New platform account' },
        totalMembers: value <= 0
            ? { subtitle: 'No members registered yet', trendLabel: 'Waiting for first member' }
            : { subtitle: kpi.subtitle ?? 'All registered members', trendLabel: 'No comparison available' },
        activeMemberships: value <= 0
            ? { subtitle: 'No active memberships yet', trendLabel: 'No comparison available' }
            : { subtitle: kpi.subtitle ?? 'Active across all gyms', trendLabel: 'No comparison available' },
        monthlyRevenue: value <= 0
            ? { subtitle: 'No platform payments yet', trendLabel: 'Waiting for first payment' }
            : { subtitle: kpi.subtitle ?? 'From subscriptions and platform payments', trendLabel: 'No comparison available' },
        churnRate: value <= 0
            ? { subtitle: 'No cancellations in range', trendLabel: 'No churn recorded' }
            : { subtitle: kpi.subtitle ?? 'Selected date range', trendLabel: 'No comparison available' },
    };

    return states[metricKey] ?? {
        subtitle: kpi?.subtitle,
        trendLabel: 'No comparison available',
    };
};

export const hasMeaningfulTrend = (metricKey, kpi = {}) => {
    const value = Number(kpi?.value ?? 0);
    const trend = Number(kpi?.trend);

    if (!Number.isFinite(trend)) {
        return false;
    }

    if (metricKey === 'totalGyms' && value <= 1 && trend >= 100) {
        return false;
    }

    if (value === 0) {
        return false;
    }

    return trend !== 0;
};

export const formatTrend = (metricKey, kpi = {}) => {
    if (!hasMeaningfulTrend(metricKey, kpi)) {
        return {
            direction: 'neutral',
            label: formatEmptyMetricState(metricKey, kpi).trendLabel,
            value: null,
        };
    }

    const suffix = metricKey === 'churnRate' ? 'pp' : '%';

    return {
        direction: kpi.trendDirection === 'down' ? 'down' : 'up',
        label: kpi.trendLabel ?? 'vs previous period',
        value: `${formatNumber(kpi.trend)}${suffix}`,
    };
};

export const formatDate = (value) => {
    if (!value) {
        return '';
    }

    return new Intl.DateTimeFormat('en-GB', {
        day: 'numeric',
        month: 'short',
        year: 'numeric',
    }).format(new Date(value));
};

export const timeAgo = (value) => {
    if (!value) {
        return '';
    }

    const seconds = Math.round((new Date(value).getTime() - Date.now()) / 1000);
    const ranges = [
        ['year', 31536000],
        ['month', 2592000],
        ['week', 604800],
        ['day', 86400],
        ['hour', 3600],
        ['minute', 60],
    ];

    const formatter = new Intl.RelativeTimeFormat('en-GB', { numeric: 'auto' });
    for (const [unit, amount] of ranges) {
        if (Math.abs(seconds) >= amount) {
            return formatter.format(Math.round(seconds / amount), unit);
        }
    }

    return formatter.format(seconds, 'second');
};

export const titleize = (value) => String(value ?? '')
    .replace(/[_-]/g, ' ')
    .replace(/\b\w/g, (letter) => letter.toUpperCase());
