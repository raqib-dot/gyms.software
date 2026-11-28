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
        <label className="rr-field">
            <span className="rr-field-label">{label}</span>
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
 * The filter row from the mockup: period + dates + the filter selects
 * on the left, Apply, then exports and Schedule Report on the right. Edits
 * are held locally until Apply commits them in one request.
 */
export default function Toolbar({ filters, onApply, exportCsvUrl, exportPdfUrl, onSchedule }) {
    const [draft, setDraft] = useState({
        preset: filters.preset,
        from: filters.from,
        to: filters.to,
        method: filters.method ?? '',
        category: filters.category ?? '',
        scope: filters.scope ?? 'all',
        currency: filters.currency ?? '',
    });

    useEffect(() => {
        setDraft({
            preset: filters.preset,
            from: filters.from,
            to: filters.to,
            method: filters.method ?? '',
            category: filters.category ?? '',
            scope: filters.scope ?? 'all',
            currency: filters.currency ?? '',
        });
    }, [filters]);

    const set = (name, value) => setDraft((current) => ({ ...current, [name]: value }));
    // Amounts in different currencies are never added together, so a gym
    // that has taken money in more than one picks which to see.
    const currencies = filters.options.currencies ?? [];

    return (
        <div className="rr-toolbar">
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
                    className="rr-date"
                    value={draft.from}
                    max={draft.to}
                    onChange={(event) => setDraft((current) => ({ ...current, preset: 'custom', from: event.target.value }))}
                />
            </Field>

            <Field label="To">
                <input
                    type="date"
                    className="rr-date"
                    value={draft.to}
                    min={draft.from}
                    onChange={(event) => setDraft((current) => ({ ...current, preset: 'custom', to: event.target.value }))}
                />
            </Field>

            {currencies.length > 1 && (
                <Field label="Currency">
                    <Select value={draft.currency} onChange={(value) => set('currency', value)} ariaLabel="Currency">
                        {currencies.map((currency) => (
                            <option key={currency.value} value={currency.value}>{currency.label}</option>
                        ))}
                    </Select>
                </Field>
            )}

            <Field label="Payment Method">
                <Select value={draft.method} onChange={(value) => set('method', value)} ariaLabel="Payment method">
                    <option value="">All Methods</option>
                    {filters.options.methods.map((method) => (
                        <option key={method.value} value={method.value}>{method.label}</option>
                    ))}
                </Select>
            </Field>

            <Field label="Category">
                <Select value={draft.category} onChange={(value) => set('category', value)} ariaLabel="Revenue category">
                    <option value="">All Categories</option>
                    {filters.options.categories.map((category) => (
                        <option key={category.value} value={category.value}>{category.label}</option>
                    ))}
                </Select>
            </Field>

            <Field label="Location / Staff">
                <Select value={draft.scope} onChange={(value) => set('scope', value)} ariaLabel="Location and staff filter">
                    <option value="all">All Locations & Staff</option>
                    {filters.options.locations.length > 0 && (
                        <optgroup label="Locations">
                            {filters.options.locations.map((location) => (
                                <option key={location} value={`location:${location}`}>{location}</option>
                            ))}
                        </optgroup>
                    )}
                    {filters.options.staff.length > 0 && (
                        <optgroup label="Staff">
                            {filters.options.staff.map((person) => (
                                <option key={person.id} value={`staff:${person.id}`}>{person.name}</option>
                            ))}
                        </optgroup>
                    )}
                </Select>
            </Field>

            <button type="button" className="ro-button is-primary" onClick={() => onApply(draft)}>
                <Filter size={14} />
                Apply
            </button>

            <span className="rr-toolbar-spacer" />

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
