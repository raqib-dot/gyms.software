import React, { useCallback, useMemo, useState } from 'react';
import {
    Activity, ArrowLeft, CalendarCheck, Clock, Dumbbell, Loader2,
    MapPin, ShieldCheck, Sparkles, Tag, Users, UserRound, Zap,
} from 'lucide-react';
import { Field, IconInput, IconSelect, ToggleTile, FieldError } from './components/fields';
import TagsInput from './components/TagsInput';
import PreviewRail from './components/PreviewRail';

const csrfToken = () => document.querySelector('meta[name="csrf-token"]')?.content ?? '';

const HEX_PATTERN = /^#[0-9a-fA-F]{6}$/;

// Fields that show their own error under the input.
const FIELDS_WITH_ERRORS = [
    'name', 'category', 'default_trainer_id', 'color', 'duration_minutes',
    'max_capacity', 'location', 'difficulty_level', 'tags', 'description',
];

const emptyForm = (defaults) => ({
    name: '',
    category: '',
    default_trainer_id: '',
    color: defaults?.color ?? '#2563EB',
    duration_minutes: String(defaults?.duration ?? 60),
    max_capacity: String(defaults?.capacity ?? 20),
    location: '',
    difficulty_level: '',
    tags: [],
    description: '',
    requires_booking: true,
    allows_waitlist: true,
    is_active: true,
});

export default function ClassCreateApp({ payload }) {
    const [form, setForm] = useState(() => emptyForm(payload?.defaults));
    const [errors, setErrors] = useState({});
    const [submitError, setSubmitError] = useState(null);
    const [submitting, setSubmitting] = useState(false);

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

    const categoryLabel = useMemo(
        () => categories.find((category) => category.value === form.category)?.label ?? null,
        [categories, form.category],
    );
    const trainerName = useMemo(
        () => trainers.find((trainer) => String(trainer.id) === String(form.default_trainer_id))?.name ?? null,
        [trainers, form.default_trainer_id],
    );
    const difficultyLabel = useMemo(
        () => difficulties.find((difficulty) => difficulty.value === form.difficulty_level)?.label ?? null,
        [difficulties, form.difficulty_level],
    );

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
        };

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
                    // Server keys like tags.0 belong on the tags field.
                    const key = field.split('.')[0];
                    if (!flat[key]) {
                        flat[key] = Array.isArray(messages) ? messages[0] : String(messages);
                    }
                });
                setErrors(flat);
                // An error with no field of its own, such as the class limit
                // (sent as "package"), was never shown: the click looked like
                // it did nothing. It goes by the Create button instead.
                const unplaced = Object.keys(flat).filter((key) => !FIELDS_WITH_ERRORS.includes(key));
                if (unplaced.length > 0) {
                    setSubmitError(flat[unplaced[0]]);
                } else if (Object.keys(flat).length === 0) {
                    setSubmitError(responseBody.message ?? 'The class could not be created. Check the form and try again.');
                }
                // Hand the button back so staff can fix the form and send it
                // again. It stayed on "Creating…" until the page was reloaded.
                setSubmitting(false);

                return;
            }

            if (!response.ok) {
                throw new Error(`HTTP ${response.status}`);
            }

            const responseBody = await response.json();
            window.location.assign(responseBody.redirect ?? payload.urls.index);
        } catch (submitFailure) {
            console.error('Class create failed.', submitFailure);
            setSubmitError('The class could not be created. Check your connection and try again.');
            setSubmitting(false);
        }
        // Keep the button disabled through the redirect on success.
    };

    if (!payload) {
        return (
            <div className="classes-create">
                <section className="cc-card">
                    <h1 className="cc-card-title">Create Class</h1>
                    <p className="cc-card-sub">The page data could not be loaded. Refresh the page to try again.</p>
                </section>
            </div>
        );
    }

    return (
        <div className="classes-create">
            <header className="cc-header">
                <span className="cc-header-icon" aria-hidden="true">
                    <Dumbbell size={24} />
                </span>
                <div>
                    <h1 className="cc-title">Create Class</h1>
                    <p className="cc-sub">Add a new class to your gym. Set details, booking rules, and availability.</p>
                </div>
                <span className="cc-header-spacer" />
                <a className="cc-btn cc-btn-ghost" href={payload.urls.index}>
                    <ArrowLeft size={15} aria-hidden="true" /> Back
                </a>
            </header>

            <div className="cc-layout">
                <section className="cc-card">
                    <h2 className="cc-card-title">Class Details</h2>
                    <p className="cc-card-sub">Fill in the key information for your new class.</p>

                    <div className="cc-form">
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

                        <div className="cc-row cc-row-3">
                            <Field name="category" label="Category" required error={errors.category}>
                                <IconSelect
                                    name="category"
                                    icon={Tag}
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

                            <Field name="default_trainer_id" label="Instructor" error={errors.default_trainer_id}>
                                <IconSelect
                                    name="default_trainer_id"
                                    icon={UserRound}
                                    value={form.default_trainer_id}
                                    onChange={onChange}
                                    error={errors.default_trainer_id}
                                >
                                    <option value="">Assign an instructor (optional)</option>
                                    {trainers.map((trainer) => (
                                        <option key={trainer.id} value={trainer.id}>{trainer.name}</option>
                                    ))}
                                </IconSelect>
                            </Field>

                            <Field name="color" label="Class color" required error={errors.color}>
                                <div className="cc-color-control">
                                    <input
                                        id="cc-color"
                                        className="cc-color-swatch"
                                        type="color"
                                        value={HEX_PATTERN.test(form.color) ? form.color : '#2563EB'}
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
                        </div>

                        <div className="cc-row cc-row-3">
                            <Field name="duration_minutes" label="Duration (mins)" required error={errors.duration_minutes}>
                                <IconInput
                                    name="duration_minutes"
                                    icon={Clock}
                                    type="number"
                                    min={15}
                                    max={240}
                                    value={form.duration_minutes}
                                    onChange={onChange}
                                    error={errors.duration_minutes}
                                />
                            </Field>

                            <Field name="max_capacity" label="Max capacity" required error={errors.max_capacity}>
                                <IconInput
                                    name="max_capacity"
                                    icon={Users}
                                    type="number"
                                    min={1}
                                    max={100}
                                    value={form.max_capacity}
                                    onChange={onChange}
                                    error={errors.max_capacity}
                                />
                            </Field>

                            <Field name="location" label="Location / Studio" error={errors.location}>
                                <IconInput
                                    name="location"
                                    icon={MapPin}
                                    value={form.location}
                                    onChange={onChange}
                                    error={errors.location}
                                    placeholder="e.g. Studio A"
                                />
                            </Field>
                        </div>

                        <div className="cc-row cc-row-2">
                            <Field name="difficulty_level" label="Difficulty level" error={errors.difficulty_level}>
                                <IconSelect
                                    name="difficulty_level"
                                    icon={Activity}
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

                            <Field name="tags" label="Tags" optionalTag error={errors.tags}>
                                <TagsInput
                                    tags={form.tags}
                                    suggestions={payload.tagSuggestions ?? []}
                                    onChange={(tags) => onChange('tags', tags)}
                                />
                            </Field>
                        </div>

                        <Field
                            name="description"
                            label="Description / notes"
                            optionalTag
                            error={errors.description}
                            help="This will be visible to staff and members."
                        >
                            <textarea
                                id="cc-description"
                                className={`cc-input cc-textarea${errors.description ? ' has-error' : ''}`}
                                value={form.description}
                                maxLength={2000}
                                placeholder="Add a short description, what members can expect, and any notes for staff…"
                                onChange={(event) => onChange('description', event.target.value)}
                            />
                        </Field>

                        <div className="cc-toggles">
                            <ToggleTile
                                name="requires_booking"
                                icon={CalendarCheck}
                                label="Requires booking"
                                sub="Members must reserve a spot to join."
                                checked={form.requires_booking}
                                onChange={onChange}
                            />
                            <ToggleTile
                                name="allows_waitlist"
                                icon={Clock}
                                label="Allow waitlist"
                                sub="Keep a small waitlist when full."
                                checked={form.allows_waitlist}
                                onChange={onChange}
                            />
                            <ToggleTile
                                name="is_active"
                                icon={Zap}
                                label="Active"
                                sub="Show in schedule and booking flows."
                                checked={form.is_active}
                                onChange={onChange}
                            />
                        </div>
                    </div>
                </section>

                <PreviewRail
                    form={form}
                    categoryLabel={categoryLabel}
                    trainerName={trainerName}
                    difficultyLabel={difficultyLabel}
                />
            </div>

            <footer className="cc-footer">
                <p className="cc-footer-note">
                    <ShieldCheck size={15} aria-hidden="true" />
                    Changes will be saved once created.
                </p>
                <span className="cc-footer-spacer" />
                {submitError && <p className="cc-footer-error" role="alert">{submitError}</p>}
                <a className="cc-btn cc-btn-ghost" href={payload.urls.index}>Cancel</a>
                <button type="button" className="cc-btn cc-btn-primary" disabled={submitting} onClick={submit}>
                    {submitting
                        ? <Loader2 size={15} className="cc-spin" aria-hidden="true" />
                        : <Sparkles size={15} aria-hidden="true" />}
                    {submitting ? 'Creating…' : 'Create class type'}
                </button>
            </footer>
        </div>
    );
}
