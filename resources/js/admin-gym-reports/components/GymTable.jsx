import React, { useEffect, useRef, useState } from 'react';
import {
    ArrowDownRight,
    ArrowUpRight,
    ChevronLeft,
    ChevronRight,
    Columns3,
    ExternalLink,
    Minus,
    Search,
} from 'lucide-react';
import { formatNumber, formatRelativeTime, formatSignedPct } from '../formatters';

const COLUMNS = [
    { key: 'status', label: 'Status' },
    { key: 'package', label: 'Package' },
    { key: 'region', label: 'Region / node' },
    { key: 'members', label: 'Members' },
    { key: 'activeMemberships', label: 'Active memberships' },
    { key: 'growth', label: 'Member growth' },
    { key: 'attendance', label: 'Attendance today' },
    { key: 'risk', label: 'Churn risk' },
    { key: 'activity', label: 'Last activity' },
];

const SORTS = [
    { value: 'growth_desc', label: 'Growth: high to low' },
    { value: 'growth_asc', label: 'Growth: low to high' },
    { value: 'members_desc', label: 'Members: high to low' },
    { value: 'members_asc', label: 'Members: low to high' },
    { value: 'attendance_desc', label: 'Attendance today' },
    { value: 'risk_desc', label: 'Churn risk' },
    { value: 'activity_desc', label: 'Most recent activity' },
    { value: 'name_asc', label: 'Name A–Z' },
];

const STORAGE_KEY = 'admin-gym-reports:columns';

const readStoredColumns = () => {
    try {
        const stored = JSON.parse(window.localStorage.getItem(STORAGE_KEY) ?? 'null');
        if (stored && typeof stored === 'object') {
            return COLUMNS.reduce((acc, column) => ({ ...acc, [column.key]: stored[column.key] !== false }), {});
        }
    } catch {
        // A corrupt entry just falls back to every column being visible.
    }

    return COLUMNS.reduce((acc, column) => ({ ...acc, [column.key]: true }), {});
};

// A gym on a client node only has the totals its server reports to this one.
function NotAvailable() {
    return (
        <span className="agr-muted" title="The server this gym runs on does not report this figure.">
            Not available
        </span>
    );
}

const numberOrNotAvailable = (value) => (value == null ? <NotAvailable /> : formatNumber(value));

function GrowthCell({ row }) {
    if (row.growthPct == null) {
        return <span className="agr-muted">Not compared</span>;
    }

    const Icon = row.growthDirection === 'up' ? ArrowUpRight : row.growthDirection === 'down' ? ArrowDownRight : Minus;

    return (
        <span className={`agr-growth-cell tone-${row.growthDirection}`}>
            <Icon size={13} aria-hidden="true" />
            {formatSignedPct(row.growthPct)}
        </span>
    );
}

export default function GymTable({ table, filters, statuses, loading, onChange, generatedAt }) {
    const [search, setSearch] = useState(filters.table_search);
    const [columns, setColumns] = useState(readStoredColumns);
    const [columnsOpen, setColumnsOpen] = useState(false);
    const columnsRef = useRef(null);
    const debounceRef = useRef(null);

    useEffect(() => {
        setSearch(filters.table_search);
    }, [filters.table_search]);

    useEffect(() => {
        if (search === filters.table_search) {
            return undefined;
        }
        debounceRef.current = window.setTimeout(() => onChange({ table_search: search, page: 1 }), 350);

        return () => window.clearTimeout(debounceRef.current);
    }, [search, filters.table_search, onChange]);

    useEffect(() => {
        window.localStorage.setItem(STORAGE_KEY, JSON.stringify(columns));
    }, [columns]);

    useEffect(() => {
        if (!columnsOpen) {
            return undefined;
        }
        const onDocumentClick = (event) => {
            if (!columnsRef.current?.contains(event.target)) {
                setColumnsOpen(false);
            }
        };
        document.addEventListener('mousedown', onDocumentClick);

        return () => document.removeEventListener('mousedown', onDocumentClick);
    }, [columnsOpen]);

    const visible = (key) => columns[key] !== false;

    return (
        <section className="agr-card agr-table-card" aria-label="Gym performance">
            <div className="agr-table-head">
                <div>
                    <h2 className="agr-card-title">Gym performance</h2>
                    <p className="agr-card-sub">
                        {formatNumber(table.total)} {table.total === 1 ? 'gym' : 'gyms'}
                        {' · '}
                        Updated {formatRelativeTime(generatedAt)}
                    </p>
                </div>

                <div className="agr-table-tools">
                    <div className="agr-search is-compact">
                        <Search size={14} aria-hidden="true" />
                        <input
                            type="search"
                            value={search}
                            placeholder="Search gyms..."
                            aria-label="Search the gym performance table"
                            onChange={(event) => setSearch(event.target.value)}
                        />
                    </div>

                    <label className="agr-select">
                        <span>Status:</span>
                        <select
                            value={filters.table_status}
                            disabled={loading}
                            onChange={(event) => onChange({ table_status: event.target.value, page: 1 })}
                        >
                            <option value="all">All</option>
                            {statuses.map((status) => (
                                <option key={status.value} value={status.value}>{status.label}</option>
                            ))}
                        </select>
                    </label>

                    <label className="agr-check">
                        <input
                            type="checkbox"
                            checked={filters.risk_only}
                            onChange={(event) => onChange({ risk_only: event.target.checked, page: 1 })}
                        />
                        <span>Risk only</span>
                    </label>

                    <div className="agr-columns" ref={columnsRef}>
                        <button
                            type="button"
                            className="agr-tool-btn"
                            aria-expanded={columnsOpen}
                            onClick={() => setColumnsOpen((value) => !value)}
                        >
                            <Columns3 size={14} aria-hidden="true" />
                            Columns
                        </button>
                        {columnsOpen && (
                            <div className="agr-columns-panel">
                                {COLUMNS.map((column) => (
                                    <label key={column.key}>
                                        <input
                                            type="checkbox"
                                            checked={visible(column.key)}
                                            onChange={(event) => setColumns((current) => ({
                                                ...current,
                                                [column.key]: event.target.checked,
                                            }))}
                                        />
                                        <span>{column.label}</span>
                                    </label>
                                ))}
                            </div>
                        )}
                    </div>

                    <label className="agr-select">
                        <span>Sort:</span>
                        <select
                            value={filters.sort}
                            disabled={loading}
                            onChange={(event) => onChange({ sort: event.target.value, page: 1 })}
                        >
                            {SORTS.map((sort) => (
                                <option key={sort.value} value={sort.value}>{sort.label}</option>
                            ))}
                        </select>
                    </label>
                </div>
            </div>

            <div className="agr-table-scroll">
                <table className="agr-table">
                    <thead>
                        <tr>
                            <th scope="col">Gym</th>
                            {visible('status') && <th scope="col">Status</th>}
                            {visible('package') && <th scope="col">Package</th>}
                            {visible('region') && <th scope="col">Region / node</th>}
                            {visible('members') && <th scope="col" className="is-num">Members</th>}
                            {visible('activeMemberships') && <th scope="col" className="is-num">Active memberships</th>}
                            {visible('growth') && <th scope="col" className="is-num">Member growth</th>}
                            {visible('attendance') && <th scope="col" className="is-num">Attendance today</th>}
                            {visible('risk') && <th scope="col">Churn risk</th>}
                            {visible('activity') && <th scope="col">Last activity</th>}
                            <th scope="col" className="is-action"><span className="agr-sr">Open gym</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        {table.rows.length === 0 ? (
                            <tr>
                                <td colSpan={12} className="agr-table-empty">
                                    No gyms match these filters. Clear the search or reset the filters to see the full list.
                                </td>
                            </tr>
                        ) : table.rows.map((row) => (
                            <tr key={row.id}>
                                <th scope="row">
                                    <span className="agr-gym">
                                        <span className="agr-avatar" aria-hidden="true">{row.initials}</span>
                                        <span>
                                            <a className="agr-gym-name" href={row.href}>{row.name}</a>
                                            <span className="agr-gym-owner">Owner: {row.owner}</span>
                                        </span>
                                    </span>
                                </th>
                                {visible('status') && (
                                    <td><span className={`agr-pill tone-${row.status}`}>{row.statusLabel}</span></td>
                                )}
                                {visible('package') && <td>{row.package}</td>}
                                {visible('region') && (
                                    <td>
                                        <span className="agr-region-cell">
                                            {row.region}
                                            <em>{row.node}</em>
                                        </span>
                                    </td>
                                )}
                                {visible('members') && <td className="is-num">{numberOrNotAvailable(row.members)}</td>}
                                {visible('activeMemberships') && <td className="is-num">{numberOrNotAvailable(row.activeMemberships)}</td>}
                                {visible('growth') && (
                                    <td className="is-num">
                                        {row.onClientNode ? <NotAvailable /> : (
                                            <>
                                                <GrowthCell row={row} />
                                                <span className="agr-growth-sub">{formatNumber(row.newMembers)} joined</span>
                                            </>
                                        )}
                                    </td>
                                )}
                                {visible('attendance') && <td className="is-num">{numberOrNotAvailable(row.attendanceToday)}</td>}
                                {visible('risk') && (
                                    <td>
                                        {row.onClientNode ? <NotAvailable /> : (
                                            <span className={`agr-pill tone-risk-${row.risk}`} title={`Risk score ${row.riskScore}/100`}>
                                                {row.riskLabel}
                                            </span>
                                        )}
                                    </td>
                                )}
                                {visible('activity') && (
                                    <td className="agr-muted">
                                        {row.onClientNode ? <NotAvailable /> : formatRelativeTime(row.lastActivityAt)}
                                    </td>
                                )}
                                <td className="is-action">
                                    <a className="agr-row-link" href={row.href} aria-label={`Open ${row.name}`}>
                                        <ExternalLink size={14} aria-hidden="true" />
                                    </a>
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>

            <div className="agr-table-foot">
                <p>
                    {table.total === 0
                        ? 'Nothing to show'
                        : `Showing ${formatNumber(table.from)}–${formatNumber(table.to)} of ${formatNumber(table.total)}`}
                </p>

                <div className="agr-pager">
                    <label className="agr-select">
                        <span>Rows per page:</span>
                        <select
                            value={filters.per_page}
                            disabled={loading}
                            onChange={(event) => onChange({ per_page: Number(event.target.value), page: 1 })}
                        >
                            {[10, 25, 50, 100].map((size) => (
                                <option key={size} value={size}>{size}</option>
                            ))}
                        </select>
                    </label>

                    <button
                        type="button"
                        className="agr-page-btn"
                        disabled={loading || table.page <= 1}
                        aria-label="Previous page"
                        onClick={() => onChange({ page: table.page - 1 })}
                    >
                        <ChevronLeft size={15} aria-hidden="true" />
                    </button>
                    <span className="agr-page-current">Page {table.page} of {table.lastPage}</span>
                    <button
                        type="button"
                        className="agr-page-btn"
                        disabled={loading || table.page >= table.lastPage}
                        aria-label="Next page"
                        onClick={() => onChange({ page: table.page + 1 })}
                    >
                        <ChevronRight size={15} aria-hidden="true" />
                    </button>
                </div>
            </div>
        </section>
    );
}
