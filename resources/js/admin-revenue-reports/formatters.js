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

/** "Today, 10:24 AM" / "Yesterday, 9:48 AM" / "12 Jul 2026, 3:02 PM". */
export const formatActivityTime = (iso) => {
    if (!iso) {
        return '';
    }
    const date = new Date(iso);
    if (Number.isNaN(date.getTime())) {
        return '';
    }

    const time = date.toLocaleTimeString('en-GB', { hour: 'numeric', minute: '2-digit', hour12: true }).toUpperCase();
    const startOfDay = (d) => new Date(d.getFullYear(), d.getMonth(), d.getDate()).getTime();
    const dayDiff = Math.round((startOfDay(new Date()) - startOfDay(date)) / 86400000);

    if (dayDiff === 0) {
        return `Today, ${time}`;
    }
    if (dayDiff === 1) {
        return `Yesterday, ${time}`;
    }
    return `${date.toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' })}, ${time}`;
};

export const formatTrendPct = (pct) => {
    const value = Number(pct ?? 0);
    return `${Math.abs(value).toLocaleString('en-GB', { maximumFractionDigits: 1 })}%`;
};
