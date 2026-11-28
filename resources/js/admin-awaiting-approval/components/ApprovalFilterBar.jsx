import React, { useEffect, useMemo, useState } from 'react';
import { ChevronDown, Flag, Search, SlidersHorizontal, UserRound, Users } from 'lucide-react';

const asArray = (value) => (Array.isArray(value) ? value : []);

function SelectControl({ icon: Icon, value, options, label, control, onChange }) {
    return (
        <label className={`aap-select-control is-${control}`}>
            {Icon ? <Icon className="aap-select-icon" size={16} aria-hidden="true" /> : null}
            <span className="sr-only">{label}</span>
            <select value={value || ''} aria-label={label} onChange={(event) => onChange(event.target.value)}>
                {asArray(options).map((option) => (
                    <option value={option.value ?? option.id ?? ''} key={`${label}-${option.value ?? option.id ?? option.label}`}>
                        {option.label ?? option.name}
                    </option>
                ))}
            </select>
            <ChevronDown className="aap-select-caret" size={15} aria-hidden="true" />
        </label>
    );
}

export default function ApprovalFilterBar({
    filters,
    options,
    selectedCount,
    selectedReadyCount,
    bulkLoading = false,
    onChange,
    onBulkApproveReady,
    onBulkManualReview,
    onExportSelected,
}) {
    const [search, setSearch] = useState(filters.q || '');

    useEffect(() => {
        setSearch(filters.q || '');
    }, [filters.q]);

    useEffect(() => {
        const handle = window.setTimeout(() => {
            if (search !== (filters.q || '')) {
                onChange({ q: search, page: 1 });
            }
        }, 300);

        return () => window.clearTimeout(handle);
    }, [filters.q, onChange, search]);

    const gymOptions = useMemo(() => [
        { value: '', label: 'All Gyms' },
        ...asArray(options.gyms),
    ], [options.gyms]);

    return (
        <section className="aap-filters-panel">
            <div className="aap-filters-form">
                <label className="aap-search-control">
                    <Search size={17} aria-hidden="true" />
                    <span className="sr-only">Search approvals</span>
                    <input
                        type="search"
                        value={search}
                        placeholder="Search by name, email or gym..."
                        onChange={(event) => setSearch(event.target.value)}
                    />
                </label>
                <SelectControl
                    icon={UserRound}
                    control="role"
                    value={filters.role}
                    label="Role"
                    options={options.roles}
                    onChange={(role) => onChange({ role, page: 1 })}
                />
                <SelectControl
                    icon={Users}
                    control="gym"
                    value={filters.gym_id}
                    label="Gym"
                    options={gymOptions}
                    onChange={(gymId) => onChange({ gym_id: gymId, page: 1 })}
                />
                <SelectControl
                    icon={Flag}
                    control="status"
                    value={filters.status}
                    label="Status"
                    options={options.statuses}
                    onChange={(status) => onChange({ status, page: 1 })}
                />
                <SelectControl
                    icon={Flag}
                    control="risk"
                    value={filters.risk}
                    label="Risk"
                    options={options.risks}
                    onChange={(risk) => onChange({ risk, page: 1 })}
                />
                <SelectControl
                    icon={SlidersHorizontal}
                    control="sort"
                    value={filters.sort}
                    label="Sort"
                    options={options.sorts}
                    onChange={(sort) => onChange({ sort, page: 1 })}
                />
            </div>
            <div className="aap-bulk-wrap">
                <details className="aap-bulk-menu">
                    <summary className="aap-bulk-button" aria-label="Bulk actions">
                        <span>{selectedCount > 0 ? `${selectedCount} Selected` : 'Bulk Actions'}</span>
                        <ChevronDown size={15} aria-hidden="true" />
                    </summary>
                    <div className="aap-bulk-menu-list">
                        <button
                            type="button"
                            disabled={selectedReadyCount === 0 || bulkLoading}
                            onClick={onBulkApproveReady}
                        >
                            Approve selected ready users
                        </button>
                        <button
                            type="button"
                            disabled={selectedCount === 0 || bulkLoading}
                            onClick={onBulkManualReview}
                        >
                            Mark selected for manual review
                        </button>
                        <button
                            type="button"
                            disabled={selectedCount === 0 || bulkLoading}
                            onClick={onExportSelected}
                        >
                            Export selected
                        </button>
                    </div>
                </details>
            </div>
        </section>
    );
}
