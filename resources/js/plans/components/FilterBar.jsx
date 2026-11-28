import React from 'react';
import { Search } from 'lucide-react';

function Select({ label, value, options, onChange }) {
    if (options.length === 0) {
        return null;
    }

    return (
        <label className="pln-select">
            <span className="pln-sr-only">{label}</span>
            <select value={value ?? ''} onChange={(event) => onChange(event.target.value)}>
                <option value="">{label}</option>
                {options.map((option) => (
                    <option key={option.value} value={option.value}>{option.label}</option>
                ))}
            </select>
        </label>
    );
}

export default function FilterBar({ filters, options, activeFilters, showing, total, onChange, onClear }) {
    return (
        <section className="pln-filter-bar">
            <div className="pln-search">
                <Search size={15} aria-hidden="true" />
                <input
                    type="search"
                    value={filters.search ?? ''}
                    placeholder="Search plans by name"
                    aria-label="Search plans"
                    onChange={(event) => onChange({ search: event.target.value })}
                />
            </div>

            <Select
                label="Any status"
                value={filters.status}
                options={options.statuses ?? []}
                onChange={(value) => onChange({ status: value })}
            />
            <Select
                label="Any billing"
                value={filters.billing}
                options={options.billings ?? []}
                onChange={(value) => onChange({ billing: value })}
            />

            {activeFilters > 0 && (
                <button type="button" className="pln-link-button" onClick={onClear}>
                    Clear {activeFilters === 1 ? 'filter' : `${activeFilters} filters`}
                </button>
            )}

            <span className="pln-filter-count">
                {showing === total ? `${total} ${total === 1 ? 'plan' : 'plans'}` : `${showing} of ${total} plans`}
            </span>

            <label className="pln-select pln-sort">
                <span className="pln-sr-only">Sort by</span>
                <select value={filters.sort ?? 'order'} onChange={(event) => onChange({ sort: event.target.value })}>
                    {(options.sorts ?? []).map((option) => (
                        <option key={option.value} value={option.value}>{option.label}</option>
                    ))}
                </select>
            </label>
        </section>
    );
}
