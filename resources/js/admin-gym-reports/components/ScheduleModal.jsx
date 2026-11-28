import React, { useMemo, useState } from 'react';
import { CalendarClock, Loader2, Pause, Pencil, Play, Send, Trash2 } from 'lucide-react';
import Modal from './Modal';
import { formatRelativeTime } from '../formatters';

const FREQUENCIES = [
    { value: 'daily', label: 'Every day' },
    { value: 'weekly', label: 'Every week' },
    { value: 'monthly', label: 'Every month' },
];

const DAYS = [
    { value: 0, label: 'Sunday' },
    { value: 1, label: 'Monday' },
    { value: 2, label: 'Tuesday' },
    { value: 3, label: 'Wednesday' },
    { value: 4, label: 'Thursday' },
    { value: 5, label: 'Friday' },
    { value: 6, label: 'Saturday' },
];

const csrfToken = () => document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';

const browserTimezone = () => {
    try {
        return Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC';
    } catch {
        return 'UTC';
    }
};

const blankForm = () => ({
    id: null,
    name: '',
    frequency: 'weekly',
    day_of_week: 1,
    day_of_month: 1,
    send_at: '07:00',
    timezone: browserTimezone(),
    recipients: '',
});

const formFromSchedule = (schedule) => ({
    id: schedule.id,
    name: schedule.name,
    frequency: schedule.frequency,
    day_of_week: schedule.dayOfWeek ?? 1,
    day_of_month: schedule.dayOfMonth ?? 1,
    send_at: schedule.sendAt,
    timezone: schedule.timezone,
    recipients: schedule.recipients.join(', '),
});

const nextRunLabel = (schedule) => {
    if (!schedule.isActive) {
        return 'Paused';
    }
    if (!schedule.nextRunAt) {
        return 'Not scheduled';
    }

    return `Next ${new Date(schedule.nextRunAt).toLocaleString('en-GB', {
        weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit',
    })}`;
};

export default function ScheduleModal({ schedules, filters, filterSummary, storeUrl, onClose, onSchedulesChange }) {
    const [form, setForm] = useState(blankForm);
    const [showForm, setShowForm] = useState(schedules.length === 0);
    const [busy, setBusy] = useState(null);
    const [errors, setErrors] = useState({});
    const [notice, setNotice] = useState(null);

    const editing = form.id != null;
    const setField = (field, value) => setForm((current) => ({ ...current, [field]: value }));

    // A schedule keeps the filters it was saved with; editing one does not
    // silently re-point it at whatever the page is showing now.
    const filtersForSave = useMemo(() => {
        const { page, per_page: perPage, ...rest } = filters;

        return rest;
    }, [filters]);

    const request = async (url, method, body) => {
        const response = await fetch(url, {
            method,
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-CSRF-TOKEN': csrfToken(),
                'X-Requested-With': 'XMLHttpRequest',
            },
            body: body ? JSON.stringify(body) : undefined,
        });

        const data = await response.json().catch(() => ({}));
        if (!response.ok) {
            const error = new Error(data.message ?? `HTTP ${response.status}`);
            error.errors = data.errors ?? {};
            // A failed send still returns the updated list, so the row can show
            // the failure rather than its stale "last sent" state.
            error.data = data;
            throw error;
        }

        return data;
    };

    const submit = async (event) => {
        event.preventDefault();
        setBusy('save');
        setErrors({});
        setNotice(null);

        const payload = {
            report_key: 'gyms',
            name: form.name.trim(),
            frequency: form.frequency,
            day_of_week: form.frequency === 'weekly' ? Number(form.day_of_week) : null,
            day_of_month: form.frequency === 'monthly' ? Number(form.day_of_month) : null,
            send_at: form.send_at,
            timezone: form.timezone,
            recipients: form.recipients.split(/[,\s;]+/).map((item) => item.trim()).filter(Boolean),
        };

        // Only a new schedule picks up the page's current filters.
        if (!editing) {
            payload.filters = filtersForSave;
        }

        try {
            const data = editing
                ? await request(schedules.find((s) => s.id === form.id).urls.update, 'PUT', payload)
                : await request(storeUrl, 'POST', payload);

            onSchedulesChange(data.schedules);
            setForm(blankForm());
            setShowForm(false);
            setNotice(editing ? 'Schedule updated.' : 'Schedule created.');
        } catch (error) {
            setErrors(error.errors ?? {});
            if (Object.keys(error.errors ?? {}).length === 0) {
                setNotice(error.message);
            }
        } finally {
            setBusy(null);
        }
    };

    const act = async (schedule, action) => {
        setBusy(`${action}-${schedule.id}`);
        setNotice(null);

        try {
            if (action === 'delete') {
                const data = await request(schedule.urls.destroy, 'DELETE');
                onSchedulesChange(data.schedules);
                setNotice(`Deleted "${schedule.name}".`);
            } else if (action === 'toggle') {
                const data = await request(schedule.urls.update, 'PUT', { is_active: !schedule.isActive });
                onSchedulesChange(data.schedules);
            } else if (action === 'send') {
                const data = await request(schedule.urls.sendNow, 'POST');
                onSchedulesChange(data.schedules);
                setNotice(data.message);
            }
        } catch (error) {
            if (error.data?.schedules) {
                onSchedulesChange(error.data.schedules);
            }
            setNotice(error.message);
        } finally {
            setBusy(null);
        }
    };

    const fieldError = (field) => errors[field]?.[0] ?? errors[`${field}.0`]?.[0];

    return (
        <Modal
            title="Schedule this report"
            subtitle="Email the gym report to a list of addresses on a repeating cadence."
            onClose={onClose}
        >
            {notice && <p className="agr-notice">{notice}</p>}

            {schedules.length > 0 && (
                <ul className="agr-sched-list">
                    {schedules.map((schedule) => (
                        <li key={schedule.id} className={schedule.isActive ? '' : 'is-paused'}>
                            <div className="agr-sched-main">
                                <p className="agr-sched-name">{schedule.name}</p>
                                <p className="agr-sched-meta">{schedule.cadence}</p>
                                <p className="agr-sched-meta">{schedule.recipients.join(', ')}</p>
                                {schedule.filterSummary && (
                                    <p className="agr-sched-filters">{schedule.filterSummary}</p>
                                )}
                                <p className="agr-sched-run">
                                    {nextRunLabel(schedule)}
                                    {schedule.lastRunAt && (
                                        <span className={schedule.lastStatus === 'failed' ? 'is-failed' : ''}>
                                            {' · '}
                                            {schedule.lastStatus === 'failed' ? 'Last send failed' : 'Last sent'}
                                            {' '}
                                            {formatRelativeTime(schedule.lastRunAt)}
                                        </span>
                                    )}
                                </p>
                                {schedule.lastStatus === 'failed' && schedule.lastError && (
                                    <p className="agr-sched-error">{schedule.lastError}</p>
                                )}
                            </div>

                            <div className="agr-sched-actions">
                                <button
                                    type="button"
                                    className="agr-icon-btn"
                                    title="Send now"
                                    disabled={busy != null}
                                    onClick={() => act(schedule, 'send')}
                                >
                                    {busy === `send-${schedule.id}`
                                        ? <Loader2 size={15} className="agr-spin" aria-hidden="true" />
                                        : <Send size={15} aria-hidden="true" />}
                                    <span className="agr-sr">Send now</span>
                                </button>
                                <button
                                    type="button"
                                    className="agr-icon-btn"
                                    title={schedule.isActive ? 'Pause' : 'Resume'}
                                    disabled={busy != null}
                                    onClick={() => act(schedule, 'toggle')}
                                >
                                    {schedule.isActive ? <Pause size={15} aria-hidden="true" /> : <Play size={15} aria-hidden="true" />}
                                    <span className="agr-sr">{schedule.isActive ? 'Pause' : 'Resume'}</span>
                                </button>
                                <button
                                    type="button"
                                    className="agr-icon-btn"
                                    title="Edit"
                                    disabled={busy != null}
                                    onClick={() => { setForm(formFromSchedule(schedule)); setShowForm(true); setErrors({}); }}
                                >
                                    <Pencil size={15} aria-hidden="true" />
                                    <span className="agr-sr">Edit</span>
                                </button>
                                <button
                                    type="button"
                                    className="agr-icon-btn is-danger"
                                    title="Delete"
                                    disabled={busy != null}
                                    onClick={() => act(schedule, 'delete')}
                                >
                                    <Trash2 size={15} aria-hidden="true" />
                                    <span className="agr-sr">Delete</span>
                                </button>
                            </div>
                        </li>
                    ))}
                </ul>
            )}

            {!showForm ? (
                <button type="button" className="agr-primary-btn agr-sched-add" onClick={() => { setForm(blankForm()); setShowForm(true); }}>
                    <CalendarClock size={14} aria-hidden="true" />
                    New schedule
                </button>
            ) : (
                <form className="agr-sched-form" onSubmit={submit}>
                    <label className="agr-field">
                        <span>Name</span>
                        <input
                            type="text"
                            value={form.name}
                            maxLength={120}
                            placeholder="Monday gym roundup"
                            onChange={(event) => setField('name', event.target.value)}
                        />
                        {fieldError('name') && <em>{fieldError('name')}</em>}
                    </label>

                    <div className="agr-field-row">
                        <label className="agr-field">
                            <span>How often</span>
                            <select value={form.frequency} onChange={(event) => setField('frequency', event.target.value)}>
                                {FREQUENCIES.map((option) => (
                                    <option key={option.value} value={option.value}>{option.label}</option>
                                ))}
                            </select>
                        </label>

                        {form.frequency === 'weekly' && (
                            <label className="agr-field">
                                <span>On</span>
                                <select value={form.day_of_week} onChange={(event) => setField('day_of_week', event.target.value)}>
                                    {DAYS.map((day) => (
                                        <option key={day.value} value={day.value}>{day.label}</option>
                                    ))}
                                </select>
                            </label>
                        )}

                        {form.frequency === 'monthly' && (
                            <label className="agr-field">
                                <span>Day of month</span>
                                <select value={form.day_of_month} onChange={(event) => setField('day_of_month', event.target.value)}>
                                    {Array.from({ length: 28 }, (_, i) => i + 1).map((day) => (
                                        <option key={day} value={day}>{day}</option>
                                    ))}
                                </select>
                            </label>
                        )}

                        <label className="agr-field">
                            <span>Time</span>
                            <input type="time" value={form.send_at} onChange={(event) => setField('send_at', event.target.value)} />
                            {fieldError('send_at') && <em>{fieldError('send_at')}</em>}
                        </label>
                    </div>

                    <label className="agr-field">
                        <span>Time zone</span>
                        <input
                            type="text"
                            value={form.timezone}
                            placeholder="Europe/London"
                            onChange={(event) => setField('timezone', event.target.value)}
                        />
                        {fieldError('timezone') && <em>{fieldError('timezone')}</em>}
                    </label>

                    <label className="agr-field">
                        <span>Send to</span>
                        <textarea
                            rows={2}
                            value={form.recipients}
                            placeholder="ops@example.com, owner@example.com"
                            onChange={(event) => setField('recipients', event.target.value)}
                        />
                        {(fieldError('recipients') || errors['recipients.0']) && (
                            <em>{fieldError('recipients') ?? errors['recipients.0'][0]}</em>
                        )}
                    </label>

                    <p className="agr-sched-note">
                        {editing
                            ? 'This schedule keeps the filters it was saved with. Delete it and create a new one to use the filters on screen.'
                            : `Saves the filters on screen right now: ${filterSummary || 'no filters'}.`}
                    </p>

                    <div className="agr-sched-form-actions">
                        <button type="submit" className="agr-primary-btn" disabled={busy === 'save'}>
                            {busy === 'save' && <Loader2 size={14} className="agr-spin" aria-hidden="true" />}
                            {editing ? 'Save changes' : 'Create schedule'}
                        </button>
                        <button
                            type="button"
                            className="agr-ghost-btn"
                            onClick={() => { setShowForm(false); setForm(blankForm()); setErrors({}); }}
                        >
                            Cancel
                        </button>
                    </div>
                </form>
            )}
        </Modal>
    );
}
