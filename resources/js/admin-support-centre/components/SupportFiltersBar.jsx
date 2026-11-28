import React, { useEffect, useState } from 'react';
import { CalendarDays, ChevronDown, Download, Filter, Search, X } from 'lucide-react';

const datePresets = [
    { value: 'last_30', label: 'Last 30 days' },
    { value: 'today', label: 'Today' },
    { value: 'last_7', label: 'Last 7 days' },
    { value: 'custom', label: 'Custom range' },
];

const formatDateValue = (date) => {
    const year = date.getFullYear();
    const month = String(date.getMonth() + 1).padStart(2, '0');
    const day = String(date.getDate()).padStart(2, '0');

    return `${year}-${month}-${day}`;
};

const daysAgo = (days) => {
    const date = new Date();
    date.setDate(date.getDate() - days);

    return formatDateValue(date);
};

const todayValue = () => formatDateValue(new Date());

const presetFromFilters = (filters = {}) => {
    const today = todayValue();

    if (!filters.from && !filters.to) {
        return 'last_30';
    }

    if (filters.from === today && filters.to === today) {
        return 'today';
    }

    if (filters.from === daysAgo(6) && filters.to === today) {
        return 'last_7';
    }

    return 'custom';
};

const dateRangeForPreset = (preset) => {
    if (preset === 'today') {
        const today = todayValue();

        return { from: today, to: today };
    }

    if (preset === 'last_7') {
        return { from: daysAgo(6), to: todayValue() };
    }

    if (preset === 'last_30') {
        return { from: '', to: '' };
    }

    return null;
};

function SelectField({ label, name, value, options, emptyLabel, onChange }) {
    return (
        <label className="asc-select-field">
            <span>{label}</span>
            <select name={name} value={value ?? ''} onChange={(event) => onChange(event.target.value)}>
                <option value="">{emptyLabel}</option>
                {options.map((option) => (
                    <option value={option.value} key={option.value}>
                        {option.label}
                    </option>
                ))}
            </select>
            <ChevronDown size={15} aria-hidden="true" />
        </label>
    );
}

function DateInput({ placeholder, value, onChange, ariaLabel }) {
    const [type, setType] = useState(value ? 'date' : 'text');

    useEffect(() => {
        if (value) {
            setType('date');
        }
    }, [value]);

    return (
        <input
            type={type}
            value={value ?? ''}
            placeholder={placeholder}
            onFocus={() => setType('date')}
            onBlur={() => {
                if (!value) {
                    setType('text');
                }
            }}
            onChange={(event) => onChange(event.target.value)}
            aria-label={ariaLabel}
        />
    );
}

export default function SupportFiltersBar({ filters, options, onApply, onReset, onExport, dateRange }) {
    const [draft, setDraft] = useState(filters);
    const [datePreset, setDatePreset] = useState(() => presetFromFilters(filters));
    const hasActiveFilters = Boolean(
        filters.search ||
        filters.status ||
        filters.priority ||
        filters.assignee ||
        filters.productArea ||
        filters.from ||
        filters.to
    );

    useEffect(() => {
        setDraft(filters);
        setDatePreset(presetFromFilters(filters));
    }, [filters]);

    const update = (key, value) => setDraft((current) => ({ ...current, [key]: value }));
    const updateDatePreset = (preset) => {
        setDatePreset(preset);

        const range = dateRangeForPreset(preset);
        if (range) {
            setDraft((current) => ({ ...current, ...range }));
        }
    };

    return (
        <form
            className="asc-filter-bar"
            onSubmit={(event) => {
                event.preventDefault();
                onApply({ ...draft, page: 1 });
            }}
        >
            <label className="asc-search-field">
                <Search size={18} aria-hidden="true" />
                <input
                    type="search"
                    value={draft.search ?? ''}
                    onChange={(event) => update('search', event.target.value)}
                    placeholder="Search tickets by ID, subject, gym or owner..."
                />
            </label>

            <SelectField label="Status" name="status" value={draft.status} options={options.statuses ?? []} emptyLabel="All Statuses" onChange={(value) => update('status', value)} />
            <SelectField label="Priority" name="priority" value={draft.priority} options={options.priorities ?? []} emptyLabel="All Priorities" onChange={(value) => update('priority', value)} />
            <SelectField label="Assignee" name="assignee" value={draft.assignee} options={options.assignees ?? []} emptyLabel="All Assignees" onChange={(value) => update('assignee', value)} />
            <SelectField label="Product Area" name="productArea" value={draft.productArea} options={options.productAreas ?? options.product_areas ?? []} emptyLabel="All Areas" onChange={(value) => update('productArea', value)} />

            <div className={`asc-date-field ${datePreset === 'custom' ? 'is-custom' : ''}`} title={dateRange}>
                <CalendarDays size={16} aria-hidden="true" />
                <div className="asc-date-summary">
                    <span>Date range</span>
                    <select
                        value={datePreset}
                        onChange={(event) => updateDatePreset(event.target.value)}
                        aria-label="Date range"
                    >
                        {datePresets.map((preset) => (
                            <option value={preset.value} key={preset.value}>{preset.label}</option>
                        ))}
                    </select>
                </div>
                <ChevronDown className="asc-date-chevron" size={15} aria-hidden="true" />
                {datePreset === 'custom' && (
                    <div className="asc-date-inputs">
                        <DateInput placeholder="From date" ariaLabel="From date" value={draft.from} onChange={(value) => update('from', value)} />
                        <DateInput placeholder="To date" ariaLabel="To date" value={draft.to} onChange={(value) => update('to', value)} />
                    </div>
                )}
            </div>

            <button className="asc-ghost-button" type="submit">
                <Filter size={16} aria-hidden="true" />
                Filters
            </button>

            <button className={`asc-ghost-button asc-reset-button ${hasActiveFilters ? 'is-active' : ''}`} type="button" onClick={onReset}>
                <X size={16} aria-hidden="true" />
                Reset
            </button>

            <button className="asc-ghost-button asc-export" type="button" onClick={onExport}>
                <Download size={16} aria-hidden="true" />
                Export
                <ChevronDown size={14} aria-hidden="true" />
            </button>
        </form>
    );
}
