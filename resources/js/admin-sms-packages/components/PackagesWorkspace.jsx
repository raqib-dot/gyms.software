import React, { useEffect, useRef, useState } from 'react';
import {
    ArrowDown,
    ArrowUp,
    ChevronLeft,
    ChevronRight,
    Download,
    MoreHorizontal,
    Pencil,
    Search,
} from 'lucide-react';
import { Badge, Spinner } from '../../admin-system-settings/components/ui.jsx';
import { STATUS_META, formatMoney, formatNumber, formatRate } from './shared.jsx';

const TABS = [
    { key: '', label: 'All Packages', countKey: 'all' },
    { key: 'active', label: 'Active', countKey: 'active' },
    { key: 'inactive', label: 'Inactive', countKey: 'inactive' },
    { key: 'unlinked', label: 'Not on Stripe', countKey: 'unlinked' },
];

const COLUMNS = [
    { key: 'name', label: 'Package' },
    { key: 'credit', label: 'Credit' },
    { key: 'price', label: 'Price' },
    { key: 'sends', label: 'Est. UK sends', sortable: false },
    { key: 'order', label: 'Order' },
    { key: 'status', label: 'Status', sortable: false },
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
        <span className="spk-menu-wrap" ref={wrapRef}>
            <button
                type="button"
                className="spk-icon-button"
                aria-haspopup="menu"
                aria-expanded={open}
                aria-label={`More actions for ${row.name}`}
                onClick={() => setOpen((value) => !value)}
            >
                <MoreHorizontal size={15} aria-hidden="true" />
            </button>
            {open ? (
                <span className="spk-menu" role="menu">
                    {row.isActive ? (
                        <button type="button" role="menuitem" onClick={() => act('deactivate')}>
                            Deactivate
                        </button>
                    ) : (
                        <button
                            type="button"
                            role="menuitem"
                            disabled={!row.stripePriceId}
                            title={row.stripePriceId ? undefined : 'Add a Stripe price ID first'}
                            onClick={() => act('activate')}
                        >
                            Activate
                        </button>
                    )}
                    <button
                        type="button"
                        role="menuitem"
                        className="is-danger"
                        disabled={row.isActive}
                        title={row.isActive ? 'Deactivate the package before deleting it' : undefined}
                        onClick={() => act('delete')}
                    >
                        Delete
                    </button>
                </span>
            ) : null}
        </span>
    );
}

export default function PackagesWorkspace({ list, loading, onQueryChange, onRowAction, exportHref }) {
    const filters = list?.filters || {};
    const rows = list?.rows || [];
    const pagination = list?.pagination || {};
    const statusCounts = list?.statusCounts || {};
    const ukRatePence = list?.ukRatePence ?? null;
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

    const lastPage = pagination.lastPage || 1;
    const currentPage = pagination.currentPage || 1;

    return (
        <section className="sys-panel" aria-labelledby="spk-workspace-title">
            <h2 id="spk-workspace-title" className="sr-only">SMS top-up packages</h2>

            <div className="spk-tabs" role="tablist" aria-label="Filter packages">
                {TABS.map((tab) => {
                    const count = statusCounts[tab.countKey];
                    return (
                        <button
                            key={tab.key || 'all'}
                            type="button"
                            role="tab"
                            aria-selected={(filters.status || '') === tab.key}
                            className="spk-tab"
                            onClick={() => onQueryChange({ status: tab.key, page: 1 })}
                        >
                            {tab.label}
                            {count ? <span className="spk-tab-count">{formatNumber(count)}</span> : null}
                        </button>
                    );
                })}
            </div>

            <div className="spk-toolbar">
                <label className="spk-search">
                    <Search size={14} aria-hidden="true" />
                    <input
                        type="search"
                        value={filters.search || ''}
                        placeholder="Search by name or Stripe price ID..."
                        aria-label="Search packages by name or Stripe price ID"
                        onChange={(event) => onQueryChange({ search: event.target.value, page: 1 }, { debounce: true })}
                    />
                </label>

                <span className="spk-toolbar-spacer" />

                {loading ? <Spinner /> : null}

                <a className="sys-button" href={exportHref} title="Download every package as CSV">
                    <Download size={13} aria-hidden="true" /> Export
                </a>
            </div>

            <div className="spk-table-wrap">
                <table className="spk-table">
                    <thead>
                        <tr>
                            {COLUMNS.map((column) => (
                                <th
                                    key={column.key}
                                    scope="col"
                                    aria-sort={filters.sort === column.key
                                        ? (filters.direction === 'desc' ? 'descending' : 'ascending')
                                        : undefined}
                                >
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
                        {rows.length === 0 ? (
                            <tr>
                                <td colSpan={COLUMNS.length + 1} className="spk-empty">
                                    {hasAnyPackages
                                        ? 'No packages match these filters.'
                                        : 'No top-up packages yet. Create one so gyms can buy SMS credit.'}
                                </td>
                            </tr>
                        ) : rows.map((row) => {
                            const meta = STATUS_META[row.status] || STATUS_META.inactive;
                            return (
                                <tr key={row.id}>
                                    <td>
                                        <span className="spk-row-name">{row.name}</span>
                                        <span className="spk-row-sub">
                                            {row.stripePriceId || 'Not linked to Stripe'}
                                        </span>
                                    </td>
                                    <td>{formatMoney(row.credit)}</td>
                                    <td>
                                        {formatMoney(row.price)}
                                        {row.creditPerPound && row.creditPerPound !== 1 ? (
                                            <span className="spk-row-sub">
                                                {row.creditPerPound}× credit per £1
                                            </span>
                                        ) : null}
                                    </td>
                                    <td>
                                        {row.estimatedUkSends === null || row.estimatedUkSends === undefined
                                            ? <span className="spk-muted">No UK rate imported</span>
                                            : formatNumber(row.estimatedUkSends)}
                                    </td>
                                    <td>{formatNumber(row.displayOrder)}</td>
                                    <td><Badge tone={meta.tone}>{meta.label}</Badge></td>
                                    <td className="spk-row-actions">
                                        <button
                                            type="button"
                                            className="spk-icon-button"
                                            aria-label={`Edit ${row.name}`}
                                            onClick={() => onRowAction('edit', row)}
                                        >
                                            <Pencil size={15} aria-hidden="true" />
                                        </button>
                                        <RowMenu row={row} onAction={onRowAction} />
                                    </td>
                                </tr>
                            );
                        })}
                    </tbody>
                </table>
            </div>

            <div className="spk-table-foot">
                <span className="spk-table-note">
                    {ukRatePence
                        ? `Estimated sends use the current UK rate of ${formatRate(ukRatePence)} per segment. Other countries cost more or less.`
                        : 'Import destination pricing to estimate how many sends a package buys.'}
                </span>
                {lastPage > 1 ? (
                    <span className="spk-pager">
                        <button
                            type="button"
                            className="spk-icon-button"
                            disabled={currentPage <= 1}
                            aria-label="Previous page"
                            onClick={() => onQueryChange({ page: currentPage - 1 })}
                        >
                            <ChevronLeft size={15} aria-hidden="true" />
                        </button>
                        <span>Page {currentPage} of {lastPage}</span>
                        <button
                            type="button"
                            className="spk-icon-button"
                            disabled={currentPage >= lastPage}
                            aria-label="Next page"
                            onClick={() => onQueryChange({ page: currentPage + 1 })}
                        >
                            <ChevronRight size={15} aria-hidden="true" />
                        </button>
                    </span>
                ) : null}
            </div>
        </section>
    );
}
