// Where the booking history's period filter starts, counted from the gym's
// date.
//
// Each row's date is the gym's local date (MemberBookingsPayload). The
// cut-off used to come from new Date().toISOString(), which is the UTC date:
// a day out for a UK gym just after midnight in summer, or for a member
// abroad. "This year" used the browser's year the same way.

const ISO_DATE = /^\d{4}-\d{2}-\d{2}$/;

function browserToday(now) {
    const pad = (value) => String(value).padStart(2, '0');

    return `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())}`;
}

/**
 * The first date (YYYY-MM-DD) the period includes, or null for all time.
 *
 * @param {string} period '30', '90', 'year' or 'all'
 * @param {string|null|undefined} today the gym's date from the server
 */
export function historyPeriodStart(period, today, now = new Date()) {
    const base = ISO_DATE.test(String(today ?? '')) ? String(today) : browserToday(now);

    if (period === 'year') {
        return `${base.slice(0, 4)}-01-01`;
    }

    const days = { 30: 30, 90: 90 }[period];
    if (!days) {
        return null;
    }

    // Plain calendar arithmetic on the date itself, so no time zone can move it.
    const [year, month, day] = base.split('-').map(Number);
    const date = new Date(Date.UTC(year, month - 1, day));
    date.setUTCDate(date.getUTCDate() - days);

    return date.toISOString().slice(0, 10);
}
