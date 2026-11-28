import React, { useRef, useState } from 'react';
import { Bookmark, ChevronDown, Search } from 'lucide-react';
import Popover from './Popover';

function Select({ label, value, options, onChange }) {
    if (!options || options.length === 0) {
        return null;
    }

    return (
        <label className="pay-select">
            <span className="pay-sr-only">{label}</span>
            <select value={value ?? ''} onChange={(event) => onChange(event.target.value)}>
                <option value="">{label}</option>
                {options.map((option) => (
                    <option key={option.value} value={option.value}>{option.label}</option>
                ))}
            </select>
        </label>
    );
}

export default function FilterBar({
    filters,
    options,
    activeFilters,
    currencySymbol,
    onChange,
    onClear,
    onView,
}) {
    const viewRef = useRef(null);
    const [viewOpen, setViewOpen] = useState(false);
    const views = options.views ?? [];

    return (
        <section className="pay-filter-bar">
            <div className="pay-search">
                <Search size={15} aria-hidden="true" />
                <input
                    type="search"
                    value={filters.search ?? ''}
                    placeholder="Search by reference, member or email"
                    aria-label="Search payments"
                    onChange={(event) => onChange({ search: event.target.value })}
                />
            </div>

            <Select
                label="All statuses"
                value={filters.status}
                options={options.statuses}
                onChange={(value) => onChange({ status: value })}
            />
            <Select
                label="All providers"
                value={filters.provider}
                options={options.providers}
                onChange={(value) => onChange({ provider: value })}
            />
            <Select
                label="All methods"
                value={filters.method}
                options={options.methods}
                onChange={(value) => onChange({ method: value })}
            />

            <div className="pay-range" role="group" aria-label="Date range">
                <input
                    type="date"
                    value={filters.from ?? ''}
                    aria-label="From date"
                    onChange={(event) => onChange({ from: event.target.value })}
                />
                <span aria-hidden="true">–</span>
                <input
                    type="date"
                    value={filters.to ?? ''}
                    aria-label="To date"
                    onChange={(event) => onChange({ to: event.target.value })}
                />
            </div>

            <div className="pay-range pay-amount" role="group" aria-label="Amount range">
                <span className="pay-amount-mark" aria-hidden="true">{currencySymbol}</span>
                <input
                    type="number"
                    min="0"
                    step="0.01"
                    value={filters.min ?? ''}
                    placeholder="Min"
                    aria-label="Smallest amount"
                    onChange={(event) => onChange({ min: event.target.value })}
                />
                <span aria-hidden="true">–</span>
                <input
                    type="number"
                    min="0"
                    step="0.01"
                    value={filters.max ?? ''}
                    placeholder="Max"
                    aria-label="Largest amount"
                    onChange={(event) => onChange({ max: event.target.value })}
                />
            </div>

            {views.length > 0 && (
                <>
                    <button
                        ref={viewRef}
                        type="button"
                        className="pay-button"
                        aria-haspopup="menu"
                        aria-expanded={viewOpen}
                        onClick={() => setViewOpen((open) => !open)}
                    >
                        <Bookmark size={14} aria-hidden="true" />
                        Views
                        <ChevronDown size={14} aria-hidden="true" />
                    </button>
                    <Popover
                        open={viewOpen}
                        anchorRef={viewRef}
                        align="end"
                        label="Saved views"
                        className="pay-popover-list"
                        onClose={() => setViewOpen(false)}
                    >
                        {views.map((view) => (
                            <button
                                key={view.key}
                                type="button"
                                role="menuitem"
                                onClick={() => {
                                    setViewOpen(false);
                                    onView(view);
                                }}
                            >
                                {view.label}
                            </button>
                        ))}
                    </Popover>
                </>
            )}

            {activeFilters > 0 && (
                <button type="button" className="pay-link-button" onClick={onClear}>
                    Clear {activeFilters === 1 ? 'filter' : `${activeFilters} filters`}
                </button>
            )}

            <label className="pay-select pay-sort">
                <span className="pay-sr-only">Sort by</span>
                <select value={filters.sort ?? 'newest'} onChange={(event) => onChange({ sort: event.target.value })}>
                    {(options.sorts ?? []).map((option) => (
                        <option key={option.value} value={option.value}>{option.label}</option>
                    ))}
                </select>
            </label>
        </section>
    );
}
