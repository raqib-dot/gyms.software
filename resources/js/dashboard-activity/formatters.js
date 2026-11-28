export const formatNumber = (value) => {
    if (value === null || value === undefined || Number.isNaN(Number(value))) {
        return '—';
    }

    return new Intl.NumberFormat('en-GB').format(Number(value));
};

// 4532 -> "01:15:32"
export const formatClockDuration = (seconds) => {
    if (seconds === null || seconds === undefined || Number.isNaN(Number(seconds))) {
        return '—';
    }

    const total = Math.max(0, Math.round(Number(seconds)));
    const hours = Math.floor(total / 3600);
    const minutes = Math.floor((total % 3600) / 60);
    const secs = total % 60;
    const pad = (n) => String(n).padStart(2, '0');

    return `${pad(hours)}:${pad(minutes)}:${pad(secs)}`;
};

// 252 -> "4m 12s"; 3675 -> "1h 1m"
export const formatShortDuration = (seconds) => {
    const total = Math.max(0, Math.round(Math.abs(Number(seconds) || 0)));
    const hours = Math.floor(total / 3600);
    const minutes = Math.floor((total % 3600) / 60);
    const secs = total % 60;

    if (hours > 0) {
        return `${hours}h ${minutes}m`;
    }
    if (minutes > 0) {
        return `${minutes}m ${secs}s`;
    }

    return `${secs}s`;
};

// Today's date (YYYY-MM-DD) in the gym's timezone.
export const todayInTimezone = (timeZone) => {
    try {
        return new Intl.DateTimeFormat('en-CA', { timeZone }).format(new Date());
    } catch {
        return new Intl.DateTimeFormat('en-CA').format(new Date());
    }
};

export const daysAgoInTimezone = (timeZone, days) => {
    const then = new Date(Date.now() - days * 86400000);
    try {
        return new Intl.DateTimeFormat('en-CA', { timeZone }).format(then);
    } catch {
        return new Intl.DateTimeFormat('en-CA').format(then);
    }
};

export const formatRangeLabel = (from, to) => {
    const display = (value) => {
        const parsed = new Date(`${value}T00:00:00`);
        if (Number.isNaN(parsed.getTime())) {
            return value;
        }
        return parsed.toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' });
    };

    return from === to ? display(from) : `${display(from)} – ${display(to)}`;
};
