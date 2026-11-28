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

export const formatLogTime = (iso) => {
    if (!iso) {
        return '-';
    }
    const date = new Date(iso);
    if (Number.isNaN(date.getTime())) {
        return iso;
    }
    return date.toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit', second: '2-digit' });
};

const pad2 = (value) => String(value).padStart(2, '0');

/** HH:MM:SS; days roll into hours. */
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
 * Seconds a launch has been running: from started_at until finished/failed,
 * or until now while it is still in flight.
 */
export const durationSeconds = (status, nowMs = Date.now()) => {
    if (!status?.started_at) {
        return null;
    }
    const start = new Date(status.started_at).getTime();
    if (Number.isNaN(start)) {
        return null;
    }
    const endIso = status.finished_at || status.failed_at;
    let end = endIso ? new Date(endIso).getTime() : NaN;
    if (Number.isNaN(end)) {
        const terminal = status.status === 'succeeded' || status.status === 'failed';
        end = terminal && status.updated_at ? new Date(status.updated_at).getTime() : nowMs;
    }
    return Math.max(0, Math.round((end - start) / 1000));
};

export const titleCase = (value) => String(value || '')
    .replace(/_/g, ' ')
    .replace(/\b\w/g, (letter) => letter.toUpperCase());

/** Plain-text rendering of the diagnostic log (what "Copy Log" copies). */
export const diagnosticLogText = (events) => {
    if (!Array.isArray(events) || events.length === 0) {
        return 'No diagnostic events yet.';
    }
    return events.map((entry) => {
        const at = entry.at || '-';
        const level = String(entry.level || 'info').toUpperCase();
        const step = entry.step ? ` [${entry.step}]` : '';
        const message = entry.message || '';
        const context = entry.context && Object.keys(entry.context).length > 0
            ? ` ${JSON.stringify(entry.context)}`
            : '';
        return `${at} ${level}${step} ${message}${context}`;
    }).join('\n');
};
