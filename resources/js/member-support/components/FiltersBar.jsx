import React from 'react';
import { ChevronDown, RotateCcw, Search } from 'lucide-react';

const Select = ({ id, label, value, placeholder, options, onChange }) => (
    <span className="ro-select">
        <select id={id} aria-label={label} value={value} onChange={(event) => onChange(event.target.value)}>
            <option value="">{placeholder}</option>
            {options.map((option) => (
                <option key={option.value} value={option.value}>{option.label}</option>
            ))}
        </select>
        <span className="ro-select-chevron" aria-hidden="true">
            <ChevronDown size={14} />
        </span>
    </span>
);

const Chip = ({ tone, label, active, onClick }) => (
    <button
        type="button"
        className={`ms-chip${active ? ' is-active' : ''}`}
        aria-pressed={active}
        onClick={onClick}
    >
        <span className={`ms-chip-dot is-${tone}`} aria-hidden="true" />
        {label}
    </button>
);

/**
 * Search, status/priority/category/staff selects, a created-between date
 * range and quick filter chips. Every change refetches the table; the
 * search box is debounced upstream.
 */
export default function FiltersBar({ filters, options, hasActiveFilters, onChange, onClear }) {
    const set = (key, value, extra) => onChange({ ...filters, [key]: value }, extra);
    const toggle = (key) => set(key, filters[key] === '1' ? '' : '1');

    return (
        <section className="ro-card ms-filter-card">
            <div className="ro-toolbar st-filters">
                <label className="st-search" htmlFor="ms-search-input">
                    <Search size={14} aria-hidden="true" />
                    <input
                        id="ms-search-input"
                        type="search"
                        value={filters.search}
                        placeholder="Search by member name, email, or subject"
                        onChange={(event) => set('search', event.target.value, { debounceSearch: true })}
                    />
                </label>

                <Select
                    id="ms-filter-status"
                    label="Status"
                    value={filters.status}
                    placeholder="All statuses"
                    options={options.statuses}
                    onChange={(value) => set('status', value)}
                />

                <Select
                    id="ms-filter-priority"
                    label="Priority"
                    value={filters.priority}
                    placeholder="All priorities"
                    options={options.priorities}
                    onChange={(value) => set('priority', value)}
                />

                <Select
                    id="ms-filter-category"
                    label="Category"
                    value={filters.category}
                    placeholder="All categories"
                    options={options.categories}
                    onChange={(value) => set('category', value)}
                />

                <Select
                    id="ms-filter-staff"
                    label="Assigned staff"
                    value={filters.staff}
                    placeholder="All staff"
                    options={options.staff}
                    onChange={(value) => set('staff', value)}
                />

                <span className="st-dates">
                    <label htmlFor="ms-filter-from">From</label>
                    <input
                        id="ms-filter-from"
                        type="date"
                        value={filters.from}
                        max={filters.to || undefined}
                        onChange={(event) => set('from', event.target.value)}
                    />
                    <label htmlFor="ms-filter-to">To</label>
                    <input
                        id="ms-filter-to"
                        type="date"
                        value={filters.to}
                        min={filters.from || undefined}
                        onChange={(event) => set('to', event.target.value)}
                    />
                </span>
            </div>

            <div className="ms-quick-row">
                <span className="ms-quick-label">Quick filters:</span>
                <Chip
                    tone="blue"
                    label="Unread only"
                    active={filters.unread === '1'}
                    onClick={() => toggle('unread')}
                />
                <Chip
                    tone="amber"
                    label="Needs reply"
                    active={filters.needs_reply === '1'}
                    onClick={() => toggle('needs_reply')}
                />
                <Chip
                    tone="red"
                    label="High priority"
                    active={filters.priority === 'high'}
                    onClick={() => set('priority', filters.priority === 'high' ? '' : 'high')}
                />
                {hasActiveFilters && (
                    <button type="button" className="ms-clear" onClick={onClear}>
                        <RotateCcw size={13} aria-hidden="true" />
                        Clear filters
                    </button>
                )}
            </div>
        </section>
    );
}
