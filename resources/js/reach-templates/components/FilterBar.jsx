import React from 'react';
import { RotateCcw, Search } from 'lucide-react';

function Select({ label, value, options, onChange }) {
    if (!options || options.length === 0) {
        return null;
    }

    return (
        <label className="tpl-select">
            <span className="tpl-sr-only">{label}</span>
            <select value={value ?? ''} onChange={(event) => onChange(event.target.value)}>
                <option value="">{label}</option>
                {options.map((option) => (
                    <option key={option.value} value={option.value}>{option.label}</option>
                ))}
            </select>
        </label>
    );
}

export default function FilterBar({ filters, options, activeFilters, onChange, onClear }) {
    return (
        <section className="tpl-filter-bar">
            <div className="tpl-search">
                <Search size={15} aria-hidden="true" />
                <input
                    type="search"
                    value={filters.search ?? ''}
                    placeholder="Search templates by name, subject or keyword…"
                    aria-label="Search templates"
                    onChange={(event) => onChange({ search: event.target.value })}
                />
            </div>

            <Select
                label="All categories"
                value={filters.category}
                options={options.categories}
                onChange={(value) => onChange({ category: value })}
            />
            <Select
                label="All types"
                value={filters.type}
                options={options.types}
                onChange={(value) => onChange({ type: value })}
            />
            <Select
                label="All statuses"
                value={filters.status}
                options={options.statuses}
                onChange={(value) => onChange({ status: value })}
            />

            <button
                type="button"
                className="tpl-button"
                disabled={activeFilters === 0}
                onClick={onClear}
            >
                <RotateCcw size={14} aria-hidden="true" />
                Clear
            </button>

            <label className="tpl-select tpl-sort">
                <span className="tpl-sr-only">Sort by</span>
                <select value={filters.sort ?? 'recent'} onChange={(event) => onChange({ sort: event.target.value })}>
                    {(options.sorts ?? []).map((option) => (
                        <option key={option.value} value={option.value}>{option.label}</option>
                    ))}
                </select>
            </label>
        </section>
    );
}
