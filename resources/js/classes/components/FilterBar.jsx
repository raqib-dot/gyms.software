import React from 'react';
import { CalendarRange, ChevronLeft, ChevronRight, LayoutGrid, Rows3, Search } from 'lucide-react';

function Select({ label, value, options, onChange }) {
    if (options.length === 0) {
        return null;
    }

    return (
        <label className="cls-select">
            <span className="cls-sr-only">{label}</span>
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
    week,
    activeFilters,
    onChange,
    onClear,
    onWeek,
    onView,
}) {
    return (
        <section className="cls-filter-bar">
            <div className="cls-search">
                <Search size={15} aria-hidden="true" />
                <input
                    type="search"
                    value={filters.search ?? ''}
                    placeholder="Search classes, categories or studios"
                    aria-label="Search the timetable"
                    onChange={(event) => onChange({ search: event.target.value })}
                />
            </div>

            <Select
                label="All categories"
                value={filters.category}
                options={options.categories ?? []}
                onChange={(value) => onChange({ category: value })}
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
                <button type="button" className="cls-link-button" onClick={onClear}>
                    Clear {activeFilters === 1 ? 'filter' : `${activeFilters} filters`}
                </button>
            )}

            <div className="cls-week-nav">
                <CalendarRange size={15} aria-hidden="true" />
                <span className="cls-week-label">{week?.label}</span>
                <button type="button" aria-label="Previous week" onClick={() => onWeek(week?.previous)}>
                    <ChevronLeft size={16} aria-hidden="true" />
                </button>
                <button type="button" aria-label="Next week" onClick={() => onWeek(week?.next)}>
                    <ChevronRight size={16} aria-hidden="true" />
                </button>
                {!week?.is_current && (
                    <button type="button" className="cls-week-today" onClick={() => onWeek(week?.current)}>
                        This week
                    </button>
                )}
            </div>

            <div className="cls-view-toggle" role="group" aria-label="Timetable layout">
                <button
                    type="button"
                    data-active={filters.view === 'calendar'}
                    onClick={() => onView('calendar')}
                >
                    <LayoutGrid size={14} aria-hidden="true" />
                    Calendar
                </button>
                <button
                    type="button"
                    data-active={filters.view === 'table'}
                    onClick={() => onView('table')}
                >
                    <Rows3 size={14} aria-hidden="true" />
                    Table
                </button>
            </div>
        </section>
    );
}
