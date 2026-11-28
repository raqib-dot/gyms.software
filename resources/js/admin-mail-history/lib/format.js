export const formatNumber = (value) => {
    if (value === null || value === undefined || Number.isNaN(Number(value))) {
        return '0';
    }

    return Number(value).toLocaleString();
};

export const formatPctOfTotal = (part, total) => {
    if (!total || total <= 0) {
        return null;
    }

    const pct = (part / total) * 100;
    return `${Number.isInteger(pct) ? pct : pct.toFixed(1)}% of total`;
};

export const formatDateParts = (iso) => {
    if (!iso) {
        return null;
    }

    const date = new Date(iso);
    if (Number.isNaN(date.getTime())) {
        return null;
    }

    return {
        date: date.toLocaleDateString(undefined, { day: '2-digit', month: 'short', year: 'numeric' }),
        time: date.toLocaleTimeString(undefined, { hour12: false }),
    };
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
        month: '2-digit',
        day: '2-digit',
        hour: '2-digit',
        minute: '2-digit',
        hour12: false,
    });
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
