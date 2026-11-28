export const formatNumber = (value) => {
    if (value === null || value === undefined || Number.isNaN(Number(value))) {
        return '0';
    }

    return Number(value).toLocaleString();
};

export const formatBytes = (bytes) => {
    const value = Number(bytes);
    if (!Number.isFinite(value) || value <= 0) {
        return '0 KB';
    }
    if (value < 1024) {
        return `${value} B`;
    }
    if (value < 1024 * 1024) {
        return `${(value / 1024).toFixed(1)} KB`;
    }

    return `${(value / (1024 * 1024)).toFixed(1)} MB`;
};

export const formatSeconds = (seconds) => {
    const value = Number(seconds);
    if (!Number.isFinite(value)) {
        return null;
    }
    if (value < 10) {
        return `${value.toFixed(2)}s`;
    }
    if (value < 60) {
        return `${Math.round(value)}s`;
    }

    return formatDuration(value);
};

export const formatDuration = (seconds) => {
    const value = Math.max(0, Math.round(Number(seconds)));
    if (!Number.isFinite(value)) {
        return null;
    }
    if (value < 60) {
        return `${value}s`;
    }
    if (value < 3600) {
        return `${Math.floor(value / 60)}m ${value % 60}s`;
    }
    if (value < 86400) {
        return `${Math.floor(value / 3600)}h ${Math.floor((value % 3600) / 60)}m`;
    }

    return `${Math.floor(value / 86400)}d ${Math.floor((value % 86400) / 3600)}h`;
};

export const secondsFromNow = (iso) => {
    if (!iso) {
        return null;
    }

    const date = new Date(iso);
    if (Number.isNaN(date.getTime())) {
        return null;
    }

    return Math.round((date.getTime() - Date.now()) / 1000);
};

export const formatDateTime = (iso) => {
    if (!iso) {
        return null;
    }

    const date = new Date(iso);
    if (Number.isNaN(date.getTime())) {
        return null;
    }

    return date.toLocaleString(undefined, {
        year: 'numeric',
        month: 'short',
        day: '2-digit',
        hour: '2-digit',
        minute: '2-digit',
        hour12: false,
    });
};

export const formatDeltaPct = (deltaPct) => {
    const value = Number(deltaPct);
    if (deltaPct === null || deltaPct === undefined || !Number.isFinite(value)) {
        return null;
    }

    const magnitude = Math.abs(value);
    const rendered = Number.isInteger(magnitude) ? String(magnitude) : magnitude.toFixed(1);

    return {
        direction: value > 0 ? 'up' : value < 0 ? 'down' : 'flat',
        label: `${rendered}% vs yesterday`,
    };
};
