import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import {
    ArrowLeft, Calendar, CalendarPlus, Check, Clock, FileText,
    Globe, Loader2, MapPin, Save, Users, UserRound,
} from 'lucide-react';
import { Field, IconInput, IconSelect } from './components/fields';
import RepeatPlanner from './components/RepeatPlanner';
import SummaryRail from './components/SummaryRail';
import {
    computeSessionDates, formatDateLong, formatTime, timeOptions,
    DURATION_OPTIONS, MAX_SESSIONS,
} from './lib';

const csrfToken = () => document.querySelector('meta[name="csrf-token"]')?.content ?? '';

const CUSTOM_LOCATION = '__custom';

/** Next quarter-hour at least 1h away, kept inside the 05:00–22:00 grid. */
const defaultStart = (today) => {
    const now = new Date();
    const rounded = Math.ceil((now.getHours() * 60 + now.getMinutes() + 60) / 15) * 15;
    if (rounded > 22 * 60) {
        const tomorrow = new Date(now.getTime() + 24 * 60 * 60 * 1000);
        const pad = (n) => String(n).padStart(2, '0');

        return {
            date: `${tomorrow.getFullYear()}-${pad(tomorrow.getMonth() + 1)}-${pad(tomorrow.getDate())}`,
            time: '07:00',
        };
    }
    const minutes = Math.max(rounded, 5 * 60);

    return {
        date: today,
        time: `${String(Math.floor(minutes / 60)).padStart(2, '0')}:${String(minutes % 60).padStart(2, '0')}`,
    };
};

const emptyForm = (payload) => {
    const start = defaultStart(payload.today);

    return {
        gym_class_id: '',
        trainer_id: payload.viewer.isTrainer ? String(payload.viewer.id) : '',
        start_date: start.date,
        start_time: start.time,
        duration_minutes: String(payload.defaults.duration),
        capacity: String(payload.defaults.capacity),
        location: '',
        location_custom: (payload.locations ?? []).length === 0,
        notes: '',
        recurring: false,
        repeat_days: [],
        ends_mode: 'on_date',
        recurring_until: '',
        session_count: '6',
        checkin_opens_minutes: String(payload.defaults.checkinOpensMinutes),
        booking_closes_minutes: String(payload.defaults.bookingClosesMinutes),
        allows_waitlist: true,
    };
};

const restoreDraft = (payload, base) => {
    try {
        const raw = window.localStorage.getItem(payload.draftKey);
        if (!raw) {
            return null;
        }
        const parsed = JSON.parse(raw);
        if (!parsed || typeof parsed.form !== 'object') {
            return null;
        }
        const form = { ...base };
        Object.keys(base).forEach((key) => {
            if (key in parsed.form && typeof parsed.form[key] === typeof base[key]) {
                form[key] = parsed.form[key];
            }
        });

        return form;
    } catch {
        return null;
    }
};

export default function ScheduleCreateApp({ payload }) {
    const [form, setForm] = useState(() => {
        const base = emptyForm(payload ?? { today: '', viewer: {}, defaults: {}, locations: [] });

        return (payload && restoreDraft(payload, base)) ?? base;
    });
    const [fromDraft, setFromDraft] = useState(() => Boolean(payload && restoreDraft(payload, emptyForm(payload))));
    const [errors, setErrors] = useState({});
    const [submitError, setSubmitError] = useState(null);
    const [submitting, setSubmitting] = useState(false);
    const [draftSavedAt, setDraftSavedAt] = useState(null);
    const [availability, setAvailability] = useState({ state: 'idle', conflicts: [], truncated: false });
    const availabilityRequest = useRef(0);

    const classTypes = payload?.classTypes ?? [];
    const trainers = payload?.trainers ?? [];
    const locations = payload?.locations ?? [];

    const onChange = useCallback((name, value) => {
        // Updater functions keep rapid toggles safe under React's event batching.
        setForm((current) => ({
            ...current,
            [name]: typeof value === 'function' ? value(current[name]) : value,
        }));
        setErrors((current) => {
            if (!current[name]) {
                return current;
            }
            const next = { ...current };
            delete next[name];

            return next;
        });
    }, []);

    // Selecting a class type pulls in its defaults.
    const onClassTypeChange = (name, value) => {
        const classType = classTypes.find((entry) => String(entry.id) === String(value));
        setForm((current) => {
            const next = { ...current, gym_class_id: value };
            if (!classType) {
                return next;
            }
            if (classType.durationMinutes && DURATION_OPTIONS.includes(classType.durationMinutes)) {
                next.duration_minutes = String(classType.durationMinutes);
            }
            if (classType.capacity) {
                next.capacity = String(classType.capacity);
            }
            if (classType.location) {
                next.location = classType.location;
                next.location_custom = !locations.some(
                    (known) => known.toLowerCase() === classType.location.toLowerCase(),
                );
            }
            if (
                classType.defaultTrainerId
                && !payload.viewer.isTrainer
                && trainers.some((trainer) => trainer.id === classType.defaultTrainerId)
            ) {
                next.trainer_id = String(classType.defaultTrainerId);
            }
            next.allows_waitlist = Boolean(classType.allowsWaitlist);

            return next;
        });
        setErrors((current) => {
            const next = { ...current };
            delete next.gym_class_id;

            return next;
        });
    };

    const selectedClass = useMemo(
        () => classTypes.find((entry) => String(entry.id) === String(form.gym_class_id)) ?? null,
        [classTypes, form.gym_class_id],
    );
    const trainerName = useMemo(
        () => trainers.find((trainer) => String(trainer.id) === String(form.trainer_id))?.name ?? null,
        [trainers, form.trainer_id],
    );

    const sessionDates = useMemo(() => computeSessionDates(form), [
        form.start_date, form.recurring, form.repeat_days, form.ends_mode,
        form.recurring_until, form.session_count,
    ]);

    const validate = () => {
        const found = {};
        if (form.gym_class_id === '') {
            found.gym_class_id = 'Select a class type.';
        }
        if (!/^\d{4}-\d{2}-\d{2}$/.test(form.start_date)) {
            found.start_date = 'Pick a start date.';
        } else if (payload.today && form.start_date < payload.today) {
            found.start_date = 'The start date is in the past.';
        }
        if (form.start_time === '') {
            found.start_time = 'Pick a start time.';
        }
        const duration = Number(form.duration_minutes);
        if (!Number.isInteger(duration) || duration < 15 || duration > 240) {
            found.duration_minutes = 'Pick a duration between 15 and 240 minutes.';
        }
        const capacity = Number(form.capacity);
        if (!Number.isInteger(capacity) || capacity < 1 || capacity > 100) {
            found.capacity = 'Enter a capacity between 1 and 100.';
        }
        if (form.recurring) {
            if (form.repeat_days.length === 0) {
                found.repeat_days = 'Pick at least one day.';
            }
            if (form.ends_mode === 'on_date') {
                if (!/^\d{4}-\d{2}-\d{2}$/.test(form.recurring_until)) {
                    found.recurring_until = 'Pick an end date.';
                } else if (form.recurring_until < form.start_date) {
                    found.recurring_until = 'The end date is before the start date.';
                }
            } else {
                const count = Number(form.session_count);
                if (!Number.isInteger(count) || count < 2 || count > MAX_SESSIONS) {
                    found.session_count = `Enter between 2 and ${MAX_SESSIONS} sessions.`;
                }
            }
            if (form.repeat_days.length > 0 && Object.keys(found).length === 0 && sessionDates.length === 0) {
                found.recurring_until = 'No sessions fall in this range on the days you picked.';
            }
            if (sessionDates.length > MAX_SESSIONS) {
                found.recurring_until = `This repeat would create more than ${MAX_SESSIONS} sessions.`;
            }
        }

        return found;
    };

    const ready = Object.keys(validate()).length === 0;

    // Availability check against existing sessions (trainer + studio clashes).
    const availabilitySignature = JSON.stringify({
        trainer: form.trainer_id,
        location: form.location.trim().toLowerCase(),
        duration: form.duration_minutes,
        time: form.start_time,
        dates: sessionDates.slice(0, MAX_SESSIONS),
    });

    useEffect(() => {
        if (!payload) {
            return undefined;
        }
        const hasSubject = form.trainer_id !== '' || form.location.trim() !== '';
        const duration = Number(form.duration_minutes);
        if (!hasSubject || sessionDates.length === 0 || sessionDates.length > MAX_SESSIONS
            || !Number.isInteger(duration) || duration < 15 || form.start_time === '') {
            setAvailability({ state: 'idle', conflicts: [], truncated: false });

            return undefined;
        }

        setAvailability({ state: 'checking', conflicts: [], truncated: false });
        const requestId = availabilityRequest.current + 1;
        availabilityRequest.current = requestId;

        const timer = window.setTimeout(async () => {
            try {
                const response = await fetch(payload.urls.availability, {
                    method: 'POST',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': csrfToken(),
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    body: JSON.stringify({
                        trainer_id: form.trainer_id === '' ? null : Number(form.trainer_id),
                        location: form.location.trim() === '' ? null : form.location.trim(),
                        duration_minutes: duration,
                        dates: sessionDates.slice(0, MAX_SESSIONS).map((date) => `${date} ${form.start_time}`),
                    }),
                });
                if (!response.ok) {
                    throw new Error(`HTTP ${response.status}`);
                }
                const body = await response.json();
                if (availabilityRequest.current !== requestId) {
                    return;
                }
                const conflicts = body.conflicts ?? [];
                setAvailability({
                    state: conflicts.length > 0 ? 'conflicts' : 'clear',
                    conflicts,
                    truncated: conflicts.length >= 20,
                });
            } catch {
                if (availabilityRequest.current === requestId) {
                    setAvailability({ state: 'idle', conflicts: [], truncated: false });
                }
            }
        }, 500);

        return () => window.clearTimeout(timer);
    }, [availabilitySignature]);

    const saveDraft = () => {
        try {
            window.localStorage.setItem(payload.draftKey, JSON.stringify({ form, savedAt: Date.now() }));
            setDraftSavedAt(Date.now());
            window.setTimeout(() => setDraftSavedAt(null), 3000);
        } catch {
            setSubmitError('The draft could not be saved in this browser.');
        }
    };

    const discardDraft = () => {
        try {
            window.localStorage.removeItem(payload.draftKey);
        } catch {
            // Storage unavailable — nothing to discard.
        }
        setForm(emptyForm(payload));
        setFromDraft(false);
        setErrors({});
    };

    const submit = async () => {
        if (submitting) {
            return;
        }
        setSubmitError(null);

        const found = validate();
        if (Object.keys(found).length > 0) {
            setErrors(found);

            return;
        }

        const body = {
            gym_class_id: Number(form.gym_class_id),
            trainer_id: form.trainer_id === '' ? null : Number(form.trainer_id),
            start_time: `${form.start_date} ${form.start_time}`,
            duration_minutes: Number(form.duration_minutes),
            capacity: Number(form.capacity),
            location: form.location.trim() === '' ? null : form.location.trim(),
            notes: form.notes.trim() === '' ? null : form.notes.trim(),
            checkin_opens_minutes: Number(form.checkin_opens_minutes),
            booking_closes_minutes: Number(form.booking_closes_minutes),
            allows_waitlist: form.allows_waitlist,
            recurring: form.recurring,
        };
        if (form.recurring) {
            body.repeat_days = form.repeat_days;
            body.ends_mode = form.ends_mode;
            if (form.ends_mode === 'on_date') {
                body.recurring_until = form.recurring_until;
            } else {
                body.session_count = Number(form.session_count);
            }
        }

        setSubmitting(true);
        try {
            const response = await fetch(payload.urls.store, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrfToken(),
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify(body),
            });

            if (response.status === 422) {
                const responseBody = await response.json();
                const flat = {};
                Object.entries(responseBody.errors ?? {}).forEach(([field, messages]) => {
                    const key = field.split('.')[0];
                    if (!flat[key]) {
                        flat[key] = Array.isArray(messages) ? messages[0] : String(messages);
                    }
                });
                if (flat.start_time) {
                    flat.start_date = flat.start_date ?? flat.start_time;
                }
                setErrors(flat);
                if (Object.keys(flat).length === 0) {
                    setSubmitError(responseBody.message ?? 'The schedule could not be created. Check the form and try again.');
                }
                setSubmitting(false);

                return;
            }

            if (!response.ok) {
                throw new Error(`HTTP ${response.status}`);
            }

            const responseBody = await response.json();
            try {
                window.localStorage.removeItem(payload.draftKey);
            } catch {
                // Storage unavailable — the redirect still proceeds.
            }
            window.location.assign(responseBody.redirect ?? payload.urls.index);
        } catch (submitFailure) {
            console.error('Schedule create failed.', submitFailure);
            setSubmitError('The schedule could not be created — the request failed. Check your connection and try again.');
            setSubmitting(false);
        }
        // Keep the button disabled through the redirect on success.
    };

    if (!payload) {
        return (
            <div className="schedule-create">
                <section className="scc-card">
                    <h1 className="scc-card-title">Schedule a Class</h1>
                    <p className="scc-card-sub">The page data could not be loaded. Refresh the page to try again.</p>
                </section>
            </div>
        );
    }

    const firstSessionDate = sessionDates[0] ?? null;
    const startHelp = firstSessionDate && form.start_time !== ''
        ? `Class will start on ${formatDateLong(firstSessionDate)} at ${formatTime(form.start_time)} ${payload.timezone.label.includes('(') ? payload.timezone.label.split('(')[1].replace(')', '') : ''}`.trimEnd()
        : null;

    return (
        <div className="schedule-create">
            <header className="scc-header">
                <div>
                    <h1 className="scc-title">Schedule a Class</h1>
                    <p className="scc-sub">Create and manage class sessions for your members.</p>
                </div>
                <span className="scc-header-spacer" />
                <a className="scc-btn scc-btn-ghost" href={payload.urls.index}>
                    <ArrowLeft size={15} aria-hidden="true" /> Back
                </a>
            </header>

            {fromDraft && (
                <div className="scc-draft-notice" role="status">
                    <FileText size={14} aria-hidden="true" />
                    Draft restored from your last visit.
                    <span className="scc-draft-notice-spacer" />
                    <button type="button" className="scc-draft-discard" onClick={discardDraft}>
                        Discard draft
                    </button>
                </div>
            )}

            <div className="scc-layout">
                <section className="scc-card">
                    <div className="scc-card-head">
                        <span className="scc-card-head-icon" aria-hidden="true">
                            <Calendar size={17} />
                        </span>
                        <div>
                            <h2 className="scc-card-title">Session Details</h2>
                            <p className="scc-card-sub">Fill in the details for your class session.</p>
                        </div>
                        <span className="scc-card-head-spacer" />
                        <span className="scc-tz-chip">
                            <Globe size={13} aria-hidden="true" />
                            Time zone: {payload.timezone.label}
                        </span>
                    </div>

                    <div className="scc-form">
                        <div className="scc-row scc-row-2">
                            <Field name="gym_class_id" label="Class Type" error={errors.gym_class_id}>
                                <IconSelect
                                    name="gym_class_id"
                                    icon={UserRound}
                                    value={form.gym_class_id}
                                    onChange={onClassTypeChange}
                                    error={errors.gym_class_id}
                                >
                                    <option value="">Select a class type</option>
                                    {classTypes.map((classType) => (
                                        <option key={classType.id} value={classType.id}>{classType.name}</option>
                                    ))}
                                </IconSelect>
                            </Field>

                            <Field name="trainer_id" label="Trainer" optionalTag error={errors.trainer_id}>
                                <IconSelect
                                    name="trainer_id"
                                    icon={UserRound}
                                    value={form.trainer_id}
                                    onChange={onChange}
                                    error={errors.trainer_id}
                                    disabled={payload.viewer.isTrainer}
                                    clearable
                                >
                                    <option value="">Unassigned</option>
                                    {trainers.map((trainer) => (
                                        <option key={trainer.id} value={trainer.id}>{trainer.name}</option>
                                    ))}
                                </IconSelect>
                            </Field>
                        </div>

                        <div className="scc-row scc-row-3">
                            <Field name="start_date" label="Start date" error={errors.start_date}>
                                <IconInput
                                    name="start_date"
                                    icon={Calendar}
                                    type="date"
                                    value={form.start_date}
                                    min={payload.today}
                                    onChange={onChange}
                                    error={errors.start_date}
                                />
                            </Field>

                            <Field name="start_time" label="Start time" error={errors.start_time}>
                                <IconSelect
                                    name="start_time"
                                    icon={Clock}
                                    value={form.start_time}
                                    onChange={onChange}
                                    error={errors.start_time}
                                >
                                    {!timeOptions().some((option) => option.value === form.start_time) && (
                                        <option value={form.start_time}>{formatTime(form.start_time) ?? form.start_time}</option>
                                    )}
                                    {timeOptions().map((option) => (
                                        <option key={option.value} value={option.value}>{option.label}</option>
                                    ))}
                                </IconSelect>
                            </Field>

                            <Field name="duration_minutes" label="Duration (mins)" error={errors.duration_minutes}>
                                <IconSelect
                                    name="duration_minutes"
                                    icon={Clock}
                                    value={form.duration_minutes}
                                    onChange={onChange}
                                    error={errors.duration_minutes}
                                >
                                    {DURATION_OPTIONS.map((minutes) => (
                                        <option key={minutes} value={minutes}>{minutes}</option>
                                    ))}
                                </IconSelect>
                            </Field>
                        </div>

                        {startHelp && <p className="scc-help" style={{ marginTop: -8 }}>{startHelp}</p>}

                        <div className="scc-row scc-row-cap-loc">
                            <Field
                                name="capacity"
                                label="Capacity"
                                error={errors.capacity}
                                help="Maximum number of participants"
                            >
                                <IconInput
                                    name="capacity"
                                    icon={Users}
                                    type="number"
                                    min={1}
                                    max={100}
                                    value={form.capacity}
                                    onChange={onChange}
                                    error={errors.capacity}
                                />
                            </Field>

                            <Field
                                name="location"
                                label="Location / Studio"
                                optionalTag
                                error={errors.location}
                                help="Select the studio or location for this class"
                            >
                                {form.location_custom ? (
                                    <IconInput
                                        name="location"
                                        icon={MapPin}
                                        value={form.location}
                                        onChange={onChange}
                                        error={errors.location}
                                        placeholder="e.g. Studio A"
                                    />
                                ) : (
                                    <IconSelect
                                        name="location"
                                        icon={MapPin}
                                        value={form.location}
                                        onChange={(name, value) => {
                                            if (value === CUSTOM_LOCATION) {
                                                setForm((current) => ({ ...current, location: '', location_custom: true }));

                                                return;
                                            }
                                            onChange(name, value);
                                        }}
                                        error={errors.location}
                                    >
                                        <option value="">No location</option>
                                        {locations.map((location) => (
                                            <option key={location} value={location}>{location}</option>
                                        ))}
                                        <option value={CUSTOM_LOCATION}>Custom location…</option>
                                    </IconSelect>
                                )}
                            </Field>
                        </div>

                        <Field name="notes" label="Notes" optionalTag error={errors.notes}>
                            <textarea
                                id="scc-notes"
                                className={`scc-input scc-textarea${errors.notes ? ' has-error' : ''}`}
                                value={form.notes}
                                maxLength={500}
                                placeholder="Anything members or staff should know about this session…"
                                onChange={(event) => onChange('notes', event.target.value)}
                            />
                            <div className="scc-help-row">
                                <p className="scc-help">Additional information for staff and members</p>
                                <span className="scc-char-count">{form.notes.length}/500</span>
                            </div>
                        </Field>

                        <RepeatPlanner
                            form={form}
                            onChange={onChange}
                            errors={errors}
                            sessionCount={sessionDates.length}
                        />
                    </div>
                </section>

                <SummaryRail
                    form={form}
                    onChange={onChange}
                    className={selectedClass?.name ?? null}
                    trainerName={trainerName}
                    firstSessionDate={firstSessionDate}
                    sessionCount={sessionDates.length}
                    availability={availability}
                    ready={ready}
                />
            </div>

            <footer className="scc-footer">
                {submitError && <p className="scc-footer-error" role="alert">{submitError}</p>}
                {draftSavedAt && (
                    <p className="scc-footer-saved" role="status">
                        <Check size={14} aria-hidden="true" /> Draft saved
                    </p>
                )}
                <a className="scc-btn scc-btn-ghost" href={payload.urls.index}>Cancel</a>
                <button type="button" className="scc-btn scc-btn-ghost" onClick={saveDraft}>
                    <Save size={15} aria-hidden="true" /> Save draft
                </button>
                <button type="button" className="scc-btn scc-btn-primary" disabled={submitting} onClick={submit}>
                    {submitting
                        ? <Loader2 size={15} className="scc-spin" aria-hidden="true" />
                        : <CalendarPlus size={15} aria-hidden="true" />}
                    {submitting ? 'Scheduling…' : 'Create schedule'}
                </button>
            </footer>
        </div>
    );
}
