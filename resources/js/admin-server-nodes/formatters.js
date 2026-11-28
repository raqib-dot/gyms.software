export const formatNumber = (value) => {
    if (value == null || Number.isNaN(Number(value))) {
        return '—';
    }
    return new Intl.NumberFormat('en-GB').format(value);
};

export const formatPct = (value, digits = 0) => {
    if (value == null || Number.isNaN(Number(value))) {
        return '—';
    }
    return `${Number(value).toFixed(digits).replace(/\.0+$/, '')}%`;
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
        return `${seconds} seconds ago`;
    }
    if (seconds < 3600) {
        const minutes = Math.floor(seconds / 60);
        return `${minutes} min ago`;
    }
    if (seconds < 86400) {
        return `${Math.floor(seconds / 3600)}h ${Math.floor((seconds % 3600) / 60)}m ago`;
    }
    return `${Math.floor(seconds / 86400)}d ago`;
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

export const STATE_LABELS = {
    healthy: 'Healthy',
    attention: 'Needs attention',
    maintenance: 'Maintenance',
    offline: 'Offline',
};

export const stateLabel = (state) => STATE_LABELS[state] ?? state;
