import React from 'react';
import { ChevronLeft, ChevronRight, Search, SlidersHorizontal } from 'lucide-react';

const VIEWS = [
    { key: 'week', label: 'Week' },
    { key: 'day', label: 'Day' },
    { key: 'month', label: 'Month' },
];

function Select({ label, value, options, onChange }) {
    if (options.length === 0) {
        return null;
    }

    return (
        <label className="sch-select">
            <span className="sch-sr-only">{label}</span>
            <select value={value ?? ''} onChange={(event) => onChange(event.target.value)}>
                <option value="">{label}</option>
                {options.map((option) => (
                    <option key={option.value} value={option.value}>{option.label}</option>
                ))}
            </select>
        </label>
    );
}

export default function Toolbar({
    filters,
    options,
    range,
    activeFilters,
    filtersOpen,
    onToggleFilters,
    onChange,
    onClear,
    onDate,
    onView,
}) {
    return (
        <section className="sch-toolbar">
            <div className="sch-toolbar-row">
                <div className="sch-nav">
                    <button type="button" aria-label="Previous" onClick={() => onDate(range?.previous)}>
                        <ChevronLeft size={16} aria-hidden="true" />
                    </button>
                    <span className="sch-nav-label">{range?.label}</span>
                    <button type="button" aria-label="Next" onClick={() => onDate(range?.next)}>
                        <ChevronRight size={16} aria-hidden="true" />
                    </button>
                </div>

                <button
                    type="button"
                    className="sch-button"
                    disabled={range?.is_current}
                    onClick={() => onDate(range?.today)}
                >
                    Today
                </button>

                <div className="sch-search">
                    <Search size={15} aria-hidden="true" />
                    <input
                        type="search"
                        value={filters.search ?? ''}
                        placeholder="Search classes or trainers"
                        aria-label="Search the timetable"
                        onChange={(event) => onChange({ search: event.target.value })}
                    />
                </div>

                <button
                    type="button"
                    className="sch-button"
                    data-active={filtersOpen ? 'true' : 'false'}
                    aria-expanded={filtersOpen}
                    onClick={onToggleFilters}
                >
                    <SlidersHorizontal size={14} aria-hidden="true" />
                    Filters
                    {activeFilters > 0 && <span className="sch-badge">{activeFilters}</span>}
                </button>

                <div className="sch-view-toggle" role="group" aria-label="Calendar range">
                    {VIEWS.map((view) => (
                        <button
                            type="button"
                            key={view.key}
                            data-active={range?.view === view.key}
                            onClick={() => onView(view.key)}
                        >
                            {view.label}
                        </button>
                    ))}
                </div>
            </div>

            {filtersOpen && (
                <div className="sch-toolbar-row sch-toolbar-filters">
                    <Select
                        label="All classes"
                        value={filters.class === '' ? '' : String(filters.class)}
                        options={options.classes ?? []}
                        onChange={(value) => onChange({ class: value })}
                    />
                    <Select
                        label="All trainers"
                        value={filters.trainer === '' ? '' : String(filters.trainer)}
                        options={options.trainers ?? []}
                        onChange={(value) => onChange({ trainer: value })}
                    />
                    <Select
                        label="All studios"
                        value={filters.location}
                        options={options.locations ?? []}
                        onChange={(value) => onChange({ location: value })}
                    />
                    {activeFilters > 0 && (
                        <button type="button" className="sch-link-button" onClick={onClear}>
                            Clear {activeFilters === 1 ? 'filter' : `${activeFilters} filters`}
                        </button>
                    )}
                </div>
            )}
        </section>
    );
}
