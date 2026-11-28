import React, { useEffect, useRef, useState } from 'react';
import { IconCalendar, IconChevronDown, IconFilter, IconSearch, IconX } from './icons';

export function Select({ id, value, onChange, children, lead, ariaLabel, title }) {
    return (
        <div className={`nl-select-wrap${lead ? ' has-lead' : ''}`} title={title}>
            {lead ? <span className="nl-select-lead">{lead}</span> : null}
            <select id={id} value={value} onChange={(event) => onChange(event.target.value)} aria-label={ariaLabel}>
                {children}
            </select>
            <span className="nl-select-chev"><IconChevronDown /></span>
        </div>
    );
}

export default function FiltersBar({ filters, options, activeCount, onApply, onClear }) {
    const [term, setTerm] = useState(filters.q ?? '');
    const [moreOpen, setMoreOpen] = useState(Boolean(filters.source || filters.range === 'custom'));
    const debounceRef = useRef(null);
    const termRef = useRef(term);
    termRef.current = term;
    const appliedRef = useRef(filters.q ?? '');
    appliedRef.current = filters.q ?? '';

    // Keep the box in sync when filters change externally (Clear all filters).
    useEffect(() => {
        const applied = filters.q ?? '';
        if (applied !== termRef.current) {
            setTerm(applied);
        }
    }, [filters.q]);

    // Debounced search: apply once typing pauses, only if it differs from what is applied.
    useEffect(() => {
        clearTimeout(debounceRef.current);
        if (term === appliedRef.current) {
            return undefined;
        }
        debounceRef.current = setTimeout(() => {
            if (term !== appliedRef.current) {
                onApply({ q: term });
            }
        }, 350);
        return () => clearTimeout(debounceRef.current);
    }, [term]); // eslint-disable-line react-hooks/exhaustive-deps

    const setRange = (range) => {
        if (range === 'custom') {
            setMoreOpen(true);
            onApply({ range, from: filters.from ?? '', to: filters.to ?? '' });
            return;
        }
        onApply({ range, from: '', to: '' });
    };

    const setDate = (key, value) => {
        onApply({ range: 'custom', [key]: value });
    };

    const rangeLabel = (options?.ranges ?? []).find((option) => option.value === filters.range)?.label ?? 'All time';

    return (
        <>
            <div className="nl-toolbar">
                <label className="nl-search">
                    <input
                        type="search"
                        value={term}
                        onChange={(event) => setTerm(event.target.value)}
                        placeholder="Search by Launch ID, UUID, node name…"
                        aria-label="Search launches"
                    />
                    {term ? (
                        <button type="button" className="nl-search-clear" onClick={() => setTerm('')} aria-label="Clear search">
                            <IconX />
                        </button>
                    ) : null}
                    <IconSearch />
                </label>

                <Select ariaLabel="Filter by status" value={filters.status ?? ''} onChange={(value) => onApply({ status: value })}>
                    <option value="">Status: All</option>
                    {(options?.statuses ?? []).map((option) => (
                        <option key={option.value} value={option.value}>{option.label}</option>
                    ))}
                </Select>

                <Select ariaLabel="Filter by server node" value={filters.server ?? ''} onChange={(value) => onApply({ server: value })}>
                    <option value="">Server: All</option>
                    {(options?.servers ?? []).map((option) => (
                        <option key={option.value} value={option.value}>
                            {option.label} ({option.count})
                        </option>
                    ))}
                </Select>

                <span className="nl-toolbar-spacer" />

                <Select ariaLabel="Date range" title={rangeLabel} lead={<IconCalendar />} value={filters.range ?? 'all'} onChange={setRange}>
                    {(options?.ranges ?? []).map((option) => (
                        <option key={option.value} value={option.value}>{option.label}</option>
                    ))}
                </Select>

                <button
                    type="button"
                    className={`nl-btn nl-btn-outline nl-btn-sm${moreOpen ? ' is-active' : ''}`}
                    onClick={() => setMoreOpen((open) => !open)}
                    aria-expanded={moreOpen}
                >
                    <IconFilter />
                    Filters
                    {activeCount > 0 ? <span className="nl-filter-count">{activeCount}</span> : null}
                </button>
            </div>

            {moreOpen ? (
                <div className="nl-toolbar-more">
                    <label className="nl-field">
                        <span>Source</span>
                        <Select ariaLabel="Filter by launch source" value={filters.source ?? ''} onChange={(value) => onApply({ source: value })}>
                            <option value="">All sources</option>
                            {(options?.sources ?? []).map((option) => (
                                <option key={option.value} value={option.value}>{option.label}</option>
                            ))}
                        </Select>
                    </label>

                    <label className="nl-field">
                        <span>Created from</span>
                        <input
                            type="date"
                            className="nl-date"
                            value={filters.from ?? ''}
                            max={filters.to || undefined}
                            onChange={(event) => setDate('from', event.target.value)}
                        />
                    </label>

                    <label className="nl-field">
                        <span>Created to</span>
                        <input
                            type="date"
                            className="nl-date"
                            value={filters.to ?? ''}
                            min={filters.from || undefined}
                            onChange={(event) => setDate('to', event.target.value)}
                        />
                    </label>

                    <span className="nl-toolbar-spacer" />

                    {activeCount > 0 ? (
                        <button type="button" className="nl-link-btn" onClick={onClear}>
                            Clear all filters
                        </button>
                    ) : null}
                </div>
            ) : null}
        </>
    );
}
