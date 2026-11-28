import React, { useCallback, useMemo, useState } from 'react';
import {
    Activity, ArrowLeft, BarChart3, CalendarCheck, CalendarDays, Check, ChevronDown, Clock, Copy,
    Eye, Info, Loader2, MapPin, Repeat, Settings2, Trash2, Users, UserRound, X, Zap,
} from 'lucide-react';
import { Field, IconInput, IconSelect } from '../classes-create/components/fields';
import TagsInput from '../classes-create/components/TagsInput';

const csrfToken = () => document.querySelector('meta[name="csrf-token"]')?.content ?? '';

const HEX_PATTERN = /^#[0-9a-fA-F]{6}$/;
const DESCRIPTION_MAX = 500;

const formFromClass = (details) => ({
    name: details.name ?? '',
    category: details.category ?? '',
    default_trainer_id: details.default_trainer_id === null || details.default_trainer_id === undefined
        ? ''
        : String(details.default_trainer_id),
    color: details.color ?? '#3B82F6',
    duration_minutes: details.duration_minutes === null || details.duration_minutes === undefined
        ? ''
        : String(details.duration_minutes),
    max_capacity: details.max_capacity === null || details.max_capacity === undefined
        ? ''
        : String(details.max_capacity),
    location: details.location ?? '',
    difficulty_level: details.difficulty_level ?? '',
    tags: details.tags ?? [],
    description: details.description ?? '',
    requires_booking: Boolean(details.requires_booking),
    allows_waitlist: Boolean(details.allows_waitlist),
    is_active: Boolean(details.is_active),
    is_visible: Boolean(details.is_visible),
    cancellation_hours: String(details.cancellation_hours ?? 0),
    booking_closes_hours: String(details.booking_closes_hours ?? 0),
});

/* Input with a fixed unit label on the right (mins / members). */
function UnitInput({ name, icon: Icon, unit, value, onChange, error, min, max }) {
    return (
        <div className="cc-control">
            {Icon && (
                <span className="cc-control-icon" aria-hidden="true">
                    <Icon size={15} />
                </span>
            )}
            <input
                id={`cc-${name}`}
                className={`cc-input ce-input-unit${error ? ' has-error' : ''}`}
                type="number"
                value={value}
                min={min}
                max={max}
                onChange={(event) => onChange(name, event.target.value)}
            />
            <span className="ce-unit" aria-hidden="true">{unit}</span>
        </div>
    );
}

function CardHead({ icon: Icon, title, sub, children }) {
    return (
        <div className="ce-card-head">
            <span className="ce-card-icon" aria-hidden="true">
                <Icon size={17} />
            </span>
            <div className="ce-card-copy">
                <h2 className="cc-card-title">{title}</h2>
                <p className="ce-card-sub">{sub}</p>
            </div>
            {children}
        </div>
    );
}

function SettingToggle({ name, icon: Icon, label, sub, checked, onChange }) {
    return (
        <div className="ce-setting-tile">
            <span className="ce-setting-icon" aria-hidden="true">
                {Icon && <Icon size={16} />}
            </span>
            <div className="cc-toggle-copy">
                <p className="cc-toggle-label" id={`cc-${name}-label`}>{label}</p>
                <p className="cc-toggle-sub">{sub}</p>
            </div>
            <button
                type="button"
                role="switch"
                aria-checked={checked}
                aria-labelledby={`cc-${name}-label`}
                className={`cc-switch${checked ? ' is-on' : ''}`}
                onClick={() => onChange(name, !checked)}
            >
                <span className="cc-switch-knob" aria-hidden="true" />
            </button>
        </div>
    );
}

function BookingRow({ icon: Icon, label, children }) {
    return (
        <div className="ce-booking-row">
            <span className="ce-booking-icon" aria-hidden="true">
                <Icon size={15} />
            </span>
            <span className="ce-booking-label">{label}</span>
            {children}
        </div>
    );
}

function BookingSelect({ name, value, onChange, children }) {
    return (
        <div className="ce-booking-select">
            <select
                className="cc-input cc-select ce-booking-input"
                aria-label={name.replace(/_/g, ' ')}
                value={value}
                onChange={(event) => onChange(name, event.target.value)}
            >
                {children}
            </select>
            <span className="cc-select-chevron" aria-hidden="true">
                <ChevronDown size={15} />
            </span>
        </div>
    );
}

function StatTile({ label, value }) {
    return (
        <div className="ce-stat">
            <p className="ce-stat-label">{label}</p>
            <p className="ce-stat-value">{value}</p>
        </div>
    );
}

export default function ClassEditApp({ payload }) {
    const details = payload?.class;
    const [form, setForm] = useState(() => (details ? formFromClass(details) : null));
    const [errors, setErrors] = useState({});
    const [submitError, setSubmitError] = useState(null);
    const [submitting, setSubmitting] = useState(false);
    const [deleting, setDeleting] = useState(false);
    const [deleteOpen, setDeleteOpen] = useState(false);
    const [copied, setCopied] = useState(false);

    const onChange = useCallback((name, value) => {
        setForm((current) => ({ ...current, [name]: value }));
        setErrors((current) => {
            if (!current[name]) {
                return current;
            }
            const next = { ...current };
            delete next[name];

            return next;
        });
    }, []);

    const categories = payload?.categories ?? [];
    const trainers = payload?.trainers ?? [];
    const difficulties = payload?.difficulties ?? [];
    const stats = payload?.stats;

    const categoryLabel = useMemo(
        () => categories.find((category) => category.value === form?.category)?.label ?? null,
        [categories, form?.category],
    );

    if (!payload || !form) {
        return (
            <div className="classes-create classes-edit">
                <section className="cc-card">
                    <h1 className="cc-card-title">Edit Class Type</h1>
                    <p className="cc-card-sub">The page data could not be loaded. Refresh the page to try again.</p>
                </section>
            </div>
        );
    }

    const copyReference = async () => {
        try {
            await navigator.clipboard.writeText(payload.class.reference);
            setCopied(true);
            window.setTimeout(() => setCopied(false), 1600);
        } catch {
            // Clipboard unavailable (permissions / non-secure context) — nothing to do.
        }
    };

    const validate = () => {
        const found = {};
        if (form.name.trim() === '') {
            found.name = 'Enter a class name.';
        }
        if (form.category === '') {
            found.category = 'Select a category.';
        }
        if (!HEX_PATTERN.test(form.color)) {
            found.color = 'Enter a color as #RRGGBB.';
        }
        const duration = Number(form.duration_minutes);
        if (!Number.isInteger(duration) || duration < 15 || duration > 240) {
            found.duration_minutes = 'Enter a duration between 15 and 240 minutes.';
        }
        const capacity = Number(form.max_capacity);
        if (!Number.isInteger(capacity) || capacity < 1 || capacity > 100) {
            found.max_capacity = 'Enter a capacity between 1 and 100.';
        }

        return found;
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
            name: form.name.trim(),
            category: form.category,
            default_trainer_id: form.default_trainer_id === '' ? null : Number(form.default_trainer_id),
            color: form.color.toUpperCase(),
            duration_minutes: Number(form.duration_minutes),
            max_capacity: Number(form.max_capacity),
            location: form.location.trim() === '' ? null : form.location.trim(),
            difficulty_level: form.difficulty_level === '' ? null : form.difficulty_level,
            tags: form.tags,
            description: form.description.trim() === '' ? null : form.description.trim(),
            requires_booking: form.requires_booking,
            allows_waitlist: form.allows_waitlist,
            is_active: form.is_active,
            is_visible: form.is_visible,
            cancellation_hours: Number(form.cancellation_hours),
            booking_closes_hours: Number(form.booking_closes_hours),
        };

        setSubmitting(true);
        try {
            const response = await fetch(payload.urls.update, {
                method: 'PUT',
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
                    // Server keys like tags.0 belong on the tags field.
                    const key = field.split('.')[0];
                    if (!flat[key]) {
                        flat[key] = Array.isArray(messages) ? messages[0] : String(messages);
                    }
                });
                setErrors(flat);
                if (Object.keys(flat).length === 0) {
                    setSubmitError(responseBody.message ?? 'The changes could not be saved. Check the form and try again.');
                }
                setSubmitting(false);

                return;
            }

            if (!response.ok) {
                throw new Error(`HTTP ${response.status}`);
            }

            const responseBody = await response.json();
            window.location.assign(responseBody.redirect ?? payload.urls.show);
        } catch (submitFailure) {
            console.error('Class update failed.', submitFailure);
            setSubmitError('The changes could not be saved — the request failed. Check your connection and try again.');
            setSubmitting(false);
        }
        // Keep the button disabled through the redirect on success.
    };

    const destroy = async () => {
        if (deleting) {
            return;
        }
        setDeleting(true);
        try {
            const response = await fetch(payload.urls.destroy, {
                method: 'DELETE',
                headers: {
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': csrfToken(),
                    'X-Requested-With': 'XMLHttpRequest',
                },
            });

            if (!response.ok) {
                throw new Error(`HTTP ${response.status}`);
            }

            const responseBody = await response.json();
            window.location.assign(responseBody.redirect ?? payload.urls.index);
        } catch (deleteFailure) {
            console.error('Class delete failed.', deleteFailure);
            setSubmitError('The class could not be deleted — the request failed. Try again.');
            setDeleting(false);
            setDeleteOpen(false);
        }
    };

    const previewColor = HEX_PATTERN.test(form.color) ? form.color : '#3B82F6';
    const previewName = form.name.trim() === '' ? payload.class.name : form.name.trim();
    const descriptionLength = form.description.length;

    return (
        <div className="classes-create classes-edit">
            <header className="cc-header">
                <div>
                    <h1 className="cc-title">Edit Class Type</h1>
                    <p className="cc-sub">Update details for {payload.class.name}.</p>
                </div>
                <span className="cc-header-spacer" />
                <a className="cc-btn cc-btn-ghost" href={payload.urls.show}>
                    <ArrowLeft size={15} aria-hidden="true" /> Back
                </a>
            </header>

            <div className="cc-layout">
                <div className="ce-main">
                    <section className="cc-card">
                        <CardHead
                            icon={Info}
                            title="Class Information"
                            sub="Update the core details about this class."
                        >
                            <span className="ce-id">
                                <span className="ce-id-label">ID:</span>
                                <span className="ce-id-chip">{payload.class.reference}</span>
                                <button
                                    type="button"
                                    className="ce-id-copy"
                                    aria-label="Copy class ID"
                                    onClick={copyReference}
                                >
                                    {copied
                                        ? <Check size={13} aria-hidden="true" />
                                        : <Copy size={13} aria-hidden="true" />}
                                </button>
                            </span>
                        </CardHead>

                        <div className="cc-form">
                            <div className="cc-row ce-row-2">
                                <Field name="name" label="Class name" required error={errors.name}>
                                    <IconInput
                                        name="name"
                                        icon={UserRound}
                                        value={form.name}
                                        onChange={onChange}
                                        error={errors.name}
                                        placeholder="e.g. Morning Yoga"
                                    />
                                </Field>

                                <Field name="category" label="Category" required error={errors.category}>
                                    <IconSelect
                                        name="category"
                                        icon={Activity}
                                        value={form.category}
                                        onChange={onChange}
                                        error={errors.category}
                                    >
                                        <option value="">Select a category</option>
                                        {categories.map((category) => (
                                            <option key={category.value} value={category.value}>{category.label}</option>
                                        ))}
                                    </IconSelect>
                                </Field>
                            </div>

                            <div className="cc-row ce-row-2">
                                <Field name="color" label="Class color" required error={errors.color}>
                                    <div className="cc-color-control">
                                        <input
                                            id="cc-color"
                                            className="cc-color-swatch"
                                            type="color"
                                            value={previewColor}
                                            onChange={(event) => onChange('color', event.target.value.toUpperCase())}
                                            aria-label="Pick a class color"
                                        />
                                        <input
                                            className="cc-color-hex"
                                            type="text"
                                            value={form.color}
                                            maxLength={7}
                                            onChange={(event) => onChange('color', event.target.value)}
                                            aria-label="Class color hex value"
                                        />
                                    </div>
                                </Field>

                                <Field name="difficulty_level" label="Difficulty" error={errors.difficulty_level}>
                                    <IconSelect
                                        name="difficulty_level"
                                        icon={BarChart3}
                                        value={form.difficulty_level}
                                        onChange={onChange}
                                        error={errors.difficulty_level}
                                    >
                                        <option value="">Select difficulty (optional)</option>
                                        {difficulties.map((difficulty) => (
                                            <option key={difficulty.value} value={difficulty.value}>{difficulty.label}</option>
                                        ))}
                                    </IconSelect>
                                </Field>
                            </div>

                            <div className="cc-row ce-row-2">
                                <Field name="duration_minutes" label="Duration (mins)" required error={errors.duration_minutes}>
                                    <UnitInput
                                        name="duration_minutes"
                                        icon={Clock}
                                        unit="mins"
                                        min={15}
                                        max={240}
                                        value={form.duration_minutes}
                                        onChange={onChange}
                                        error={errors.duration_minutes}
                                    />
                                </Field>

                                <Field name="max_capacity" label="Max capacity" required error={errors.max_capacity}>
                                    <UnitInput
                                        name="max_capacity"
                                        icon={Users}
                                        unit="members"
                                        min={1}
                                        max={100}
                                        value={form.max_capacity}
                                        onChange={onChange}
                                        error={errors.max_capacity}
                                    />
                                </Field>
                            </div>

                            <div className="cc-row ce-row-2">
                                <Field name="default_trainer_id" label="Instructor" error={errors.default_trainer_id}>
                                    <IconSelect
                                        name="default_trainer_id"
                                        icon={UserRound}
                                        value={form.default_trainer_id}
                                        onChange={onChange}
                                        error={errors.default_trainer_id}
                                    >
                                        <option value="">Select instructor</option>
                                        {trainers.map((trainer) => (
                                            <option key={trainer.id} value={trainer.id}>{trainer.name}</option>
                                        ))}
                                    </IconSelect>
                                </Field>

                                <Field name="location" label="Studio / Location" error={errors.location}>
                                    <IconInput
                                        name="location"
                                        icon={MapPin}
                                        value={form.location}
                                        onChange={onChange}
                                        error={errors.location}
                                        placeholder="Select location"
                                    />
                                </Field>
                            </div>

                            <Field name="tags" label="Tags" error={errors.tags}>
                                <TagsInput
                                    tags={form.tags}
                                    suggestions={payload.tagSuggestions ?? []}
                                    onChange={(tags) => onChange('tags', tags)}
                                />
                            </Field>

                            <Field name="description" label="Description / Notes" error={errors.description}>
                                <div className="ce-textarea-wrap">
                                    <textarea
                                        id="cc-description"
                                        className={`cc-input cc-textarea${errors.description ? ' has-error' : ''}`}
                                        value={form.description}
                                        maxLength={Math.max(DESCRIPTION_MAX, descriptionLength)}
                                        placeholder="Add a short description, what members can expect, and any notes for staff…"
                                        onChange={(event) => onChange('description', event.target.value)}
                                    />
                                    <span className={`ce-counter${descriptionLength > DESCRIPTION_MAX ? ' is-over' : ''}`}>
                                        {descriptionLength} / {DESCRIPTION_MAX}
                                    </span>
                                </div>
                            </Field>
                        </div>
                    </section>

                    <section className="cc-card">
                        <CardHead
                            icon={Settings2}
                            title="Class Settings"
                            sub="Control how this class behaves in your system."
                        />
                        <div className="ce-settings-grid">
                            <SettingToggle
                                name="requires_booking"
                                icon={CalendarDays}
                                label="Requires booking"
                                sub="Members must reserve a spot."
                                checked={form.requires_booking}
                                onChange={onChange}
                            />
                            <SettingToggle
                                name="allows_waitlist"
                                icon={Users}
                                label="Allow waitlist"
                                sub="Keep a small waitlist when full."
                                checked={form.allows_waitlist}
                                onChange={onChange}
                            />
                            <SettingToggle
                                name="is_active"
                                icon={Zap}
                                label="Active"
                                sub="Show in schedule and booking flows."
                                checked={form.is_active}
                                onChange={onChange}
                            />
                        </div>
                    </section>

                    <footer className="cc-footer">
                        {payload.permissions?.canDelete && (
                            <button
                                type="button"
                                className="cc-btn ce-btn-danger"
                                onClick={() => setDeleteOpen(true)}
                            >
                                <Trash2 size={15} aria-hidden="true" /> Delete class
                            </button>
                        )}
                        <span className="cc-footer-spacer" />
                        {submitError && <p className="cc-footer-error" role="alert">{submitError}</p>}
                        <a className="cc-btn cc-btn-ghost" href={payload.urls.show}>Cancel</a>
                        <button type="button" className="cc-btn cc-btn-primary" disabled={submitting} onClick={submit}>
                            {submitting && <Loader2 size={15} className="cc-spin" aria-hidden="true" />}
                            {submitting ? 'Saving…' : 'Save changes'}
                        </button>
                    </footer>
                </div>

                <aside className="cc-rail">
                    <section className="cc-card" aria-label="Live preview">
                        <CardHead
                            icon={Eye}
                            title="Live Preview"
                            sub="How this class appears to members."
                        >
                            <span className={`ce-badge${form.is_active ? ' is-active' : ' is-inactive'}`}>
                                {form.is_active ? 'Active' : 'Inactive'}
                            </span>
                        </CardHead>

                        <div className="ce-preview">
                            <span className="ce-preview-bar" style={{ background: previewColor }} aria-hidden="true" />
                            <div className="ce-preview-body">
                                <h3 className="ce-preview-name">{previewName}</h3>
                                <div className="ce-preview-meta">
                                    {categoryLabel && (
                                        <span className="ce-preview-cat" style={{ color: previewColor }}>
                                            {categoryLabel}
                                        </span>
                                    )}
                                    <span className="ce-preview-fact">
                                        <Clock size={13} aria-hidden="true" /> {form.duration_minutes || '—'} mins
                                    </span>
                                    <span className="ce-preview-fact ce-preview-spots">
                                        <Users size={13} aria-hidden="true" /> {form.max_capacity || '—'} spots
                                    </span>
                                </div>
                                <hr className="cc-preview-divider" />
                                <p className="ce-preview-status">
                                    <CalendarCheck size={13} aria-hidden="true" />
                                    {form.is_active
                                        ? 'Shown in schedule and booking flows'
                                        : 'Hidden from schedule and booking flows'}
                                </p>
                            </div>
                        </div>
                    </section>

                    {stats && (
                        <section className="cc-card" aria-label="Class statistics">
                            <CardHead
                                icon={BarChart3}
                                title="Class Statistics"
                                sub={stats.windowLabel}
                            />
                            <div className="ce-stats-grid">
                                <StatTile label="Bookings" value={stats.bookings} />
                                <StatTile
                                    label="Attendance"
                                    value={stats.attendancePercent === null ? '—' : `${stats.attendancePercent}%`}
                                />
                                <StatTile label="Waitlist" value={stats.waitlist} />
                                <StatTile
                                    label="Cancellations"
                                    value={stats.cancellationPercent === null ? '—' : `${stats.cancellationPercent}%`}
                                />
                            </div>
                        </section>
                    )}

                    <section className="cc-card" aria-label="Booking settings">
                        <CardHead
                            icon={CalendarCheck}
                            title="Booking Settings"
                            sub="Saved together with the form."
                        />
                        <div className="ce-booking-rows">
                            <BookingRow icon={Clock} label="Cancellation window">
                                <BookingSelect
                                    name="cancellation_hours"
                                    value={form.cancellation_hours}
                                    onChange={onChange}
                                >
                                    {(payload.bookingOptions?.cancellation ?? []).map((option) => (
                                        <option key={option.value} value={option.value}>{option.label}</option>
                                    ))}
                                </BookingSelect>
                            </BookingRow>

                            <BookingRow icon={CalendarDays} label="Booking cutoff">
                                <BookingSelect
                                    name="booking_closes_hours"
                                    value={form.booking_closes_hours}
                                    onChange={onChange}
                                >
                                    {(payload.bookingOptions?.cutoff ?? []).map((option) => (
                                        <option key={option.value} value={option.value}>{option.label}</option>
                                    ))}
                                </BookingSelect>
                            </BookingRow>

                            <BookingRow icon={Eye} label="Visibility">
                                <BookingSelect
                                    name="is_visible"
                                    value={form.is_visible ? '1' : '0'}
                                    onChange={(name, value) => onChange(name, value === '1')}
                                >
                                    <option value="1">Public</option>
                                    <option value="0">Hidden</option>
                                </BookingSelect>
                            </BookingRow>

                            <BookingRow icon={Repeat} label="Recurrence">
                                <span
                                    className="ce-booking-static"
                                    title="Recurrence is set per session when scheduling on the timetable."
                                >
                                    {payload.recurrence ?? 'No repeating sessions'}
                                </span>
                            </BookingRow>
                        </div>
                    </section>
                </aside>
            </div>

            {deleteOpen && (
                <div className="ce-modal-overlay" role="presentation" onClick={() => !deleting && setDeleteOpen(false)}>
                    <div
                        className="ce-modal"
                        role="dialog"
                        aria-modal="true"
                        aria-labelledby="ce-delete-title"
                        onClick={(event) => event.stopPropagation()}
                    >
                        <div className="ce-modal-head">
                            <span className="ce-modal-icon" aria-hidden="true">
                                <Trash2 size={17} />
                            </span>
                            <h2 className="ce-modal-title" id="ce-delete-title">Delete this class type?</h2>
                            <button
                                type="button"
                                className="ce-modal-close"
                                aria-label="Close"
                                onClick={() => setDeleteOpen(false)}
                            >
                                <X size={15} aria-hidden="true" />
                            </button>
                        </div>
                        <p className="ce-modal-body">
                            {payload.class.name} will be removed, along with its upcoming sessions on the timetable.
                            Members booked onto those sessions will have their bookings cancelled.
                        </p>
                        <div className="ce-modal-actions">
                            <button type="button" className="cc-btn cc-btn-ghost" disabled={deleting} onClick={() => setDeleteOpen(false)}>
                                Keep class
                            </button>
                            <button type="button" className="cc-btn ce-btn-danger-solid" disabled={deleting} onClick={destroy}>
                                {deleting && <Loader2 size={15} className="cc-spin" aria-hidden="true" />}
                                {deleting ? 'Deleting…' : 'Delete class'}
                            </button>
                        </div>
                    </div>
                </div>
            )}
        </div>
    );
}
