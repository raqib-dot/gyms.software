import React, { useEffect, useRef, useState } from 'react';
import { RotateCcw, Search, SlidersHorizontal } from 'lucide-react';

export default function FiltersBar({ filters, options, loading, onChange, onReset }) {
    const [search, setSearch] = useState(filters.search);
    const [more, setMore] = useState(false);
    const moreRef = useRef(null);
    const debounceRef = useRef(null);

    useEffect(() => {
        setSearch(filters.search);
    }, [filters.search]);

    // Free-text search waits for a pause in typing before it hits the server.
    useEffect(() => {
        if (search === filters.search) {
            return undefined;
        }
        debounceRef.current = window.setTimeout(() => onChange({ search, page: 1 }), 350);

        return () => window.clearTimeout(debounceRef.current);
    }, [search, filters.search, onChange]);

    useEffect(() => {
        if (!more) {
            return undefined;
        }
        const onDocumentClick = (event) => {
            if (!moreRef.current?.contains(event.target)) {
                setMore(false);
            }
        };
        document.addEventListener('mousedown', onDocumentClick);

        return () => document.removeEventListener('mousedown', onDocumentClick);
    }, [more]);

    const extraCount = (filters.min_members > 0 ? 1 : 0) + (filters.trial_ending ? 1 : 0);

    return (
        <section className="agr-card agr-filters" aria-label="Gym filters">
            <div className="agr-search">
                <Search size={15} aria-hidden="true" />
                <input
                    type="search"
                    value={search}
                    placeholder="Search gyms or owners..."
                    aria-label="Search gyms or owners"
                    onChange={(event) => setSearch(event.target.value)}
                />
            </div>

            <label className="agr-select">
                <span>Region:</span>
                <select
                    value={filters.region}
                    disabled={loading}
                    onChange={(event) => onChange({ region: event.target.value, page: 1 })}
                >
                    <option value="all">All</option>
                    {options.regions.map((region) => (
                        <option key={region} value={region}>{region}</option>
                    ))}
                </select>
            </label>

            <label className="agr-select">
                <span>Status:</span>
                <select
                    value={filters.status}
                    disabled={loading}
                    onChange={(event) => onChange({ status: event.target.value, page: 1 })}
                >
                    <option value="all">All</option>
                    {options.statuses.map((status) => (
                        <option key={status.value} value={status.value}>{status.label}</option>
                    ))}
                </select>
            </label>

            <label className="agr-select">
                <span>Package:</span>
                <select
                    value={filters.package}
                    disabled={loading}
                    onChange={(event) => onChange({ package: event.target.value, page: 1 })}
                >
                    <option value="all">All</option>
                    {options.packages.map((item) => (
                        <option key={item.value} value={item.value}>{item.label}</option>
                    ))}
                </select>
            </label>

            <label className="agr-select">
                <span>Server node:</span>
                <select
                    value={filters.node}
                    disabled={loading}
                    onChange={(event) => onChange({ node: event.target.value, page: 1 })}
                >
                    <option value="all">All</option>
                    {options.nodes.map((node) => (
                        <option key={node.value} value={node.value}>{node.label}</option>
                    ))}
                </select>
            </label>

            <div className="agr-more" ref={moreRef}>
                <button
                    type="button"
                    className={`agr-more-btn${extraCount > 0 ? ' is-on' : ''}`}
                    aria-expanded={more}
                    onClick={() => setMore((value) => !value)}
                >
                    More filters
                    {extraCount > 0 && <span className="agr-more-count">{extraCount}</span>}
                    <SlidersHorizontal size={14} aria-hidden="true" />
                </button>

                {more && (
                    <div className="agr-more-panel">
                        <label className="agr-more-field">
                            <span>Minimum members</span>
                            <input
                                type="number"
                                min="0"
                                step="10"
                                value={filters.min_members}
                                onChange={(event) => onChange({ min_members: Math.max(0, Number(event.target.value) || 0), page: 1 })}
                            />
                        </label>
                        <label className="agr-more-check">
                            <input
                                type="checkbox"
                                checked={filters.trial_ending}
                                onChange={(event) => onChange({ trial_ending: event.target.checked, page: 1 })}
                            />
                            <span>Trial ends in the next 30 days</span>
                        </label>
                    </div>
                )}
            </div>

            <button type="button" className="agr-reset" disabled={loading} onClick={onReset}>
                <RotateCcw size={13} aria-hidden="true" />
                Reset
            </button>
        </section>
    );
}
