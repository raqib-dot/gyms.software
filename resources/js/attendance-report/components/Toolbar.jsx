import React, { useEffect, useState } from 'react';
import { CalendarClock, ChevronDown, Download, FileText, Filter } from 'lucide-react';

const PERIODS = [
    { value: 'today', label: 'Today' },
    { value: '7d', label: 'Last 7 Days' },
    { value: '30d', label: 'Last 30 Days' },
    { value: 'month', label: 'This Month' },
    { value: 'custom', label: 'Custom' },
];

function Field({ label, children }) {
    return (
        <label className="mr-field">
            <span className="mr-field-label">{label}</span>
            {children}
        </label>
    );
}

function Select({ value, onChange, ariaLabel, children }) {
    return (
        <span className="ro-select">
            <select value={value} onChange={(event) => onChange(event.target.value)} aria-label={ariaLabel}>
                {children}
            </select>
            <span className="ro-select-chevron" aria-hidden="true">
                <ChevronDown size={14} />
            </span>
        </span>
    );
}

/**
 * The filter row from the mockup: period + dates + location + method on the
 * left, Apply, then exports and Schedule Report on the right. Edits are held
 * locally until Apply commits them in one request.
 */
export default function Toolbar({ filters, onApply, exportCsvUrl, exportPdfUrl, onSchedule }) {
    const [draft, setDraft] = useState({
        preset: filters.preset,
        from: filters.from,
        to: filters.to,
        location: filters.location ?? '',
        method: filters.method ?? '',
    });

    useEffect(() => {
        setDraft({
            preset: filters.preset,
            from: filters.from,
            to: filters.to,
            location: filters.location ?? '',
            method: filters.method ?? '',
        });
    }, [filters]);

    const set = (name, value) => setDraft((current) => ({ ...current, [name]: value }));

    return (
        <div className="ro-toolbar mr-toolbar">
            <Field label="Period">
                <Select value={draft.preset} onChange={(value) => set('preset', value)} ariaLabel="Period">
                    {PERIODS.map((period) => (
                        <option key={period.value} value={period.value}>{period.label}</option>
                    ))}
                </Select>
            </Field>

            <Field label="From">
                <input
                    type="date"
                    className="mr-date"
                    value={draft.from}
                    max={draft.to}
                    onChange={(event) => setDraft((current) => ({ ...current, preset: 'custom', from: event.target.value }))}
                />
            </Field>

            <Field label="To">
                <input
                    type="date"
                    className="mr-date"
                    value={draft.to}
                    min={draft.from}
                    onChange={(event) => setDraft((current) => ({ ...current, preset: 'custom', to: event.target.value }))}
                />
            </Field>

            {filters.options.locations.length > 0 && (
                <Field label="Location">
                    <Select value={draft.location} onChange={(value) => set('location', value)} ariaLabel="Location">
                        <option value="">All Locations</option>
                        {filters.options.locations.map((location) => (
                            <option key={location} value={location}>{location}</option>
                        ))}
                    </Select>
                </Field>
            )}

            <Field label="Check-in Method">
                <Select value={draft.method} onChange={(value) => set('method', value)} ariaLabel="Check-in method">
                    <option value="">All Methods</option>
                    {filters.options.methods.map((method) => (
                        <option key={method.value} value={method.value}>{method.label}</option>
                    ))}
                </Select>
            </Field>

            <button type="button" className="ro-button is-primary mr-apply" onClick={() => onApply(draft)}>
                <Filter size={14} />
                Apply
            </button>

            <span className="ro-toolbar-spacer" />

            <a className="ro-button" href={exportCsvUrl}>
                <Download size={14} />
                Export CSV
            </a>
            <a className="ro-button" href={exportPdfUrl}>
                <FileText size={14} />
                Export PDF
            </a>
            <button type="button" className="ro-button" onClick={onSchedule}>
                <CalendarClock size={14} />
                Schedule Report
            </button>
        </div>
    );
}
