export const formatNumber = (value) => {
    if (value == null || Number.isNaN(Number(value))) {
        return '—';
    }
    return new Intl.NumberFormat('en-GB').format(value);
};

export const formatPct = (value, digits = 1) => {
    if (value == null || Number.isNaN(Number(value))) {
        return '—';
    }
    return `${Number(value).toFixed(digits).replace(/\.0+$/, '')}%`;
};

export const mbToGb = (mb) => {
    if (mb == null || Number.isNaN(Number(mb))) {
        return null;
    }
    return Math.round((mb / 1024) * 10) / 10;
};

export const formatGb = (gb) => {
    if (gb == null || Number.isNaN(Number(gb))) {
        return '—';
    }
    return `${Math.round(gb * 10) / 10} GB`;
};

export const timeAgo = (iso, nowMs = Date.now()) => {
    if (!iso) {
        return null;
    }
    const then = new Date(iso).getTime();
    if (Number.isNaN(then)) {
        return null;
    }
    const seconds = Math.max(0, Math.round((nowMs - then) / 1000));
    if (seconds < 60) {
        return `${seconds}s ago`;
    }
    if (seconds < 3600) {
        return `${Math.floor(seconds / 60)} min ago`;
    }
    if (seconds < 86400) {
        return `${Math.floor(seconds / 3600)}h ${Math.floor((seconds % 3600) / 60)}m ago`;
    }
    return `${Math.floor(seconds / 86400)}d ago`;
};

export const formatDuration = (seconds) => {
    if (seconds == null || Number.isNaN(Number(seconds))) {
        return '—';
    }
    if (seconds < 60) {
        return `${Math.round(seconds)}s`;
    }
    if (seconds < 3600) {
        return `${Math.floor(seconds / 60)}m`;
    }
    if (seconds < 86400) {
        return `${Math.floor(seconds / 3600)}h ${Math.floor((seconds % 3600) / 60)}m`;
    }
    return `${Math.floor(seconds / 86400)}d ${Math.floor((seconds % 86400) / 3600)}h`;
};

export const formatDateTime = (iso) => {
    if (!iso) {
        return '—';
    }
    const date = new Date(iso);
    if (Number.isNaN(date.getTime())) {
        return '—';
    }
    return date.toLocaleString('en-GB', {
        day: 'numeric',
        month: 'short',
        hour: '2-digit',
        minute: '2-digit',
    });
};

export const formatClock = (epochSeconds) => {
    const date = new Date(epochSeconds * 1000);
    if (Number.isNaN(date.getTime())) {
        return '';
    }
    return date.toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit' });
};
