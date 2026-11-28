import React, { useEffect, useRef, useState } from 'react';
import { formatNumber, timeAgo } from '../../admin-server-nodes/formatters';

const STATUS_LABELS = {
    pending: 'Pending',
    retrying: 'Retrying',
    failed: 'Failed',
    delivered: 'Delivered',
};

export const humanizeEvent = (eventType) => {
    if (!eventType) {
        return '—';
    }
    return String(eventType)
        .replace(/[_.-]+/g, ' ')
        .replace(/\b\w/g, (letter) => letter.toUpperCase());
};

export const directionLabel = (direction) => (
    direction === 'admin_to_client' ? 'Admin → Client' : 'Client → Admin'
);

export function CopyButton({ value, label }) {
    const [copied, setCopied] = useState(false);
    const timerRef = useRef(null);

    useEffect(() => () => clearTimeout(timerRef.current), []);

    const copy = async () => {
        try {
            await navigator.clipboard.writeText(value);
            setCopied(true);
            clearTimeout(timerRef.current);
            timerRef.current = setTimeout(() => setCopied(false), 1500);
        } catch (error) {
            console.error('Copy failed.', error);
        }
    };

    return (
        <button type="button" className={`csq-copy${copied ? ' is-copied' : ''}`} onClick={copy} title={copied ? 'Copied' : label}>
            {copied ? (
                <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.5" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
                    <polyline points="20 6 9 17 4 12" />
                </svg>
            ) : (
                <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
                    <rect x="9" y="9" width="11" height="11" rx="2" />
                    <path d="M5 15V5a2 2 0 0 1 2-2h10" />
                </svg>
            )}
        </button>
    );
}

function RowMenu({ job, onRetry, onDetails }) {
    const [open, setOpen] = useState(false);
    const menuRef = useRef(null);

    useEffect(() => {
        if (!open) {
            return undefined;
        }
        const close = (event) => {
            if (!menuRef.current?.contains(event.target)) {
                setOpen(false);
            }
        };
        document.addEventListener('mousedown', close);
        return () => document.removeEventListener('mousedown', close);
    }, [open]);

    return (
        <div className="csq-rowmenu" ref={menuRef}>
            <button type="button" className="csq-rowmenu-btn" aria-label={`Actions for job ${job.id}`} onClick={() => setOpen((value) => !value)}>
                <svg width="15" height="15" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                    <circle cx="12" cy="5" r="1.7" />
                    <circle cx="12" cy="12" r="1.7" />
                    <circle cx="12" cy="19" r="1.7" />
                </svg>
            </button>
            {open ? (
                <div className="csq-rowmenu-list" role="menu">
                    <button type="button" role="menuitem" onClick={() => { setOpen(false); onDetails(job); }}>
                        View details
                    </button>
                    {job.canRetry ? (
                        <button type="button" role="menuitem" onClick={() => { setOpen(false); onRetry(job); }}>
                            Retry now
                        </button>
                    ) : null}
                </div>
            ) : null}
        </div>
    );
}

function Pagination({ pagination, onPage }) {
    const { page, lastPage, from, to, total } = pagination;
    if (total === 0) {
        return null;
    }

    const pages = [];
    const start = Math.max(1, Math.min(page - 1, lastPage - 2));
    for (let i = start; i <= Math.min(lastPage, start + 2); i++) {
        pages.push(i);
    }

    return (
        <div className="csq-table-footer">
            <p>Showing {formatNumber(from)} to {formatNumber(to)} of {formatNumber(total)} results</p>
            <nav className="csq-pager" aria-label="Sync jobs pages">
                <button type="button" disabled={page <= 1} onClick={() => onPage(page - 1)} aria-label="Previous page">‹</button>
                {pages.map((pageNumber) => (
                    <button
                        key={pageNumber}
                        type="button"
                        className={pageNumber === page ? 'is-active' : undefined}
                        onClick={() => onPage(pageNumber)}
                    >
                        {pageNumber}
                    </button>
                ))}
                <button type="button" disabled={page >= lastPage} onClick={() => onPage(page + 1)} aria-label="Next page">›</button>
            </nav>
        </div>
    );
}

export default function JobsTable({ jobs, pagination, nowMs, hasActiveFilters, onPage, onRetry, onDetails }) {
    return (
        <section className="csq-card">
            <header className="csq-table-head">
                <h2>Sync Jobs</h2>
                <span className="csq-count-pill">{formatNumber(pagination?.total ?? 0)}</span>
            </header>

            <div className="csq-table-scroll">
                <table className="csq-table">
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>Event</th>
                            <th>Direction</th>
                            <th>Status</th>
                            <th>Attempts</th>
                            <th>Idempotency Key</th>
                            <th>Endpoint</th>
                            <th>Last Error</th>
                            <th>Updated</th>
                            <th aria-label="Actions" />
                        </tr>
                    </thead>
                    <tbody>
                        {(jobs ?? []).map((job) => (
                            <tr key={job.id}>
                                <td className="csq-mono">#{job.id}</td>
                                <td>
                                    <p className="csq-event">{humanizeEvent(job.eventType)}</p>
                                    {job.subtitle ? <p className="csq-subtle">{job.subtitle}</p> : null}
                                </td>
                                <td>
                                    <span className={`csq-dir is-${job.direction === 'admin_to_client' ? 'out' : 'in'}`}>
                                        {directionLabel(job.direction)}
                                    </span>
                                </td>
                                <td>
                                    <span className={`csq-status is-${job.status}`}>
                                        <span className="csq-status-dot" aria-hidden="true" />
                                        {STATUS_LABELS[job.status] ?? job.status}
                                    </span>
                                </td>
                                <td className="csq-mono">{job.attempts} / {job.maxAttempts}</td>
                                <td>
                                    {job.idempotencyKey ? (
                                        <span className="csq-key">
                                            <span className="csq-mono" title={job.idempotencyKey}>
                                                {job.idempotencyKey.length > 26 ? `${job.idempotencyKey.slice(0, 26)}…` : job.idempotencyKey}
                                            </span>
                                            <CopyButton value={job.idempotencyKey} label="Copy idempotency key" />
                                        </span>
                                    ) : <span className="csq-subtle">—</span>}
                                </td>
                                <td>
                                    <p className="csq-event">{job.nodeName ?? job.endpoint}</p>
                                    <p className="csq-subtle">{job.nodeUrl ?? job.endpoint}</p>
                                </td>
                                <td>
                                    {job.lastError ? (
                                        <span className="csq-error" title={job.lastError}>
                                            {job.lastError.length > 60 ? `${job.lastError.slice(0, 60)}…` : job.lastError}
                                        </span>
                                    ) : <span className="csq-subtle">—</span>}
                                </td>
                                <td className="csq-subtle csq-nowrap">{timeAgo(job.updatedAt, nowMs) ?? '—'}</td>
                                <td>
                                    <RowMenu job={job} onRetry={onRetry} onDetails={onDetails} />
                                </td>
                            </tr>
                        ))}
                        {(jobs ?? []).length === 0 ? (
                            <tr>
                                <td colSpan={10}>
                                    <div className="csq-table-empty">
                                        <h3>No sync jobs found</h3>
                                        <p>
                                            {hasActiveFilters
                                                ? 'No jobs match the selected filters.'
                                                : 'Cross-node deliveries will appear here as they are queued.'}
                                        </p>
                                    </div>
                                </td>
                            </tr>
                        ) : null}
                    </tbody>
                </table>
            </div>

            {pagination ? <Pagination pagination={pagination} onPage={onPage} /> : null}
        </section>
    );
}
