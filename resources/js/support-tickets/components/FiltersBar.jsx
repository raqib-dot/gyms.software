import React from 'react';
import { ChevronDown, Search, X } from 'lucide-react';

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

/**
 * Search, status/priority/category selects and a created-between date range.
 * Every change refetches the table; the search box is debounced upstream.
 */
export default function FiltersBar({ filters, options, hasActiveFilters, onChange, onClear }) {
    const set = (key, value, extra) => onChange({ ...filters, [key]: value }, extra);

    return (
        <div className="ro-toolbar st-filters">
            <label className="st-search" htmlFor="st-search-input">
                <Search size={14} aria-hidden="true" />
                <input
                    id="st-search-input"
                    type="search"
                    value={filters.search}
                    placeholder="Search by ticket ID or subject"
                    onChange={(event) => set('search', event.target.value, { debounceSearch: true })}
                />
            </label>

            <Select
                id="st-filter-status"
                label="Status"
                value={filters.status}
                placeholder="All statuses"
                options={options.statuses}
                onChange={(value) => set('status', value)}
            />

            <Select
                id="st-filter-priority"
                label="Priority"
                value={filters.priority}
                placeholder="All priorities"
                options={options.priorities}
                onChange={(value) => set('priority', value)}
            />

            <Select
                id="st-filter-category"
                label="Category"
                value={filters.category}
                placeholder="All categories"
                options={options.categories}
                onChange={(value) => set('category', value)}
            />

            <span className="st-dates">
                <label htmlFor="st-filter-from">From</label>
                <input
                    id="st-filter-from"
                    type="date"
                    value={filters.from}
                    max={filters.to || undefined}
                    onChange={(event) => set('from', event.target.value)}
                />
                <label htmlFor="st-filter-to">To</label>
                <input
                    id="st-filter-to"
                    type="date"
                    value={filters.to}
                    min={filters.from || undefined}
                    onChange={(event) => set('to', event.target.value)}
                />
            </span>

            <span className="ro-toolbar-spacer" />

            {hasActiveFilters && (
                <button type="button" className="ro-button" onClick={onClear}>
                    <X size={13} />
                    Clear
                </button>
            )}
        </div>
    );
}
