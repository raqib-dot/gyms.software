import React, { useEffect, useState } from 'react';
import { Loader2, X } from 'lucide-react';

const DEFAULT_FORM = {
    name: '',
    report_type: 'overview',
    frequency: 'weekly',
    day_of_week: '1',
    day_of_month: '1',
    send_at: '07:00',
    recipients: '',
};

/**
 * Create an emailed report schedule. Recipients are typed as a
 * comma-separated list and split before submit.
 */
export default function ScheduleModal({ open, form: formOptions, storeUrl, csrf, onClose, onSaved, onError }) {
    const [form, setForm] = useState(DEFAULT_FORM);
    const [errors, setErrors] = useState({});
    const [submitError, setSubmitError] = useState(null);
    const [saving, setSaving] = useState(false);

    useEffect(() => {
        if (open) {
            setForm({ ...DEFAULT_FORM, report_type: formOptions.default_type ?? DEFAULT_FORM.report_type });
            setErrors({});
            setSubmitError(null);
        }
    }, [open, formOptions.default_type]);

    // Escape closes the dialog, as other dialogs in the app do; the X and
    // Cancel buttons were the only way out before.
    useEffect(() => {
        if (!open) {
            return undefined;
        }

        const onKeyDown = (event) => {
            if (event.key === 'Escape') {
                onClose();
            }
        };
        document.addEventListener('keydown', onKeyDown);

        return () => document.removeEventListener('keydown', onKeyDown);
    }, [open, onClose]);

    if (!open) {
        return null;
    }

    const set = (name, value) => {
        setForm((current) => ({ ...current, [name]: value }));
        setErrors((current) => {
            if (!current[name]) {
                return current;
            }
            const next = { ...current };
            delete next[name];

            return next;
        });
    };

    const submit = async (event) => {
        event.preventDefault();
        setSaving(true);
        setSubmitError(null);

        const recipients = form.recipients
            .split(/[,;\s]+/)
            .map((email) => email.trim())
            .filter(Boolean);

        try {
            const response = await fetch(storeUrl, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': csrf,
                },
                body: JSON.stringify({
                    name: form.name,
                    report_type: form.report_type,
                    frequency: form.frequency,
                    day_of_week: Number(form.day_of_week),
                    day_of_month: Number(form.day_of_month),
                    send_at: form.send_at,
                    recipients,
                }),
            });

            const body = await response.json().catch(() => ({}));

            if (response.status === 422) {
                const flat = {};
                Object.entries(body.errors ?? {}).forEach(([key, messages]) => {
                    flat[key.startsWith('recipients') ? 'recipients' : key] = messages[0];
                });
                setErrors(flat);

                return;
            }

            if (!response.ok) {
                throw new Error(body.message || 'The schedule could not be saved.');
            }

            onSaved(body.message || 'Schedule saved.');
        } catch (error) {
            setSubmitError(error.message || 'The schedule could not be saved.');
            onError?.();
        } finally {
            setSaving(false);
        }
    };

    return (
        <div className="ro-modal-backdrop" role="dialog" aria-modal="true" aria-label="Schedule a report">
            <form className="ro-modal" onSubmit={submit}>
                <div className="ro-modal-head">
                    <div>
                        <h2>Schedule Report</h2>
                        <p>Email a report as a CSV on a repeating schedule. Times use {formOptions.timezone}.</p>
                    </div>
                    <button type="button" className="ro-icon-button" onClick={onClose} aria-label="Close">
                        <X size={16} />
                    </button>
                </div>

                {submitError && <p className="ro-modal-error">{submitError}</p>}

                <div className="ro-field">
                    <label htmlFor="ro-schedule-name">Name</label>
                    <input
                        id="ro-schedule-name"
                        type="text"
                        value={form.name}
                        maxLength={120}
                        placeholder="Weekly performance summary"
                        onChange={(event) => set('name', event.target.value)}
                        required
                    />
                    {errors.name && <span className="ro-field-error">{errors.name}</span>}
                </div>

                <div className="ro-field-row">
                    <div className="ro-field">
                        <label htmlFor="ro-schedule-type">Report</label>
                        <select
                            id="ro-schedule-type"
                            value={form.report_type}
                            onChange={(event) => set('report_type', event.target.value)}
                        >
                            {formOptions.report_types.map((type) => (
                                <option key={type.value} value={type.value}>{type.label}</option>
                            ))}
                        </select>
                        {errors.report_type && <span className="ro-field-error">{errors.report_type}</span>}
                    </div>
                    <div className="ro-field">
                        <label htmlFor="ro-schedule-frequency">Frequency</label>
                        <select
                            id="ro-schedule-frequency"
                            value={form.frequency}
                            onChange={(event) => set('frequency', event.target.value)}
                        >
                            {formOptions.frequencies.map((frequency) => (
                                <option key={frequency.value} value={frequency.value}>{frequency.label}</option>
                            ))}
                        </select>
                        {errors.frequency && <span className="ro-field-error">{errors.frequency}</span>}
                    </div>
                </div>

                <div className="ro-field-row">
                    {form.frequency === 'weekly' && (
                        <div className="ro-field">
                            <label htmlFor="ro-schedule-dow">Day</label>
                            <select
                                id="ro-schedule-dow"
                                value={form.day_of_week}
                                onChange={(event) => set('day_of_week', event.target.value)}
                            >
                                {formOptions.days_of_week.map((day) => (
                                    <option key={day.value} value={String(day.value)}>{day.label}</option>
                                ))}
                            </select>
                        </div>
                    )}
                    {form.frequency === 'monthly' && (
                        <div className="ro-field">
                            <label htmlFor="ro-schedule-dom">Day of month</label>
                            <select
                                id="ro-schedule-dom"
                                value={form.day_of_month}
                                onChange={(event) => set('day_of_month', event.target.value)}
                            >
                                {Array.from({ length: 28 }, (_, index) => index + 1).map((day) => (
                                    <option key={day} value={String(day)}>{day}</option>
                                ))}
                            </select>
                        </div>
                    )}
                    <div className="ro-field">
                        <label htmlFor="ro-schedule-time">Time</label>
                        <input
                            id="ro-schedule-time"
                            type="time"
                            value={form.send_at}
                            onChange={(event) => set('send_at', event.target.value)}
                            required
                        />
                        {errors.send_at && <span className="ro-field-error">{errors.send_at}</span>}
                    </div>
                </div>

                <div className="ro-field">
                    <label htmlFor="ro-schedule-recipients">Send to</label>
                    <input
                        id="ro-schedule-recipients"
                        type="text"
                        value={form.recipients}
                        placeholder="you@example.com, manager@example.com"
                        onChange={(event) => set('recipients', event.target.value)}
                        required
                    />
                    {errors.recipients && <span className="ro-field-error">{errors.recipients}</span>}
                </div>

                <div className="ro-modal-actions">
                    <button type="button" className="ro-button" onClick={onClose}>
                        Cancel
                    </button>
                    <button type="submit" className="ro-button is-primary" disabled={saving}>
                        {saving && <Loader2 size={14} className="animate-spin" />}
                        Save schedule
                    </button>
                </div>
            </form>
        </div>
    );
}
