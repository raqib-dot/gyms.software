import React from 'react';
import { LayoutGrid, Rows3, Search } from 'lucide-react';

function Select({ label, value, options, onChange }) {
    if (options.length === 0) {
        return null;
    }

    return (
        <label className="trn-select">
            <span className="trn-sr-only">{label}</span>
            <select value={value ?? ''} onChange={(event) => onChange(event.target.value)}>
                <option value="">{label}</option>
                {options.map((option) => (
                    <option key={option.value} value={option.value}>{option.label}</option>
                ))}
            </select>
        </label>
    );
}

export default function FilterBar({ filters, options, activeFilters, onChange, onClear, onView }) {
    return (
        <section className="trn-filter-bar">
            <div className="trn-search">
                <Search size={15} aria-hidden="true" />
                <input
                    type="search"
                    value={filters.search ?? ''}
                    placeholder="Search by name, email or specialty"
                    aria-label="Search trainers"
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
                label="Any specialty"
                value={filters.specialty}
                options={options.specialties ?? []}
                onChange={(value) => onChange({ specialty: value })}
            />
            <Select
                label="Any availability"
                value={filters.availability}
                options={options.availability ?? []}
                onChange={(value) => onChange({ availability: value })}
            />
            <Select
                label="Any class"
                value={filters.class === '' ? '' : String(filters.class)}
                options={options.classes ?? []}
                onChange={(value) => onChange({ class: value })}
            />

            {activeFilters > 0 && (
                <button type="button" className="trn-link-button" onClick={onClear}>
                    Clear {activeFilters === 1 ? 'filter' : `${activeFilters} filters`}
                </button>
            )}

            <label className="trn-select trn-sort">
                <span className="trn-sr-only">Sort by</span>
                <select value={filters.sort ?? 'name'} onChange={(event) => onChange({ sort: event.target.value })}>
                    {(options.sorts ?? []).map((option) => (
                        <option key={option.value} value={option.value}>{option.label}</option>
                    ))}
                </select>
            </label>

            <div className="trn-view-toggle" role="group" aria-label="Trainer layout">
                <button type="button" data-active={filters.view !== 'list'} onClick={() => onView('grid')}>
                    <LayoutGrid size={14} aria-hidden="true" />
                    <span className="trn-sr-only">Cards</span>
                </button>
                <button type="button" data-active={filters.view === 'list'} onClick={() => onView('list')}>
                    <Rows3 size={14} aria-hidden="true" />
                    <span className="trn-sr-only">Table</span>
                </button>
            </div>
        </section>
    );
}
