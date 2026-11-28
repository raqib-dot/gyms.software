import React, { useEffect, useRef, useState } from 'react';

export default function FiltersBar({ filters, hasActiveFilters, onApply, onClear }) {
    const [search, setSearch] = useState(filters.q);
    const debounceRef = useRef(null);

    // Keep the input in sync when filters are cleared externally.
    useEffect(() => {
        setSearch(filters.q);
    }, [filters.q]);

    useEffect(() => () => clearTimeout(debounceRef.current), []);

    const handleSearch = (value) => {
        setSearch(value);
        clearTimeout(debounceRef.current);
        debounceRef.current = setTimeout(() => onApply({ q: value.trim() }), 350);
    };

    const submitNow = () => {
        clearTimeout(debounceRef.current);
        onApply({ q: search.trim() });
    };

    return (
        <div className="csq-filters">
            <label className="csq-search">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
                    <circle cx="11" cy="11" r="7" />
                    <line x1="21" y1="21" x2="16.65" y2="16.65" />
                </svg>
                <input
                    type="search"
                    value={search}
                    placeholder="Search by ID, event or endpoint…"
                    onChange={(event) => handleSearch(event.target.value)}
                    onKeyDown={(event) => {
                        if (event.key === 'Enter') {
                            submitNow();
                        }
                    }}
                />
            </label>

            <select
                className="csq-select"
                value={filters.status}
                onChange={(event) => onApply({ status: event.target.value })}
                aria-label="Filter by status"
            >
                <option value="">All statuses</option>
                <option value="pending">Pending</option>
                <option value="retrying">Retrying</option>
                <option value="failed">Failed</option>
                <option value="delivered">Delivered</option>
            </select>

            <select
                className="csq-select"
                value={filters.direction}
                onChange={(event) => onApply({ direction: event.target.value })}
                aria-label="Filter by direction"
            >
                <option value="">All directions</option>
                <option value="admin_to_client">Admin → Client</option>
                <option value="client_to_admin">Client → Admin</option>
            </select>

            <div className="csq-daterange">
                <input
                    type="date"
                    value={filters.from}
                    max={filters.to || undefined}
                    onChange={(event) => onApply({ from: event.target.value })}
                    aria-label="Created from"
                />
                <span aria-hidden="true">–</span>
                <input
                    type="date"
                    value={filters.to}
                    min={filters.from || undefined}
                    onChange={(event) => onApply({ to: event.target.value })}
                    aria-label="Created to"
                />
            </div>

            <button type="button" className="csq-btn" onClick={submitNow}>
                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
                    <path d="M22 3H2l8 9.46V19l4 2v-8.54L22 3z" />
                </svg>
                Filter
            </button>

            {hasActiveFilters ? (
                <button type="button" className="csq-link-btn" onClick={onClear}>Clear all</button>
            ) : null}
        </div>
    );
}
