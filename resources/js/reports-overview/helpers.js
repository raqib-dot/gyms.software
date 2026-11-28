/**
 * Shared formatters and chart colors for the reports overview page.
 */

export const formatNumber = (value) => Number(value ?? 0).toLocaleString('en-GB');

export const formatMoney = (symbol, value, decimals = 2) =>
    `${symbol}${Number(value ?? 0).toLocaleString('en-GB', {
        minimumFractionDigits: decimals,
        maximumFractionDigits: decimals,
    })}`;

/** Compact money for axis ticks: £1.6K, £900. */
export const formatMoneyCompact = (symbol, value) => {
    const abs = Math.abs(value);
    if (abs >= 1000000) {
        return `${symbol}${(value / 1000000).toFixed(1).replace(/\.0$/, '')}M`;
    }
    if (abs >= 1000) {
        return `${symbol}${(value / 1000).toFixed(1).replace(/\.0$/, '')}K`;
    }

    return `${symbol}${Math.round(value)}`;
};

export const formatKpiValue = (kpi, symbol) => {
    if (kpi.format === 'money') {
        return formatMoney(symbol, kpi.value);
    }
    if (kpi.format === 'percent') {
        return kpi.value === null ? '—' : `${kpi.value}%`;
    }

    return formatNumber(kpi.value);
};

/**
 * Group daily points into ISO weeks (Monday start). `key` is the value field.
 * Labels read "Apr 28 – May 4" like the mockup's weekly bars.
 */
export const groupWeekly = (points, key) => {
    const weeks = [];
    let current = null;

    points.forEach((point) => {
        const date = new Date(`${point.date}T00:00:00`);
        const monday = new Date(date);
        monday.setDate(date.getDate() - ((date.getDay() + 6) % 7));
        const weekKey = monday.toISOString().slice(0, 10);

        if (!current || current.week !== weekKey) {
            current = { week: weekKey, startLabel: point.label, endLabel: point.label, value: 0 };
            weeks.push(current);
        }

        current.endLabel = point.label;
        current.value += Number(point[key] ?? 0);
    });

    return weeks.map((week) => ({
        label: week.startLabel === week.endLabel ? week.startLabel : `${week.startLabel} – ${week.endLabel}`,
        value: Math.round(week.value * 100) / 100,
    }));
};

/*
 * Chart palettes — light and dark are separate steps, not a flip.
 * The categorical set was run through the dataviz palette validator.
 */
export const chartPalette = (mode) => (mode === 'dark'
    ? {
        blue: '#3b82f6',
        blueSoftFill: 'rgba(59, 130, 246, 0.18)',
        green: '#34d399',
        amber: '#fbbf24',
        purple: '#a78bfa',
        teal: '#2dd4bf',
        donut: ['#3b82f6', '#059669', '#b45309', '#8b5cf6', '#f43f5e', '#0d9488'],
        grid: 'rgba(255, 255, 255, 0.08)',
        axis: '#74829b',
        track: 'rgba(255, 255, 255, 0.1)',
        surface: '#0d1526',
    }
    : {
        blue: '#006bff',
        blueSoftFill: 'rgba(0, 107, 255, 0.1)',
        green: '#15803d',
        amber: '#f59e0b',
        purple: '#7c3aed',
        teal: '#0d9488',
        donut: ['#006bff', '#15803d', '#f59e0b', '#7c3aed', '#e11d48', '#0d9488'],
        grid: '#eef2f8',
        axis: '#8190a7',
        track: '#eef1f6',
        surface: '#ffffff',
    });

export const initials = (name) => {
    const parts = String(name ?? '').trim().split(/\s+/).filter(Boolean);
    if (!parts.length) {
        return '?';
    }

    return ((parts[0][0] ?? '') + (parts.length > 1 ? parts[parts.length - 1][0] : '')).toUpperCase();
};

/** "Sarah L." style short instructor names, as in the mockup table. */
export const shortName = (name) => {
    const parts = String(name ?? '').trim().split(/\s+/).filter(Boolean);
    if (parts.length < 2) {
        return parts[0] ?? '';
    }

    return `${parts[0]} ${parts[parts.length - 1][0]}.`;
};
