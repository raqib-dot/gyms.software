// Date math for the schedule form. All helpers work on plain 'YYYY-MM-DD'
// strings in the gym's timezone — the server re-derives everything, these
// only drive the live preview/summary.

export const DAY_CODES = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];

export const DAY_LABELS = {
    mon: 'Mon', tue: 'Tue', wed: 'Wed', thu: 'Thu', fri: 'Fri', sat: 'Sat', sun: 'Sun',
};

const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

export const MAX_SESSIONS = 120;

const DATE_PATTERN = /^(\d{4})-(\d{2})-(\d{2})$/;

export function parseDate(value) {
    const match = DATE_PATTERN.exec(value ?? '');
    if (!match) {
        return null;
    }
    const date = new Date(Date.UTC(Number(match[1]), Number(match[2]) - 1, Number(match[3])));
    if (Number.isNaN(date.getTime())) {
        return null;
    }

    return date;
}

function toDateString(date) {
    const y = date.getUTCFullYear();
    const m = String(date.getUTCMonth() + 1).padStart(2, '0');
    const d = String(date.getUTCDate()).padStart(2, '0');

    return `${y}-${m}-${d}`;
}

export function dayCodeOf(dateString) {
    const date = parseDate(dateString);
    if (!date) {
        return null;
    }

    // getUTCDay: 0 = Sunday. DAY_CODES starts at Monday.
    return DAY_CODES[(date.getUTCDay() + 6) % 7];
}

/**
 * The list of session dates the current form would create, capped at
 * MAX_SESSIONS + 1 so callers can detect "too many".
 */
export function computeSessionDates(form) {
    const start = parseDate(form.start_date);
    if (!start) {
        return [];
    }

    const repeating = form.recurring && form.repeat_days.length > 0;
    if (!repeating) {
        return [form.start_date];
    }

    const wanted = new Set(form.repeat_days);
    const dates = [];

    if (form.ends_mode === 'after_sessions') {
        const target = Number(form.session_count);
        if (!Number.isInteger(target) || target < 1) {
            return [];
        }
        const cursor = new Date(start.getTime());
        for (let step = 0; step < 731 && dates.length < Math.min(target, MAX_SESSIONS + 1); step += 1) {
            if (wanted.has(DAY_CODES[(cursor.getUTCDay() + 6) % 7])) {
                dates.push(toDateString(cursor));
            }
            cursor.setUTCDate(cursor.getUTCDate() + 1);
        }

        return dates;
    }

    const until = parseDate(form.recurring_until);
    if (!until || until < start) {
        return [];
    }

    const cursor = new Date(start.getTime());
    while (cursor <= until && dates.length <= MAX_SESSIONS) {
        if (wanted.has(DAY_CODES[(cursor.getUTCDay() + 6) % 7])) {
            dates.push(toDateString(cursor));
        }
        cursor.setUTCDate(cursor.getUTCDate() + 1);
    }

    return dates;
}

export function formatDateLong(dateString) {
    const date = parseDate(dateString);
    if (!date) {
        return null;
    }
    const dayName = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'][date.getUTCDay()];

    return `${dayName}, ${date.getUTCDate()} ${MONTHS[date.getUTCMonth()]} ${date.getUTCFullYear()}`;
}

export function formatDateShort(dateString) {
    const date = parseDate(dateString);
    if (!date) {
        return null;
    }

    return `${date.getUTCDate()} ${MONTHS[date.getUTCMonth()]} ${date.getUTCFullYear()}`;
}

export function formatTime(timeString) {
    const match = /^(\d{2}):(\d{2})$/.exec(timeString ?? '');
    if (!match) {
        return null;
    }
    const hours = Number(match[1]);
    const suffix = hours >= 12 ? 'PM' : 'AM';
    const displayHours = hours % 12 === 0 ? 12 : hours % 12;

    return `${String(displayHours).padStart(2, '0')}:${match[2]} ${suffix}`;
}

export function addMinutesToTime(timeString, minutes) {
    const match = /^(\d{2}):(\d{2})$/.exec(timeString ?? '');
    if (!match) {
        return null;
    }
    const total = ((Number(match[1]) * 60 + Number(match[2]) + Number(minutes)) % 1440 + 1440) % 1440;

    return `${String(Math.floor(total / 60)).padStart(2, '0')}:${String(total % 60).padStart(2, '0')}`;
}

/** "Every Tue, Thu, Sat until 28 Jun 2025" — or null for one-off sessions. */
export function recurrenceLabel(form) {
    if (!form.recurring || form.repeat_days.length === 0) {
        return null;
    }

    const days = DAY_CODES.filter((code) => form.repeat_days.includes(code))
        .map((code) => DAY_LABELS[code])
        .join(', ');

    if (form.ends_mode === 'after_sessions') {
        const count = Number(form.session_count);

        return Number.isInteger(count) && count > 0
            ? `Every ${days}, ${count} sessions`
            : `Every ${days}`;
    }

    const until = formatDateShort(form.recurring_until);

    return until ? `Every ${days} until ${until}` : `Every ${days}`;
}

export function timeOptions() {
    const options = [];
    for (let minutes = 5 * 60; minutes <= 22 * 60; minutes += 15) {
        const value = `${String(Math.floor(minutes / 60)).padStart(2, '0')}:${String(minutes % 60).padStart(2, '0')}`;
        options.push({ value, label: formatTime(value) });
    }

    return options;
}

export const DURATION_OPTIONS = [15, 30, 45, 60, 75, 90, 120, 150, 180, 240];

export const CHECKIN_OPTIONS = [
    { value: 5, label: '5 minutes before start' },
    { value: 10, label: '10 minutes before start' },
    { value: 15, label: '15 minutes before start' },
    { value: 30, label: '30 minutes before start' },
    { value: 60, label: '1 hour before start' },
];

export const BOOKING_CLOSE_OPTIONS = [
    { value: 0, label: 'At start time' },
    { value: 30, label: '30 minutes before start' },
    { value: 60, label: '1 hour before start' },
    { value: 120, label: '2 hours before start' },
    { value: 240, label: '4 hours before start' },
    { value: 720, label: '12 hours before start' },
    { value: 1440, label: '24 hours before start' },
];
