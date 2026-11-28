export const formatNumber = (value) => {
    if (value == null || Number.isNaN(Number(value))) {
        return '—';
    }
    return new Intl.NumberFormat('en-GB').format(value);
};

export const percentOf = (part, total) => {
    if (!total) {
        return 0;
    }
    return Math.round((Number(part) / Number(total)) * 100);
};

export const formatDateTime = (iso) => {
    if (!iso) {
        return null;
    }
    const date = new Date(iso);
    if (Number.isNaN(date.getTime())) {
        return null;
    }
    return date.toLocaleString('en-US', {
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
    return date.toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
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
    if (seconds < 45) {
        return 'just now';
    }
    if (seconds < 3600) {
        return `${Math.max(1, Math.floor(seconds / 60))} min ago`;
    }
    if (seconds < 86400) {
        return `${Math.floor(seconds / 3600)}h ${Math.floor((seconds % 3600) / 60)}m ago`;
    }
    return `${Math.floor(seconds / 86400)}d ago`;
};

const pad2 = (value) => String(value).padStart(2, '0');

/** HH:MM:SS as in the mockup; days roll into hours. */
export const formatDuration = (seconds) => {
    if (seconds == null || Number.isNaN(Number(seconds))) {
        return null;
    }
    const total = Math.max(0, Math.floor(Number(seconds)));
    const hours = Math.floor(total / 3600);
    const minutes = Math.floor((total % 3600) / 60);
    const secs = total % 60;
    return `${pad2(hours)}:${pad2(minutes)}:${pad2(secs)}`;
};

/**
 * Live duration for in-flight launches: server seconds plus the time since
 * the payload was generated, so the counter keeps ticking between refreshes.
 */
export const liveDurationSeconds = (launch, generatedAtIso, nowMs) => {
    if (launch.durationSeconds == null) {
        return null;
    }
    if (!launch.isInFlight || !launch.startedAt) {
        return launch.durationSeconds;
    }
    const generated = new Date(generatedAtIso).getTime();
    if (Number.isNaN(generated)) {
        return launch.durationSeconds;
    }
    return launch.durationSeconds + Math.max(0, Math.round((nowMs - generated) / 1000));
};

export const shortUuid = (uuid, length = 16) => {
    if (!uuid) {
        return '—';
    }
    return uuid.length > length ? `${uuid.slice(0, length)}…` : uuid;
};
