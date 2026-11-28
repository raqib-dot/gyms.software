import React, { useEffect, useRef, useState } from 'react';
import { CheckCircle2, ChevronLeft, ChevronRight, Loader2, MoreVertical, Play } from 'lucide-react';
import { formatBytes, formatDateTime, formatDuration, formatNumber, secondsFromNow } from '../lib/format';

const QUEUE_TONES = ['blue', 'violet', 'green', 'amber', 'slate'];

const queueTone = (queue) => {
    let hash = 0;
    for (let index = 0; index < queue.length; index++) {
        hash = (hash * 31 + queue.charCodeAt(index)) % 997;
    }

    return QUEUE_TONES[hash % QUEUE_TONES.length];
};

const STATE_META = {
    pending: { label: 'Pending', tone: 'slate' },
    in_progress: { label: 'In Progress', tone: 'blue' },
    scheduled: { label: 'Scheduled', tone: 'amber' },
};

const stateMeta = (job) => {
    if (job.state === 'scheduled' && job.isRetry) {
        return { label: 'Retrying', tone: 'amber' };
    }

    return STATE_META[job.state] ?? STATE_META.pending;
};

const JobTiming = ({ job }) => {
    if (job.state === 'in_progress') {
        const startedAgo = secondsFromNow(job.reservedAt);

        return (
            <>
                <p className="amq-table-strong">
                    {startedAgo === null ? 'Started' : `Started ${formatDuration(Math.abs(startedAgo))} ago`}
                </p>
                <p className="amq-table-sub">{`Attempt ${job.attempts + 1} of ${job.maxTries}`}</p>
            </>
        );
    }

    const availableIn = secondsFromNow(job.availableAt);
    if (availableIn !== null && availableIn > 0) {
        return (
            <>
                <p className="amq-table-strong">{`Available in ${formatDuration(availableIn)}`}</p>
                <p className="amq-table-sub">{job.isRetry ? `Retry #${job.attempts + 1}` : 'Scheduled for later'}</p>
            </>
        );
    }

    return (
        <>
            <p className="amq-table-strong">Available now</p>
            <p className="amq-table-sub">{job.isRetry ? `Retry #${job.attempts + 1}` : 'Waiting for a worker'}</p>
        </>
    );
};

const RowMenu = ({ job, onJobAction, onViewPayload }) => {
    const [open, setOpen] = useState(false);
    const menuRef = useRef(null);

    useEffect(() => {
        if (!open) {
            return undefined;
        }

        const onDocClick = (event) => {
            if (!menuRef.current?.contains(event.target)) {
                setOpen(false);
            }
        };
        document.addEventListener('mousedown', onDocClick);

        return () => document.removeEventListener('mousedown', onDocClick);
    }, [open]);

    const inProgress = job.state === 'in_progress';

    return (
        <div className="amq-row-actions" ref={menuRef}>
            {inProgress ? (
                <span className="amq-icon-btn is-static" title="A worker is processing this job">
                    <Loader2 size={13} className="amq-spin" aria-hidden="true" />
                </span>
            ) : (
                <button
                    type="button"
                    className="amq-icon-btn"
                    title="Make available to the next worker pass"
                    onClick={() => onJobAction(job, 'release')}
                >
                    <Play size={13} aria-hidden="true" />
                </button>
            )}

            <button
                type="button"
                className="amq-icon-btn"
                aria-label={`Actions for job #${job.id}`}
                aria-expanded={open}
                onClick={() => setOpen((value) => !value)}
            >
                <MoreVertical size={13} aria-hidden="true" />
            </button>

            {open ? (
                <div className="amq-menu is-row" role="menu">
                    <button
                        type="button"
                        role="menuitem"
                        onClick={() => {
                            setOpen(false);
                            onViewPayload(job.id);
                        }}
                    >
                        View payload
                    </button>
                    {!inProgress ? (
                        <>
                            <button
                                type="button"
                                role="menuitem"
                                onClick={() => {
                                    setOpen(false);
                                    onJobAction(job, 'release');
                                }}
                            >
                                Release now
                            </button>
                            <button
                                type="button"
                                role="menuitem"
                                className="is-danger"
                                onClick={() => {
                                    setOpen(false);
                                    onJobAction(job, 'delete');
                                }}
                            >
                                Delete job
                            </button>
                        </>
                    ) : null}
                </div>
            ) : null}
        </div>
    );
};

const pageList = (page, lastPage) => {
    if (lastPage <= 7) {
        return Array.from({ length: lastPage }, (_, index) => index + 1);
    }

    const pages = new Set([1, 2, page - 1, page, page + 1, lastPage - 1, lastPage]);
    const sorted = [...pages].filter((value) => value >= 1 && value <= lastPage).sort((a, b) => a - b);
    const result = [];
    let previous = 0;
    sorted.forEach((value) => {
        if (previous && value - previous > 1) {
            result.push('…');
        }
        result.push(value);
        previous = value;
    });

    return result;
};

export default function JobsTable({ jobs, pagination, onPage, onJobAction }) {
    const [expandedId, setExpandedId] = useState(null);

    const togglePayload = (jobId) => {
        setExpandedId((current) => (current === jobId ? null : jobId));
    };

    return (
        <section className="amq-card amq-jobs">
            <div className="amq-jobs-head">
                <div>
                    <h2>
                        Queued Mail Jobs
                        <span className="amq-pill is-blue">{`${formatNumber(pagination.total)} ${pagination.total === 1 ? 'job' : 'jobs'}`}</span>
                    </h2>
                    <p className="amq-subtle">These rows are still waiting in the queue or are currently reserved by a worker.</p>
                </div>
            </div>

            <div className="amq-table-wrap">
                <table className="amq-table">
                    <thead>
                        <tr>
                            <th>Job</th>
                            <th>Queue</th>
                            <th>State</th>
                            <th>Attempts</th>
                            <th>Timing</th>
                            <th>Payload</th>
                            <th>Created</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        {jobs.length === 0 ? (
                            <tr>
                                <td colSpan={8} className="amq-table-empty">
                                    <CheckCircle2 size={26} aria-hidden="true" />
                                    <p className="amq-table-strong">Queue is clear</p>
                                    <p className="amq-table-sub">No queued database-backed mail jobs were found.</p>
                                </td>
                            </tr>
                        ) : jobs.map((job) => {
                            const state = stateMeta(job);

                            return (
                                <React.Fragment key={job.id}>
                                    <tr>
                                        <td>
                                            <p className="amq-table-sub">{`#${job.id}`}</p>
                                            <p className="amq-table-strong" title={job.fullName}>{job.name}</p>
                                        </td>
                                        <td><span className={`amq-pill is-${queueTone(job.queue)}`}>{job.queue}</span></td>
                                        <td><span className={`amq-pill is-${state.tone}`}>{state.label}</span></td>
                                        <td className="amq-attempts">{`${job.attempts} / ${job.maxTries}`}</td>
                                        <td><JobTiming job={job} /></td>
                                        <td>
                                            <span className="amq-payload-meta">
                                                {job.payloadKind}
                                                <span className="amq-payload-sep">·</span>
                                                {formatBytes(job.payloadBytes)}
                                            </span>
                                        </td>
                                        <td className="amq-created">{formatDateTime(job.createdAt) ?? '—'}</td>
                                        <td>
                                            <RowMenu job={job} onJobAction={onJobAction} onViewPayload={togglePayload} />
                                        </td>
                                    </tr>
                                    {expandedId === job.id ? (
                                        <tr className="amq-payload-row">
                                            <td colSpan={8}>
                                                <p className="amq-table-sub">{job.fullName}</p>
                                                <code className="amq-mono">{job.payloadExcerpt}</code>
                                            </td>
                                        </tr>
                                    ) : null}
                                </React.Fragment>
                            );
                        })}
                    </tbody>
                </table>
            </div>

            <div className="amq-table-foot">
                <span className="amq-muted">
                    {pagination.total > 0
                        ? `Showing ${formatNumber(pagination.from)} to ${formatNumber(pagination.to)} of ${formatNumber(pagination.total)} results`
                        : 'No results'}
                </span>

                {pagination.lastPage > 1 ? (
                    <div className="amq-pager">
                        <button
                            type="button"
                            className="amq-pager-btn"
                            aria-label="Previous page"
                            disabled={pagination.page <= 1}
                            onClick={() => onPage(pagination.page - 1)}
                        >
                            <ChevronLeft size={14} aria-hidden="true" />
                        </button>

                        {pageList(pagination.page, pagination.lastPage).map((entry, index) => (
                            entry === '…'
                                ? <span key={`ellipsis-${index}`} className="amq-pager-ellipsis">…</span>
                                : (
                                    <button
                                        key={entry}
                                        type="button"
                                        className={`amq-pager-btn${entry === pagination.page ? ' is-active' : ''}`}
                                        onClick={() => onPage(entry)}
                                    >
                                        {entry}
                                    </button>
                                )
                        ))}

                        <button
                            type="button"
                            className="amq-pager-btn"
                            aria-label="Next page"
                            disabled={pagination.page >= pagination.lastPage}
                            onClick={() => onPage(pagination.page + 1)}
                        >
                            <ChevronRight size={14} aria-hidden="true" />
                        </button>
                    </div>
                ) : null}
            </div>
        </section>
    );
}
