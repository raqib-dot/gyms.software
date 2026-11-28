export const formatNumber = (value) => Number(value ?? 0).toLocaleString('en-GB');

export const formatCompact = (value) =>
    new Intl.NumberFormat('en-GB', { notation: 'compact', maximumFractionDigits: 1 }).format(Number(value ?? 0));

export const formatPct = (value, maximumFractionDigits = 1) =>
    `${Number(value ?? 0).toLocaleString('en-GB', { maximumFractionDigits })}%`;

export const formatSignedPct = (value) => {
    const number = Number(value ?? 0);
    return `${number > 0 ? '+' : number < 0 ? '−' : ''}${Math.abs(number).toLocaleString('en-GB', { maximumFractionDigits: 1 })}%`;
};

export const formatDateShort = (isoDate) => {
    if (!isoDate) {
        return '';
    }
    return new Date(`${isoDate}T00:00:00`).toLocaleDateString('en-GB', { month: 'short', day: '2-digit' });
};

/** "01 Jul – 30 Jul 2026", collapsing the year when both ends share it. */
export const formatDateSpan = (fromIso, toIso) => {
    if (!fromIso || !toIso) {
        return '';
    }
    const from = new Date(`${fromIso}T00:00:00`);
    const to = new Date(`${toIso}T00:00:00`);
    const day = { day: '2-digit', month: 'short' };
    const full = { day: '2-digit', month: 'short', year: 'numeric' };
    const sameYear = from.getFullYear() === to.getFullYear();

    return `${from.toLocaleDateString('en-GB', sameYear ? day : full)} – ${to.toLocaleDateString('en-GB', full)}`;
};

export const formatRelativeTime = (iso) => {
    if (!iso) {
        return 'not yet';
    }
    const then = new Date(iso).getTime();
    if (Number.isNaN(then)) {
        return 'not yet';
    }
    const seconds = Math.max(0, Math.round((Date.now() - then) / 1000));
    if (seconds < 60) {
        return 'just now';
    }
    const minutes = Math.round(seconds / 60);
    if (minutes < 60) {
        return `${minutes} min ago`;
    }
    const hours = Math.round(minutes / 60);
    if (hours < 24) {
        return `${hours} hour${hours === 1 ? '' : 's'} ago`;
    }
    return new Date(iso).toLocaleDateString('en-GB', { month: 'short', day: 'numeric' });
};
