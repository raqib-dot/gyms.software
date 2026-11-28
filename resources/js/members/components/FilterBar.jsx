import React, { useRef, useState } from 'react';
import { ChevronDown, LayoutGrid, List, Search, SlidersHorizontal, X } from 'lucide-react';
import Popover from './Popover';
import { countActiveFilters } from '../hooks/useMembers';

const FIELDS = [
    { key: 'status', label: 'Status', placeholder: 'All statuses', optionsKey: 'statuses' },
    { key: 'plan', label: 'Membership plan', placeholder: 'All plans', optionsKey: 'plans' },
    { key: 'access', label: 'Access', placeholder: 'All access', optionsKey: 'access' },
    { key: 'attendance', label: 'Attendance', placeholder: 'All', optionsKey: 'attendance' },
    { key: 'renewal', label: 'Renewal date', placeholder: 'Any date', optionsKey: 'renewal' },
    { key: 'joined', label: 'Joined date', placeholder: 'Any time', optionsKey: 'joined' },
];

function FilterSelect({ label, placeholder, options, value, onChange }) {
    const triggerRef = useRef(null);
    const [open, setOpen] = useState(false);
    const selected = options.find((option) => String(option.value) === String(value));

    const choose = (next) => {
        setOpen(false);
        onChange(next);
    };

    return (
        <div className="mbr-field">
            <span className="mbr-field-label">{label}</span>
            <button
                ref={triggerRef}
                type="button"
                className="mbr-field-control"
                aria-haspopup="menu"
                aria-expanded={open}
                onClick={() => setOpen((current) => !current)}
            >
                {selected ? (
                    <span className="mbr-field-chip">
                        {selected.label}
                        <span
                            className="mbr-field-chip-clear"
                            role="button"
                            tabIndex={0}
                            aria-label={`Clear ${label.toLowerCase()} filter`}
                            onClick={(event) => {
                                event.stopPropagation();
                                choose('');
                            }}
                            onKeyDown={(event) => {
                                if (event.key === 'Enter' || event.key === ' ') {
                                    event.preventDefault();
                                    event.stopPropagation();
                                    choose('');
                                }
                            }}
                        >
                            <X size={11} aria-hidden="true" />
                        </span>
                    </span>
                ) : (
                    <span className="mbr-field-placeholder">{placeholder}</span>
                )}
                <ChevronDown size={15} className="mbr-field-caret" aria-hidden="true" />
            </button>

            <Popover
                open={open}
                anchorRef={triggerRef}
                onClose={() => setOpen(false)}
                matchWidth
                label={label}
                className="mbr-popover-list"
            >
                <button
                    type="button"
                    role="menuitemradio"
                    aria-checked={!selected}
                    className={!selected ? 'is-selected' : ''}
                    onClick={() => choose('')}
                >
                    {placeholder}
                </button>
                {options.map((option) => (
                    <button
                        key={option.value}
                        type="button"
                        role="menuitemradio"
                        aria-checked={selected?.value === option.value}
                        className={selected?.value === option.value ? 'is-selected' : ''}
                        onClick={() => choose(option.value)}
                    >
                        {option.label}
                    </button>
                ))}
            </Popover>
        </div>
    );
}

export default function FilterBar({ filters, options, total, view, onView, onChange, onClear }) {
    const [expanded, setExpanded] = useState(true);
    const activeCount = countActiveFilters(filters);

    return (
        <section className="mbr-panel mbr-filters" aria-label="Filter members">
            <div className="mbr-filters-top">
                <label className="mbr-search">
                    <Search size={16} aria-hidden="true" />
                    <input
                        type="search"
                        value={filters.search}
                        placeholder="Search name, email, phone or member ID"
                        aria-label="Search members"
                        onChange={(event) => onChange({ search: event.target.value })}
                    />
                </label>

                <div className="mbr-filters-tools">
                    <button
                        type="button"
                        className="mbr-button mbr-button-quiet"
                        aria-expanded={expanded}
                        onClick={() => setExpanded((current) => !current)}
                    >
                        <SlidersHorizontal size={15} aria-hidden="true" />
                        More filters
                        {activeCount > 0 && <span className="mbr-count-badge">{activeCount}</span>}
                    </button>

                    <button
                        type="button"
                        className="mbr-button mbr-button-quiet"
                        onClick={onClear}
                        disabled={activeCount === 0}
                    >
                        Clear all
                    </button>

                    <div className="mbr-view-toggle" role="group" aria-label="Layout">
                        <button
                            type="button"
                            aria-label="Table view"
                            aria-pressed={view === 'table'}
                            className={view === 'table' ? 'is-active' : ''}
                            onClick={() => onView('table')}
                        >
                            <List size={16} aria-hidden="true" />
                        </button>
                        <button
                            type="button"
                            aria-label="Card view"
                            aria-pressed={view === 'grid'}
                            className={view === 'grid' ? 'is-active' : ''}
                            onClick={() => onView('grid')}
                        >
                            <LayoutGrid size={16} aria-hidden="true" />
                        </button>
                    </div>
                </div>
            </div>

            {expanded && (
                <div className="mbr-filters-row">
                    {FIELDS.map((field) => (
                        <FilterSelect
                            key={field.key}
                            label={field.label}
                            placeholder={field.placeholder}
                            options={options[field.optionsKey] ?? []}
                            value={filters[field.key]}
                            onChange={(value) => onChange({ [field.key]: value })}
                        />
                    ))}
                </div>
            )}

            <p className="mbr-result-count">
                {Number(total ?? 0).toLocaleString()} {total === 1 ? 'result' : 'results'}
            </p>
        </section>
    );
}
