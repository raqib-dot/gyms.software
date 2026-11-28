import React, { useEffect, useMemo, useState } from 'react';
import { ChevronLeft, ChevronRight, KeyRound, Loader2, RotateCcw, Search } from 'lucide-react';
import { timeAgo } from '../lib/format';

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

const partnerTokenBadge = (row) => {
    switch (row.partnerToken?.status) {
        case 'active':
            return { className: 'is-green', label: 'Active' };
        case 'inactive':
        case 'error':
            return { className: 'is-rose', label: row.partnerToken.label || 'Inactive' };
        case 'unknown':
            return { className: 'is-amber', label: 'Unknown' };
        default:
            return { className: 'is-slate', label: row.partnerToken?.label || 'Not checked' };
    }
};

export default function ConnectionsTable({ rows, nowMs, loading, refreshingTokens, onRetry, onRefreshTokens, onDisconnect }) {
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

            return [row.gymName, row.gymSlug, row.ownerName, row.ownerEmail, row.accountId, row.organisationId, row.creditorId, row.nodeName]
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
        <section className="gcp-card" id="gym-gocardless-connections">
            <div className="gcp-panel gcp-card-head gcp-table-head">
                <div>
                    <h2>Gym Connections</h2>
                    <p className="gcp-subtle">Overview of all gyms connected via GoCardless. Partner token status is only refreshed on request to avoid unnecessary API calls.</p>
                </div>
                <div className="gcp-table-tools">
                    <div className="gcp-search">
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
                        className="gcp-select"
                        value={statusFilter}
                        onChange={(event) => setStatusFilter(event.target.value)}
                        aria-label="Filter by status"
                    >
                        {STATUS_FILTERS.map((option) => (
                            <option key={option.value} value={option.value}>{option.label}</option>
                        ))}
                    </select>
                    <button type="button" className="gcp-btn" onClick={onRefreshTokens} disabled={loading || refreshingTokens}>
                        {refreshingTokens
                            ? <Loader2 size={14} className="gcp-spin" aria-hidden="true" />
                            : <KeyRound size={14} aria-hidden="true" />}
                        Refresh token status
                    </button>
                    <button type="button" className="gcp-btn" onClick={onRetry} disabled={loading}>
                        {loading
                            ? <Loader2 size={14} className="gcp-spin" aria-hidden="true" />
                            : <RotateCcw size={14} aria-hidden="true" />}
                        Refresh
                    </button>
                </div>
            </div>

            <div className="gcp-table-wrap">
                <table className="gcp-table">
                    <thead>
                        <tr>
                            <th>Gym</th>
                            <th>Hosting Node</th>
                            <th>Owner</th>
                            <th>Connection</th>
                            <th>Partner Token</th>
                            <th>Identifiers</th>
                            <th>Issues</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        {pageRows.length === 0 ? (
                            <tr>
                                <td colSpan={8} className="gcp-table-empty">
                                    {rows.length === 0
                                        ? 'No gyms have GoCardless connection data yet.'
                                        : 'No connections match the current search or filter.'}
                                </td>
                            </tr>
                        ) : pageRows.map((row) => {
                            const connBadge = connectionBadge(row);
                            const tokenBadge = partnerTokenBadge(row);

                            return (
                                <tr key={`${row.gymUuid}-${row.sourceNodeUuid}`}>
                                    <td>
                                        {row.gymUrl
                                            ? <a className="gcp-table-link" href={row.gymUrl}>{row.gymName}</a>
                                            : <span className="gcp-table-strong">{row.gymName}</span>}
                                        {row.gymSlug ? <p className="gcp-table-sub">{row.gymSlug}</p> : null}
                                    </td>
                                    <td>
                                        <span className="gcp-table-strong">{row.nodeName}</span>
                                        {row.nodeUrl ? <p className="gcp-table-sub">{row.nodeUrl.replace(/^https?:\/\//, '')}</p> : null}
                                    </td>
                                    <td>
                                        {row.ownerName
                                            ? (
                                                <>
                                                    <span className="gcp-table-strong">{row.ownerName}</span>
                                                    <p className="gcp-table-sub">{row.ownerEmail}</p>
                                                </>
                                            )
                                            : <span className="gcp-muted">No gym owner user</span>}
                                    </td>
                                    <td>
                                        <span className={`gcp-pill ${connBadge.className}`}>{connBadge.label}</span>
                                        <p className="gcp-table-sub">
                                            {row.environment ? `${row.environment.toUpperCase()} · ` : ''}
                                            {row.lastVerifiedAt
                                                ? `verified ${timeAgo(row.lastVerifiedAt, nowMs)}`
                                                : 'never verified'}
                                        </p>
                                    </td>
                                    <td>
                                        <span className={`gcp-pill ${tokenBadge.className}`} title={row.partnerToken?.details || undefined}>
                                            {tokenBadge.label}
                                        </span>
                                        {row.partnerToken?.organisationId
                                            ? <p className="gcp-table-sub gcp-mono">{row.partnerToken.organisationId}</p>
                                            : null}
                                    </td>
                                    <td>
                                        <div className="gcp-table-sub" style={{ marginTop: 0 }}>
                                            {row.organisationId ? <p className="gcp-table-sub gcp-mono">Org: {row.organisationId}</p> : null}
                                            {row.creditorId ? <p className="gcp-table-sub gcp-mono">Creditor: {row.creditorId}</p> : null}
                                            {row.accountId ? <p className="gcp-table-sub gcp-mono">Account: {row.accountId}</p> : null}
                                            {!row.organisationId && !row.creditorId && !row.accountId
                                                ? <span className="gcp-muted">—</span>
                                                : null}
                                        </div>
                                    </td>
                                    <td>
                                        {row.issues.length
                                            ? (
                                                <div className="gcp-issues" title={row.issues.join('\n')}>
                                                    <span className="gcp-pill is-amber">{row.issues[0]}</span>
                                                    {row.issues.length > 1 ? <span className="gcp-table-sub">+{row.issues.length - 1} more</span> : null}
                                                </div>
                                            )
                                            : <span className="gcp-muted">—</span>}
                                    </td>
                                    <td>
                                        <div className="gcp-row-actions">
                                            {row.gymUrl ? <a href={row.gymUrl} className="gcp-action">View</a> : null}
                                            {row.canDisconnect ? (
                                                <button type="button" className="gcp-action is-danger" onClick={() => onDisconnect(row)}>
                                                    Disconnect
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

            <div className="gcp-panel gcp-table-foot">
                <p className="gcp-subtle">
                    {filtered.length === 0
                        ? 'Showing 0 results'
                        : `Showing ${showingFrom} to ${showingTo} of ${filtered.length} result${filtered.length === 1 ? '' : 's'}`}
                </p>
                <div className="gcp-pager">
                    <label className="gcp-subtle" htmlFor="gcp-rows-per-page">Rows per page</label>
                    <select
                        id="gcp-rows-per-page"
                        className="gcp-select"
                        value={pageSize}
                        onChange={(event) => setPageSize(Number(event.target.value))}
                    >
                        {PAGE_SIZES.map((size) => <option key={size} value={size}>{size}</option>)}
                    </select>
                    <button
                        type="button"
                        className="gcp-pager-btn"
                        aria-label="Previous page"
                        disabled={currentPage <= 1}
                        onClick={() => setPage(currentPage - 1)}
                    >
                        <ChevronLeft size={14} aria-hidden="true" />
                    </button>
                    <span className="gcp-pager-page">{currentPage}</span>
                    <button
                        type="button"
                        className="gcp-pager-btn"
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
