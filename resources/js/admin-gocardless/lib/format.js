export const timeAgo = (iso, nowMs = Date.now()) => {
    if (!iso) {
        return null;
    }

    const then = Date.parse(iso);
    if (Number.isNaN(then)) {
        return null;
    }

    const seconds = Math.max(0, Math.floor((nowMs - then) / 1000));
    if (seconds < 60) {
        return 'just now';
    }

    const minutes = Math.floor(seconds / 60);
    if (minutes < 60) {
        return `${minutes}m ago`;
    }

    const hours = Math.floor(minutes / 60);
    if (hours < 24) {
        return `${hours}h ago`;
    }

    const days = Math.floor(hours / 24);
    if (days < 30) {
        return `${days}d ago`;
    }

    const months = Math.floor(days / 30);
    if (months < 12) {
        return `${months}mo ago`;
    }

    return `${Math.floor(months / 12)}y ago`;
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
        month: 'short',
        day: 'numeric',
        year: 'numeric',
        hour: 'numeric',
        minute: '2-digit',
    });
};

export const formatDate = (iso) => {
    if (!iso) {
        return null;
    }

    const date = new Date(iso);
    if (Number.isNaN(date.getTime())) {
        return null;
    }

    return date.toLocaleDateString(undefined, {
        month: 'short',
        day: 'numeric',
        year: 'numeric',
    });
};

export const formatPct = (value) => {
    if (value === null || value === undefined || Number.isNaN(Number(value))) {
        return null;
    }

    const number = Number(value);
    return `${Number.isInteger(number) ? number : number.toFixed(1)}%`;
};

export const formatMinorAmount = (amountMinor, currency = 'GBP') => {
    if (amountMinor === null || amountMinor === undefined || Number.isNaN(Number(amountMinor))) {
        return null;
    }

    return `${currency || 'GBP'} ${(Number(amountMinor) / 100).toFixed(2)}`;
};

export const copyText = async (text) => {
    if (!text) {
        return false;
    }

    try {
        await navigator.clipboard.writeText(text);
        return true;
    } catch {
        return false;
    }
};
