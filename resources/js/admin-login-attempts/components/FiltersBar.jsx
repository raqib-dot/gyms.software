import React, { useEffect, useState } from 'react';

const FIELDS = ['search', 'status', 'type', 'method', 'gym_id', 'email', 'ip', 'date_from', 'date_to'];

export default function FiltersBar({ filters, options, hasActiveFilters, onApply, onClear }) {
    const [draft, setDraft] = useState(() => Object.fromEntries(FIELDS.map((key) => [key, filters[key] ?? ''])));
    const [showAdvanced, setShowAdvanced] = useState(() => Boolean(filters.type || filters.method || filters.gym_id || filters.email || filters.ip));

    // Keep the draft in sync when filters reset from outside (e.g. Reset button).
    useEffect(() => {
        setDraft(Object.fromEntries(FIELDS.map((key) => [key, filters[key] ?? ''])));
    }, [filters]);

    const setField = (key) => (event) => {
        const { value } = event.target;
        setDraft((prev) => ({ ...prev, [key]: value }));
    };

    const submit = (event) => {
        event.preventDefault();
        onApply(draft);
    };

    return (
        <section className="la-card la-panel la-filters">
            <div className="la-card-head">
                <h2>Search &amp; filters</h2>
                {hasActiveFilters ? <span className="la-head-hint is-warn">Filters are limiting the table and totals.</span> : null}
            </div>

            <form onSubmit={submit}>
                <div className="la-filter-grid">
                    <label className="la-field is-wide">
                        Search
                        <input
                            type="text"
                            className="la-input"
                            placeholder="Email, IP address, user, failure reason"
                            value={draft.search}
                            onChange={setField('search')}
                        />
                    </label>
                    <label className="la-field">
                        Status
                        <select className="la-select" value={draft.status} onChange={setField('status')}>
                            <option value="">All statuses</option>
                            {(options?.statuses ?? []).map((option) => (
                                <option key={option.value} value={option.value}>{option.label}</option>
                            ))}
                        </select>
                    </label>
                    <label className="la-field">
                        From
                        <input type="date" className="la-input" value={draft.date_from} onChange={setField('date_from')} />
                    </label>
                    <label className="la-field">
                        To
                        <input type="date" className="la-input" value={draft.date_to} onChange={setField('date_to')} />
                    </label>
                </div>

                {showAdvanced ? (
                    <div className="la-filter-grid is-advanced">
                        <label className="la-field">
                            Type
                            <select className="la-select" value={draft.type} onChange={setField('type')}>
                                <option value="">All types</option>
                                {(options?.types ?? []).map((option) => (
                                    <option key={option.value} value={option.value}>{option.label}</option>
                                ))}
                            </select>
                        </label>
                        <label className="la-field">
                            Method
                            <select className="la-select" value={draft.method} onChange={setField('method')}>
                                <option value="">All methods</option>
                                {(options?.methods ?? []).map((option) => (
                                    <option key={option.value} value={option.value}>{option.label}</option>
                                ))}
                            </select>
                        </label>
                        <label className="la-field">
                            Gym / node
                            <select className="la-select" value={draft.gym_id} onChange={setField('gym_id')}>
                                <option value="">All gyms</option>
                                {(options?.gyms ?? []).map((option) => (
                                    <option key={option.value} value={option.value}>{option.label}</option>
                                ))}
                            </select>
                        </label>
                        <label className="la-field">
                            Email
                            <input type="text" className="la-input" placeholder="Filter by email" value={draft.email} onChange={setField('email')} />
                        </label>
                        <label className="la-field">
                            IP address
                            <input type="text" className="la-input is-mono" placeholder="Filter by IP" value={draft.ip} onChange={setField('ip')} />
                        </label>
                    </div>
                ) : null}

                <div className="la-filter-actions">
                    <button type="submit" className="la-btn is-primary">Apply filters</button>
                    <button type="button" className="la-btn" onClick={onClear}>Reset</button>
                    <button type="button" className="la-btn is-ghost" onClick={() => setShowAdvanced((prev) => !prev)}>
                        {showAdvanced ? 'Hide advanced filters' : 'Advanced filters'}
                    </button>
                </div>
            </form>
        </section>
    );
}
