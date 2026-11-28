import React from 'react';
import { Copy, Download, Filter, Search } from 'lucide-react';

const asArray = (value) => (Array.isArray(value) ? value : []);

function SelectControl({ className, label, value, options, onChange }) {
    return (
        <label className={`aus-select ${className || ''}`.trim()}>
            <span className="sr-only">{label}</span>
            <select value={value || ''} aria-label={label} onChange={(event) => onChange(event.target.value)}>
                {asArray(options).map((option) => (
                    <option value={option.value} key={`${label}-${option.value}`}>
                        {option.label}
                    </option>
                ))}
            </select>
        </label>
    );
}

export default function UsersFilterBar({
    filters,
    options,
    selectedCount,
    exporting = false,
    onChange,
    onExport,
    onBulkOpen,
}) {
    const roleOptions = asArray(options.roles).length > 0 ? options.roles : [
        { value: '', label: 'All Roles' },
    ];
    const gymOptions = [{ value: '', label: 'All Gyms' }, ...asArray(options.gyms)];
    const statusOptions = asArray(options.statuses).length > 0 ? options.statuses : [
        { value: '', label: 'All Status' },
    ];
    const sortOptions = asArray(options.sorts).length > 0 ? options.sorts : [
        { value: 'recently_active', label: 'Recently Active' },
    ];

    return (
        <section className="aus-panel aus-filter-panel">
            <div className="aus-filter-form" role="search">
                <label className="aus-search">
                    <span className="sr-only">Search users</span>
                    <Search size={17} aria-hidden="true" />
                    <input
                        type="search"
                        value={filters.search || ''}
                        placeholder="Search users, emails, gyms..."
                        onChange={(event) => onChange({ search: event.target.value }, { debounce: true })}
                    />
                </label>

                <SelectControl className="is-role" label="Role" value={filters.role} options={roleOptions} onChange={(role) => onChange({ role })} />
                <SelectControl className="is-gym" label="Gym" value={filters.gym_id} options={gymOptions} onChange={(gym_id) => onChange({ gym_id })} />
                <SelectControl className="is-status" label="Status" value={filters.status} options={statusOptions} onChange={(status) => onChange({ status })} />
                <SelectControl className="is-sort" label="Sort" value={filters.sort} options={sortOptions} onChange={(sort) => onChange({ sort })} />

                <button type="button" className="aus-button aus-button-primary is-filter" onClick={() => onChange({ page: 1 })}>
                    <Filter size={16} aria-hidden="true" />
                    <span>Filter</span>
                </button>
            </div>
            <div className="aus-filter-actions">
                <button type="button" className="aus-button" disabled={exporting} onClick={onExport}>
                    <Download size={16} aria-hidden="true" />
                    <span>{exporting ? 'Exporting...' : 'Export'}</span>
                </button>
                <button type="button" className="aus-button" disabled={selectedCount === 0} onClick={onBulkOpen}>
                    <Copy size={16} aria-hidden="true" />
                    <span>Bulk Actions{selectedCount > 0 ? ` (${selectedCount})` : ''}</span>
                </button>
            </div>
        </section>
    );
}
