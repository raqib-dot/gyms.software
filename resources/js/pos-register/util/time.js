// @ts-check

const formatter = (() => {
    try {
        return new Intl.RelativeTimeFormat('en', { numeric: 'auto' });
    } catch (_e) {
        return null;
    }
})();

/**
 * Compact, relative-time formatter for Order Hub rows and the like.
 * Returns "Just now", "5 min ago", "2 hr ago", "Yesterday", or a fallback date.
 *
 * @param {string|Date|null|undefined} input
 */
export function relativeTime(input) {
    if (!input) return '';
    const date = input instanceof Date ? input : new Date(String(input));
    if (Number.isNaN(date.getTime())) return '';
    const diff = (date.getTime() - Date.now()) / 1000;
    const abs = Math.abs(diff);

    if (abs < 30) return 'Just now';
    if (abs < 60) return formatter ? formatter.format(Math.round(diff), 'second') : `${Math.round(abs)}s`;
    if (abs < 3600) return formatter ? formatter.format(Math.round(diff / 60), 'minute') : `${Math.round(abs / 60)} min`;
    if (abs < 86400) return formatter ? formatter.format(Math.round(diff / 3600), 'hour') : `${Math.round(abs / 3600)} hr`;
    if (abs < 86400 * 7) return formatter ? formatter.format(Math.round(diff / 86400), 'day') : `${Math.round(abs / 86400)}d`;
    return date.toLocaleDateString();
}

/**
 * Today's date at the gym, as Y-m-d.
 *
 * The server reads a Y-m-d as a day in the gym's time zone, so this has to be
 * the gym's calendar day. `toISOString()` gives the UTC day instead, which is
 * a different day for a US gym every evening and for a UK gym just after
 * midnight in summer.
 *
 * With no zone, or one this browser does not know, it falls back to the
 * device's own day: a till sits in the gym, so that is nearly always right,
 * and it is never further out than UTC would be.
 *
 * @param {string} [timeZone]  IANA name, e.g. 'Europe/London'
 * @param {Date} [now]
 * @returns {string}
 */
export function todayInTimeZone(timeZone, now = new Date()) {
    const zone = String(timeZone || '').trim();
    if (zone) {
        try {
            const parts = new Intl.DateTimeFormat('en-GB', {
                timeZone: zone,
                year: 'numeric',
                month: '2-digit',
                day: '2-digit',
            }).formatToParts(now);
            const pick = (type) => parts.find((p) => p.type === type)?.value || '';
            const ymd = `${pick('year')}-${pick('month')}-${pick('day')}`;
            if (/^\d{4}-\d{2}-\d{2}$/.test(ymd)) return ymd;
        } catch (_e) { /* unknown zone: use the device's day below */ }
    }

    const pad = (n) => String(n).padStart(2, '0');
    return `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())}`;
}
