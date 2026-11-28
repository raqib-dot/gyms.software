export const formatNumber = (value) => Number(value ?? 0).toLocaleString('en-GB');

export const formatMoney = (value, currency = 'GBP') =>
    new Intl.NumberFormat('en-GB', {
        style: 'currency',
        currency: currency || 'GBP',
    }).format(Number(value ?? 0));

export const formatMoneyCompact = (value, currency = 'GBP') =>
    new Intl.NumberFormat('en-GB', {
        style: 'currency',
        currency: currency || 'GBP',
        notation: 'compact',
        maximumFractionDigits: 1,
    }).format(Number(value ?? 0));

export const formatDate = (isoDate) => {
    if (!isoDate) {
        return '';
    }
    const date = new Date(`${isoDate}T00:00:00`);
    return date.toLocaleDateString('en-GB', { month: 'short', day: 'numeric', year: 'numeric' });
};

export const formatDateShort = (isoDate) => {
    if (!isoDate) {
        return '';
    }
    const date = new Date(`${isoDate}T00:00:00`);
    return date.toLocaleDateString('en-GB', { month: 'short', day: 'numeric' });
};

export const formatRelativeTime = (iso) => {
    if (!iso) {
        return '';
    }
    const then = new Date(iso).getTime();
    if (Number.isNaN(then)) {
        return '';
    }
    const seconds = Math.max(0, Math.round((Date.now() - then) / 1000));
    if (seconds < 60) {
        return 'just now';
    }
    const minutes = Math.round(seconds / 60);
    if (minutes < 60) {
        return `${minutes} minute${minutes === 1 ? '' : 's'} ago`;
    }
    const hours = Math.round(minutes / 60);
    if (hours < 24) {
        return `${hours} hour${hours === 1 ? '' : 's'} ago`;
    }
    const days = Math.round(hours / 24);
    if (days < 30) {
        return `${days} day${days === 1 ? '' : 's'} ago`;
    }
    return new Date(iso).toLocaleDateString('en-GB', { month: 'short', day: 'numeric', year: 'numeric' });
};

export const formatTrendPct = (pct) => {
    const value = Number(pct ?? 0);
    return `${Math.abs(value).toLocaleString('en-GB', { maximumFractionDigits: 1 })}%`;
};
