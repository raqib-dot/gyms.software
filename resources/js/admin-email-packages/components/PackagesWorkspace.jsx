import React, { useEffect, useRef, useState } from 'react';
import {
    ArrowDown,
    ArrowUp,
    ChevronLeft,
    ChevronRight,
    Copy,
    Download,
    Filter,
    Mail,
    MoreHorizontal,
    Pencil,
    Rows3,
    Search,
} from 'lucide-react';
import { Badge, Spinner } from '../../admin-system-settings/components/ui.jsx';
import { STATUS_META, formatDate, formatDateTime, formatMoney, formatNumber, usageTone } from './shared.jsx';

const TABS = [
    { key: '', label: 'All Packages' },
    { key: 'active', label: 'Active' },
    { key: 'trial', label: 'Trial' },
    { key: 'inactive', label: 'Inactive' },
    { key: 'draft', label: 'Draft' },
    { key: 'legacy', label: 'Legacy' },
    { key: 'archived', label: 'Archived' },
];

const SORTABLE_COLUMNS = [
    { key: 'name', label: 'Package Name' },
    { key: 'assigned', label: 'Assigned Gyms', sortable: false },
    { key: 'limit', label: 'Emails / Month' },
    { key: 'used', label: 'Used (Month)', sortable: false },
    { key: 'price', label: 'Price' },
    { key: 'status', label: 'Status' },
    { key: 'created', label: 'Created' },
];

function RowMenu({ row, onAction }) {
    const [open, setOpen] = useState(false);
    const wrapRef = useRef(null);

    useEffect(() => {
        if (!open) return undefined;
        const close = (event) => {
            if (!wrapRef.current?.contains(event.target)) setOpen(false);
        };
        document.addEventListener('mousedown', close);
        return () => document.removeEventListener('mousedown', close);
    }, [open]);

    const act = (action) => {
        setOpen(false);
        onAction(action, row);
    };

    return (
        <span className="epk-menu-wrap" ref={wrapRef}>
            <button
                type="button"
                className="epk-icon-button"
                aria-haspopup="menu"
                aria-expanded={open}
                aria-label={`More actions for ${row.name}`}
                onClick={(event) => {
                    event.stopPropagation();
                    setOpen((value) => !value);
                }}
            >
                <MoreHorizontal size={15} aria-hidden="true" />
            </button>
            {open ? (
                <span className="epk-menu" role="menu" onClick={(event) => event.stopPropagation()}>
                    <button type="button" role="menuitem" onClick={() => act('assignments')}>View assigned gyms</button>
                    {row.status !== 'active' ? (
                        <button type="button" role="menuitem" onClick={() => act('activate')}>Activate</button>
                    ) : null}
                    {row.status === 'active' ? (
                        <>
                            <button type="button" role="menuitem" onClick={() => act('deactivate')}>Deactivate</button>
                            {!row.isDefault ? (
                                <button type="button" role="menuitem" onClick={() => act('default')}>Set as default</button>
                            ) : null}
                        </>
                    ) : null}
                    {row.status !== 'legacy' && row.status !== 'archived' && row.status !== 'draft' ? (
                        <button type="button" role="menuitem" onClick={() => act('legacy')}>Mark as legacy</button>
                    ) : null}
                    {row.status !== 'archived' ? (
                        <button type="button" role="menuitem" onClick={() => act('archive')}>Archive</button>
                    ) : null}
                    <button
                        type="button"
                        role="menuitem"
                        className="is-danger"
                        disabled={!row.deletable}
                        title={row.deletable ? undefined : 'Only unassigned draft packages can be deleted'}
                        onClick={() => act('delete')}
                    >
                        Delete draft
                    </button>
                </span>
            ) : null}
        </span>
    );
}

export default function PackagesWorkspace({
    list,
    loading,
    selectedId,
    density,
    onDensityToggle,
    onQueryChange,
    onSelect,
    onRowAction,
    onExportHref,
}) {
    const filters = list?.filters || {};
    const rows = list?.rows || [];
    const pagination = list?.pagination || {};
    const statusCounts = list?.statusCounts || {};
    const [filtersOpen, setFiltersOpen] = useState(false);
    const filterRef = useRef(null);

    useEffect(() => {
        if (!filtersOpen) return undefined;
        const close = (event) => {
            if (!filterRef.current?.contains(event.target)) setFiltersOpen(false);
        };
        document.addEventListener('mousedown', close);
        return () => document.removeEventListener('mousedown', close);
    }, [filtersOpen]);

    const activeFilterCount = ['quota', 'billing', 'assigned'].filter((key) => filters[key]).length;
    const hasAnyPackages = (statusCounts.all ?? 0) > 0;

    const sortIndicator = (key) => {
        if (filters.sort !== key) return null;
        return filters.direction === 'desc'
            ? <ArrowDown size={12} aria-hidden="true" />
            : <ArrowUp size={12} aria-hidden="true" />;
    };

    const toggleSort = (key) => {
        if (filters.sort === key) {
            onQueryChange({ sort: key, direction: filters.direction === 'asc' ? 'desc' : 'asc', page: 1 });
        } else {
            onQueryChange({ sort: key, direction: 'asc', page: 1 });
        }
    };

    const pageNumbers = [];
    const lastPage = pagination.lastPage || 1;
    for (let page = 1; page <= lastPage; page++) {
        if (lastPage <= 7 || page === 1 || page === lastPage || Math.abs(page - (pagination.currentPage || 1)) <= 1) {
            pageNumbers.push(page);
        } else if (pageNumbers[pageNumbers.length - 1] !== '…') {
            pageNumbers.push('…');
        }
    }

    return (
        <section className="sys-panel" aria-labelledby="epk-workspace-title">
            <h2 id="epk-workspace-title" className="sr-only">Email packages</h2>

            <div className="epk-tabs" role="tablist" aria-label="Filter packages by status">
                {TABS.map((tab) => {
                    const count = tab.key === '' ? statusCounts.all : statusCounts[tab.key];
                    return (
                        <button
                            key={tab.key || 'all'}
                            type="button"
                            role="tab"
                            aria-selected={filters.status === tab.key}
                            className="epk-tab"
                            onClick={() => onQueryChange({ status: tab.key, page: 1 })}
                        >
                            {tab.label}
                            {count ? <span className="epk-tab-count">{formatNumber(count)}</span> : null}
                        </button>
                    );
                })}
            </div>

            <div className="epk-toolbar">
                <label className="epk-search">
                    <Search size={14} aria-hidden="true" />
                    <input
                        type="search"
                        value={filters.search || ''}
                        placeholder="Search packages..."
                        aria-label="Search packages by name, slug or description"
                        onChange={(event) => onQueryChange({ search: event.target.value, page: 1 }, { debounce: true })}
                    />
                </label>

                <span className="epk-toolbar-spacer" />

                <span className="epk-filter-pop" ref={filterRef}>
                    <button
                        type="button"
                        className="sys-button"
                        aria-haspopup="true"
                        aria-expanded={filtersOpen}
                        onClick={() => setFiltersOpen((value) => !value)}
                    >
                        <Filter size={13} aria-hidden="true" /> Filters
                        {activeFilterCount > 0 ? <span className="epk-filter-count">{activeFilterCount}</span> : null}
                    </button>
                    {filtersOpen ? (
                        <span className="epk-filter-panel">
                            <label>
                                Quota type
                                <select
                                    className="epk-per-page"
                                    value={filters.quota || ''}
                                    onChange={(event) => onQueryChange({ quota: event.target.value, page: 1 })}
                                >
                                    <option value="">Any</option>
                                    <option value="finite">Finite allowance</option>
                                    <option value="unlimited">Unlimited</option>
                                </select>
                            </label>
                            <label>
                                Billing period
                                <select
                                    className="epk-per-page"
                                    value={filters.billing || ''}
                                    onChange={(event) => onQueryChange({ billing: event.target.value, page: 1 })}
                                >
                                    <option value="">Any</option>
                                    <option value="monthly">Monthly</option>
                                    <option value="yearly">Yearly</option>
                                </select>
                            </label>
                            <label>
                                Assigned gyms
                                <select
                                    className="epk-per-page"
                                    value={filters.assigned || ''}
                                    onChange={(event) => onQueryChange({ assigned: event.target.value, page: 1 })}
                                >
                                    <option value="">Any</option>
                                    <option value="yes">Has assigned gyms</option>
                                    <option value="no">No assigned gyms</option>
                                </select>
                            </label>
                            {activeFilterCount > 0 ? (
                                <button
                                    type="button"
                                    className="sys-button"
                                    onClick={() => onQueryChange({ quota: '', billing: '', assigned: '', page: 1 })}
                                >
                                    Clear all
                                </button>
                            ) : null}
                        </span>
                    ) : null}
                </span>

                <a className="sys-button" href={onExportHref} title="Download all packages as CSV">
                    <Download size={13} aria-hidden="true" /> Export
                </a>

                <button
                    type="button"
                    className="epk-icon-button"
                    aria-pressed={density === 'compact'}
                    aria-label={density === 'compact' ? 'Switch to comfortable rows' : 'Switch to compact rows'}
                    title={density === 'compact' ? 'Comfortable rows' : 'Compact rows'}
                    onClick={onDensityToggle}
                >
                    <Rows3 size={15} aria-hidden="true" />
                </button>
            </div>

            <div className="epk-table-wrap">
                <table className="epk-table">
                    <thead>
                        <tr>
                            {SORTABLE_COLUMNS.map((column) => (
                                <th key={column.key} scope="col" aria-sort={filters.sort === column.key ? (filters.direction === 'desc' ? 'descending' : 'ascending') : undefined}>
                                    {column.sortable === false ? column.label : (
                                        <button type="button" onClick={() => toggleSort(column.key)}>
                                            {column.label} {sortIndicator(column.key)}
                                        </button>
                                    )}
                                </th>
                            ))}
                            <th scope="col"><span className="sr-only">Actions</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        {loading && rows.length === 0 ? (
                            [0, 1, 2, 3, 4].map((index) => (
                                <tr key={`skeleton-${index}`} aria-hidden="true">
                                    <td colSpan={8}><span className="epk-skeleton" /></td>
                                </tr>
                            ))
                        ) : rows.length === 0 ? (
                            <tr>
                                <td colSpan={8}>
                                    <div className="epk-empty">
                                        {hasAnyPackages ? (
                                            <>
                                                <span>No packages match the selected filters.</span>
                                                <button
                                                    type="button"
                                                    className="sys-button"
                                                    onClick={() => onQueryChange({ status: '', search: '', quota: '', billing: '', assigned: '', page: 1 })}
                                                >
                                                    Clear Filters
                                                </button>
                                            </>
                                        ) : (
                                            <>
                                                <span>No email packages have been created.</span>
                                                <button type="button" className="sys-button sys-button-primary" onClick={() => onRowAction('create')}>
                                                    Create First Package
                                                </button>
                                            </>
                                        )}
                                    </div>
                                </td>
                            </tr>
                        ) : (
                            rows.map((row) => {
                                const status = STATUS_META[row.status] || STATUS_META.draft;
                                return (
                                    <tr
                                        key={row.id}
                                        tabIndex={0}
                                        aria-selected={selectedId === row.id}
                                        className={selectedId === row.id ? 'is-selected' : ''}
                                        onClick={() => onSelect(row)}
                                        onKeyDown={(event) => {
                                            if (event.key === 'Enter' || event.key === ' ') {
                                                event.preventDefault();
                                                onSelect(row);
                                            }
                                        }}
                                    >
                                        <td>
                                            <span className="epk-cell-package">
                                                <span className="epk-cell-icon"><Mail size={15} aria-hidden="true" /></span>
                                                <span>
                                                    <span className="epk-cell-name">
                                                        {row.name}
                                                        {row.isDefault ? <> <Badge tone="blue">Default</Badge></> : null}
                                                    </span>
                                                    {row.description ? <span className="epk-cell-desc">{row.description}</span> : null}
                                                </span>
                                            </span>
                                        </td>
                                        <td>{formatNumber(row.assignedGyms)}</td>
                                        <td>{row.unlimited ? 'Unlimited' : formatNumber(row.monthlyEmailLimit)}</td>
                                        <td>
                                            <span className="epk-usage">
                                                <span className="epk-usage-count">{formatNumber(row.usedThisMonth)}</span>
                                                {row.unlimited ? (
                                                    <span className="epk-usage-pct">Unlimited</span>
                                                ) : row.utilization !== null && row.assignedGyms > 0 ? (
                                                    <>
                                                        <span
                                                            className={`epk-usage-bar ${usageTone(row.utilization)}`}
                                                            role="progressbar"
                                                            aria-valuenow={row.utilization}
                                                            aria-valuemin={0}
                                                            aria-valuemax={100}
                                                            aria-label={`${row.utilization}% of this month's allowance used`}
                                                        >
                                                            <span style={{ width: `${Math.min(100, row.utilization)}%` }} />
                                                        </span>
                                                        <span className="epk-usage-pct">{row.utilization}%</span>
                                                    </>
                                                ) : (
                                                    <span className="epk-usage-pct">No assigned gyms</span>
                                                )}
                                            </span>
                                        </td>
                                        <td>
                                            <span className="epk-price-cell">
                                                <strong>{Number(row.price) > 0 ? formatMoney(row.price, row.currency) : 'Free'}</strong>
                                                <span>
                                                    {row.status === 'trial' && row.trialDays
                                                        ? `/ ${row.trialDays} days`
                                                        : `/ ${row.billingPeriod === 'yearly' ? 'year' : 'month'}`}
                                                </span>
                                            </span>
                                        </td>
                                        <td><Badge tone={status.tone}>{status.label}</Badge></td>
                                        <td title={formatDateTime(row.createdAt)}>{formatDate(row.createdAt)}</td>
                                        <td onClick={(event) => event.stopPropagation()}>
                                            <span className="epk-row-actions">
                                                <button
                                                    type="button"
                                                    className="epk-icon-button"
                                                    aria-label={`Edit ${row.name}`}
                                                    onClick={() => onRowAction('edit', row)}
                                                >
                                                    <Pencil size={14} aria-hidden="true" />
                                                </button>
                                                <button
                                                    type="button"
                                                    className="epk-icon-button"
                                                    aria-label={`Duplicate ${row.name}`}
                                                    onClick={() => onRowAction('duplicate', row)}
                                                >
                                                    <Copy size={14} aria-hidden="true" />
                                                </button>
                                                <RowMenu row={row} onAction={onRowAction} />
                                            </span>
                                        </td>
                                    </tr>
                                );
                            })
                        )}
                    </tbody>
                </table>
            </div>

            <div className="epk-pagination">
                <span aria-live="polite">
                    {pagination.total
                        ? `Showing ${formatNumber(pagination.from || 0)} to ${formatNumber(pagination.to || 0)} of ${formatNumber(pagination.total)} packages`
                        : 'No packages'}
                    {loading ? <> <Spinner size={12} /></> : null}
                </span>
                <span className="epk-page-buttons">
                    <button
                        type="button"
                        className="epk-page-button"
                        aria-label="Previous page"
                        disabled={(pagination.currentPage || 1) <= 1}
                        onClick={() => onQueryChange({ page: (pagination.currentPage || 1) - 1 })}
                    >
                        <ChevronLeft size={14} aria-hidden="true" />
                    </button>
                    {pageNumbers.map((page, index) => (
                        page === '…'
                            ? <span key={`gap-${index}`}>…</span>
                            : (
                                <button
                                    key={page}
                                    type="button"
                                    className={`epk-page-button ${page === pagination.currentPage ? 'is-current' : ''}`}
                                    aria-current={page === pagination.currentPage ? 'page' : undefined}
                                    onClick={() => onQueryChange({ page })}
                                >
                                    {page}
                                </button>
                            )
                    ))}
                    <button
                        type="button"
                        className="epk-page-button"
                        aria-label="Next page"
                        disabled={(pagination.currentPage || 1) >= lastPage}
                        onClick={() => onQueryChange({ page: (pagination.currentPage || 1) + 1 })}
                    >
                        <ChevronRight size={14} aria-hidden="true" />
                    </button>
                </span>
                <select
                    className="epk-per-page"
                    value={pagination.perPage || 10}
                    aria-label="Rows per page"
                    onChange={(event) => onQueryChange({ per_page: Number(event.target.value), page: 1 })}
                >
                    {[10, 25, 50, 100].map((size) => <option key={size} value={size}>{size} / page</option>)}
                </select>
            </div>
        </section>
    );
}
