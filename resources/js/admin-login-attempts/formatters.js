export const formatNumber = (value) => {
    const numeric = Number(value ?? 0);
    return Number.isFinite(numeric) ? numeric.toLocaleString() : '0';
};

export const statusLabel = (status) => {
    switch (status) {
        case 'success': return 'Success';
        case 'failed': return 'Failed';
        case 'blocked': return 'Blocked';
        default: return status ? status.charAt(0).toUpperCase() + status.slice(1) : 'Unknown';
    }
};

export const percentDelta = (current, previous) => {
    if (!previous) {
        return current ? null : 0;
    }
    return ((current - previous) / previous) * 100;
};

export const secondsAgoLabel = (isoString, nowMs) => {
    if (!isoString) {
        return null;
    }
    const seconds = Math.max(0, Math.round((nowMs - new Date(isoString).getTime()) / 1000));
    if (seconds < 10) return 'Updated just now';
    if (seconds < 60) return `Updated ${seconds}s ago`;
    const minutes = Math.round(seconds / 60);
    if (minutes < 60) return `Updated ${minutes}m ago`;
    return `Updated ${Math.round(minutes / 60)}h ago`;
};
