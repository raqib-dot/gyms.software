import React, { useEffect, useState } from 'react';
import { Funnel, RotateCcw } from 'lucide-react';

const toDateString = (date) => {
    const pad = (n) => String(n).padStart(2, '0');
    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;
};

const PRESETS = [
    { key: 'today', label: 'Today' },
    { key: 'last_7', label: 'Last 7 Days' },
    { key: 'last_30', label: 'Last 30 Days' },
    { key: 'this_month', label: 'This Month' },
    { key: 'last_month', label: 'Last Month' },
    { key: 'this_year', label: 'This Year' },
    { key: 'custom', label: 'Custom' },
];

const presetRange = (key) => {
    const now = new Date();
    const today = toDateString(now);
    switch (key) {
        case 'today':
            return { from: today, to: today };
        case 'last_7': {
            const from = new Date(now);
            from.setDate(from.getDate() - 6);
            return { from: toDateString(from), to: today };
        }
        case 'last_30': {
            const from = new Date(now);
            from.setDate(from.getDate() - 29);
            return { from: toDateString(from), to: today };
        }
        case 'this_month':
            return { from: toDateString(new Date(now.getFullYear(), now.getMonth(), 1)), to: today };
        case 'last_month': {
            const start = new Date(now.getFullYear(), now.getMonth() - 1, 1);
            const end = new Date(now.getFullYear(), now.getMonth(), 0);
            return { from: toDateString(start), to: toDateString(end) };
        }
        case 'this_year':
            return { from: toDateString(new Date(now.getFullYear(), 0, 1)), to: today };
        default:
            return null;
    }
};

const matchPreset = (from, to) => {
    const found = PRESETS.find((preset) => {
        const range = presetRange(preset.key);
        return range && range.from === from && range.to === to;
    });
    return found?.key ?? 'custom';
};

const COMPARISONS = [
    { key: 'previous_period', label: 'Previous Period' },
    { key: 'previous_year', label: 'Same Period Last Year' },
    { key: 'none', label: 'No Comparison' },
];

const GROUPS = [
    { key: 'day', label: 'Day' },
    { key: 'week', label: 'Week' },
    { key: 'month', label: 'Month' },
];

const CURRENCY_LABELS = { GBP: 'GBP (£)', USD: 'USD ($)', EUR: 'EUR (€)' };

export default function FiltersBar({ filters, currencies, loading, onApply, onReset }) {
    const [draft, setDraft] = useState(filters);
    const [preset, setPreset] = useState(() => matchPreset(filters.from, filters.to));

    useEffect(() => {
        setDraft(filters);
        setPreset(matchPreset(filters.from, filters.to));
    }, [filters]);

    const setField = (field, value) => setDraft((current) => ({ ...current, [field]: value }));

    const onPresetChange = (key) => {
        setPreset(key);
        const range = presetRange(key);
        if (range) {
            setDraft((current) => ({ ...current, ...range }));
        }
    };

    const onDateChange = (field, value) => {
        setPreset('custom');
        setField(field, value);
    };

    return (
        <section className="arr-card arr-filters" aria-label="Report filters">
            <div className="arr-filters-grid">
                <label className="arr-field">
                    <span>Date Range</span>
                    <select value={preset} onChange={(event) => onPresetChange(event.target.value)}>
                        {PRESETS.map((option) => (
                            <option key={option.key} value={option.key}>{option.label}</option>
                        ))}
                    </select>
                </label>
                <label className="arr-field">
                    <span>From</span>
                    <input
                        type="date"
                        value={draft.from}
                        max={draft.to}
                        onChange={(event) => onDateChange('from', event.target.value)}
                    />
                </label>
                <label className="arr-field">
                    <span>To</span>
                    <input
                        type="date"
                        value={draft.to}
                        min={draft.from}
                        onChange={(event) => onDateChange('to', event.target.value)}
                    />
                </label>
                <label className="arr-field">
                    <span>Comparison</span>
                    <select value={draft.compare} onChange={(event) => setField('compare', event.target.value)}>
                        {COMPARISONS.map((option) => (
                            <option key={option.key} value={option.key}>{option.label}</option>
                        ))}
                    </select>
                </label>
                <label className="arr-field">
                    <span>Group By</span>
                    <select value={draft.group} onChange={(event) => setField('group', event.target.value)}>
                        {GROUPS.map((option) => (
                            <option key={option.key} value={option.key}>{option.label}</option>
                        ))}
                    </select>
                </label>
                <label className="arr-field">
                    <span>Currency</span>
                    <select value={draft.currency} onChange={(event) => setField('currency', event.target.value)}>
                        {currencies.map((code) => (
                            <option key={code} value={code}>{CURRENCY_LABELS[code] ?? code}</option>
                        ))}
                    </select>
                </label>
                <div className="arr-filters-buttons">
                    <button type="button" className="arr-primary-btn" disabled={loading} onClick={() => onApply(draft)}>
                        <Funnel size={14} aria-hidden="true" />
                        Apply Filters
                    </button>
                    <button type="button" className="arr-reset-btn" disabled={loading} onClick={onReset}>
                        <RotateCcw size={13} aria-hidden="true" />
                        Reset
                    </button>
                </div>
            </div>
        </section>
    );
}
