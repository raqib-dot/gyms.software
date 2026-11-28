import React, { useEffect, useMemo, useState } from 'react';
import { ChevronLeft, ChevronRight, Loader2, RotateCcw, Search, Unplug } from 'lucide-react';
import { formatDate, timeAgo } from '../lib/format';

const STATUS_FILTERS = [
    { value: '', label: 'All statuses' },
    { value: 'healthy', label: 'Healthy' },
    { value: 'attention', label: 'Needs attention' },
    { value: 'disconnected', label: 'Disconnected' },
];

const PAGE_SIZES = [10, 25, 50];

const connectionBadge = (row) => {
    if (row.connectionStatus === 'connected') {
        return row.status === 'healthy'
            ? { className: 'is-green', label: 'Connected' }
            : { className: 'is-amber', label: 'Needs Attention' };
    }
    if (row.connectionStatus === 'disconnected') {
        return { className: 'is-slate', label: 'Disconnected' };
    }
    return { className: 'is-amber', label: row.connectionStatus || 'Unknown' };
};

const verificationBadge = (row) => {
    switch (row.verification?.status) {
        case 'connected':
            return { className: 'is-green', label: 'Verified' };
        case 'action_required':
            return { className: 'is-amber', label: row.verification?.badgeLabel || 'Pending' };
        case 'not_connected':
            return { className: 'is-slate', label: 'Not connected' };
        default:
            return { className: 'is-slate', label: row.verification?.badgeLabel || 'Unknown' };
    }
};

const YesNoPill = ({ value }) => {
    if (value === null || value === undefined) {
        return <span className="spc-muted">—</span>;
    }
    return (
        <span className={`spc-pill ${value ? 'is-green' : 'is-rose'}`}>{value ? 'Yes' : 'No'}</span>
    );
};

export default function ConnectionsTable({ rows, nowMs, loading, onRetry, onDisconnect, onResetStale, resettingStale, onSendReconnectEmail }) {
    const [query, setQuery] = useState('');
    const [statusFilter, setStatusFilter] = useState('');
    const [pageSize, setPageSize] = useState(10);
    const [page, setPage] = useState(1);

    const filtered = useMemo(() => {
        const needle = query.trim().toLowerCase();

        return rows.filter((row) => {
            if (statusFilter === 'healthy' && row.status !== 'healthy') {
                return false;
            }
            if (statusFilter === 'attention' && (row.status !== 'attention' || row.connectionStatus === 'disconnected')) {
                return false;
            }
            if (statusFilter === 'disconnected' && row.connectionStatus !== 'disconnected') {
                return false;
            }
            if (needle === '') {
                return true;
            }

            return [row.gymName, row.gymSlug, row.ownerName, row.ownerEmail, row.accountId, row.nodeName]
                .some((value) => (value ?? '').toLowerCase().includes(needle));
        });
    }, [rows, query, statusFilter]);

    const totalPages = Math.max(1, Math.ceil(filtered.length / pageSize));
    const currentPage = Math.min(page, totalPages);

    useEffect(() => {
        setPage(1);
    }, [query, statusFilter, pageSize]);

    const pageRows = filtered.slice((currentPage - 1) * pageSize, currentPage * pageSize);
    const showingFrom = filtered.length === 0 ? 0 : (currentPage - 1) * pageSize + 1;
    const showingTo = Math.min(filtered.length, currentPage * pageSize);

    return (
        <section className="spc-card" id="gym-stripe-connections">
            <div className="spc-panel spc-card-head spc-table-head">
                <div>
                    <h2>Gym Stripe Connections</h2>
                    <p className="spc-subtle">Connected gym accounts and their Stripe integration status.</p>
                </div>
                <div className="spc-table-tools">
                    <div className="spc-search">
                        <Search size={14} aria-hidden="true" />
                        <input
                            type="search"
                            placeholder="Search connections..."
                            value={query}
                            onChange={(event) => setQuery(event.target.value)}
                            aria-label="Search connections"
                        />
                    </div>
                    <select
                        className="spc-select"
                        value={statusFilter}
                        onChange={(event) => setStatusFilter(event.target.value)}
                        aria-label="Filter by status"
                    >
                        {STATUS_FILTERS.map((option) => (
                            <option key={option.value} value={option.value}>{option.label}</option>
                        ))}
                    </select>
                    {onResetStale ? (
                        <button
                            type="button"
                            className="spc-btn"
                            onClick={onResetStale}
                            disabled={resettingStale}
                            title="Check every connected gym against the current Stripe keys and disconnect the ones the keys can no longer reach."
                        >
                            {resettingStale
                                ? <Loader2 size={14} className="spc-spin" aria-hidden="true" />
                                : <Unplug size={14} aria-hidden="true" />}
                            Reset stale
                        </button>
                    ) : null}
                    <button type="button" className="spc-btn" onClick={onRetry} disabled={loading}>
                        {loading
                            ? <Loader2 size={14} className="spc-spin" aria-hidden="true" />
                            : <RotateCcw size={14} aria-hidden="true" />}
                        Refresh
                    </button>
                </div>
            </div>

            <div className="spc-table-wrap">
                <table className="spc-table">
                    <thead>
                        <tr>
                            <th>Gym</th>
                            <th>Hosting Node</th>
                            <th>Owner</th>
                            <th>Connection Status</th>
                            <th>Verification</th>
                            <th>Charges Enabled</th>
                            <th>Payouts Enabled</th>
                            <th>Last Sync</th>
                            <th>Issues</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        {pageRows.length === 0 ? (
                            <tr>
                                <td colSpan={10} className="spc-table-empty">
                                    {rows.length === 0
                                        ? 'No gyms have Stripe connection data yet.'
                                        : 'No connections match the current search or filter.'}
                                </td>
                            </tr>
                        ) : pageRows.map((row) => {
                            const connBadge = connectionBadge(row);
                            const verifBadge = verificationBadge(row);

                            return (
                                <tr key={`${row.gymUuid}-${row.sourceNodeUuid}`}>
                                    <td>
                                        {row.gymUrl
                                            ? <a className="spc-table-link" href={row.gymUrl}>{row.gymName}</a>
                                            : <span className="spc-table-strong">{row.gymName}</span>}
                                        {row.gymSlug ? <p className="spc-table-sub">{row.gymSlug}</p> : null}
                                    </td>
                                    <td>
                                        <span className="spc-table-strong">{row.nodeName}</span>
                                        {row.nodeUrl ? <p className="spc-table-sub">{row.nodeUrl.replace(/^https?:\/\//, '')}</p> : null}
                                    </td>
                                    <td>
                                        {row.ownerName
                                            ? (
                                                <>
                                                    <span className="spc-table-strong">{row.ownerName}</span>
                                                    <p className="spc-table-sub">{row.ownerEmail}</p>
                                                </>
                                            )
                                            : <span className="spc-muted">No gym owner user</span>}
                                    </td>
                                    <td>
                                        <span className={`spc-pill ${connBadge.className}`}>{connBadge.label}</span>
                                        {row.accountId ? <p className="spc-table-sub spc-mono">{row.accountId}</p> : null}
                                    </td>
                                    <td>
                                        <span className={`spc-pill ${verifBadge.className}`}>{verifBadge.label}</span>
                                        {row.lastVerifiedAt ? <p className="spc-table-sub">{formatDate(row.lastVerifiedAt)}</p> : null}
                                    </td>
                                    <td><YesNoPill value={row.chargesEnabled} /></td>
                                    <td><YesNoPill value={row.payoutsEnabled} /></td>
                                    <td>
                                        {row.lastSyncAt
                                            ? (
                                                <>
                                                    <span className="spc-table-strong">{timeAgo(row.lastSyncAt, nowMs)}</span>
                                                    <p className="spc-table-sub">{formatDate(row.lastSyncAt)}</p>
                                                </>
                                            )
                                            : <span className="spc-muted">Never</span>}
                                    </td>
                                    <td>
                                        {row.issues.length
                                            ? (
                                                <div className="spc-issues" title={row.issues.join('\n')}>
                                                    <span className="spc-pill is-amber">{row.issues[0]}</span>
                                                    {row.issues.length > 1 ? <span className="spc-table-sub">+{row.issues.length - 1} more</span> : null}
                                                </div>
                                            )
                                            : <span className="spc-muted">—</span>}
                                    </td>
                                    <td>
                                        <div className="spc-row-actions">
                                            {row.gymUrl ? <a href={row.gymUrl} className="spc-action">View</a> : null}
                                            {row.status === 'attention' && row.connectionStatus === 'connected' ? (
                                                <button type="button" className="spc-action" onClick={onRetry} disabled={loading}>
                                                    Retry
                                                </button>
                                            ) : null}
                                            {row.canDisconnect ? (
                                                <button type="button" className="spc-action is-danger" onClick={() => onDisconnect(row)}>
                                                    Disconnect
                                                </button>
                                            ) : null}
                                            {onSendReconnectEmail && row.gymUuid && row.connectionStatus !== 'connected' ? (
                                                <button
                                                    type="button"
                                                    className="spc-action"
                                                    onClick={() => onSendReconnectEmail(row)}
                                                    title="Email the gym owner a link to reconnect Stripe."
                                                >
                                                    Email reconnect
                                                </button>
                                            ) : null}
                                        </div>
                                    </td>
                                </tr>
                            );
                        })}
                    </tbody>
                </table>
            </div>

            <div className="spc-panel spc-table-foot">
                <p className="spc-subtle">
                    {filtered.length === 0
                        ? 'Showing 0 results'
                        : `Showing ${showingFrom} to ${showingTo} of ${filtered.length} result${filtered.length === 1 ? '' : 's'}`}
                </p>
                <div className="spc-pager">
                    <label className="spc-subtle" htmlFor="spc-rows-per-page">Rows per page</label>
                    <select
                        id="spc-rows-per-page"
                        className="spc-select"
                        value={pageSize}
                        onChange={(event) => setPageSize(Number(event.target.value))}
                    >
                        {PAGE_SIZES.map((size) => <option key={size} value={size}>{size}</option>)}
                    </select>
                    <button
                        type="button"
                        className="spc-pager-btn"
                        aria-label="Previous page"
                        disabled={currentPage <= 1}
                        onClick={() => setPage(currentPage - 1)}
                    >
                        <ChevronLeft size={14} aria-hidden="true" />
                    </button>
                    <span className="spc-pager-page">{currentPage}</span>
                    <button
                        type="button"
                        className="spc-pager-btn"
                        aria-label="Next page"
                        disabled={currentPage >= totalPages}
                        onClick={() => setPage(currentPage + 1)}
                    >
                        <ChevronRight size={14} aria-hidden="true" />
                    </button>
                </div>
            </div>
        </section>
    );
}
