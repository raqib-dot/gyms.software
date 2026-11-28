import React, { useEffect, useState } from 'react';
import { RefreshCcw, Trash2, X } from 'lucide-react';
import { Badge, Spinner } from '../ui.jsx';
import { relativeTime } from '../security/securityPrimitives.jsx';
import { formatDateTime } from './advancedShared.jsx';

function Drawer({ title, subtitle, onClose, children, labelId }) {
    useEffect(() => {
        const onKeyDown = (event) => {
            if (event.key === 'Escape') {
                onClose();
            }
        };

        document.addEventListener('keydown', onKeyDown);
        return () => document.removeEventListener('keydown', onKeyDown);
    }, [onClose]);

    return (
        <div
            className="sys-int-drawer-backdrop"
            role="presentation"
            onMouseDown={(event) => {
                if (event.target === event.currentTarget) {
                    onClose();
                }
            }}
        >
            <aside className="sys-int-drawer" role="dialog" aria-modal="true" aria-labelledby={labelId}>
                <header className="sys-int-drawer-head">
                    <div className="sys-int-drawer-title">
                        <div>
                            <h2 id={labelId}>{title}</h2>
                            {subtitle ? <p>{subtitle}</p> : null}
                        </div>
                    </div>
                    <button type="button" className="sys-int-iconbtn" aria-label="Close drawer" onClick={onClose}>
                        <X size={16} aria-hidden="true" />
                    </button>
                </header>
                <div className="sys-int-drawer-body">{children}</div>
            </aside>
        </div>
    );
}

export function FailedJobsDrawer({ open, data, loading, pending, onClose, onRetry, onRetryAll, onDelete, onPurge }) {
    if (!open) {
        return null;
    }

    const jobs = data?.jobs || [];

    return (
        <Drawer
            title="Failed Jobs"
            subtitle={`${data?.total ?? 0} unresolved failed job(s). Payloads are redacted — only the job name is shown.`}
            onClose={onClose}
            labelId="sys-adv-failed-drawer-title"
        >
            {loading ? (
                <p className="sys-adv-note"><Spinner size={14} /> Loading failed jobs…</p>
            ) : jobs.length === 0 ? (
                <p className="sys-adv-note">No failed jobs. Everything on the queue completed.</p>
            ) : (
                <>
                    <div className="sys-adv-drawer-actions">
                        <button
                            type="button"
                            className="sys-button sys-sec-small-button"
                            onClick={onRetryAll}
                            disabled={pending.retryAll}
                        >
                            {pending.retryAll ? <Spinner size={13} /> : <RefreshCcw size={13} aria-hidden="true" />}
                            Retry All
                        </button>
                        <button type="button" className="sys-button-danger sys-sec-small-button" onClick={onPurge}>
                            <Trash2 size={13} aria-hidden="true" />
                            Purge All…
                        </button>
                    </div>
                    <ul className="sys-adv-failed-list">
                        {jobs.map((job) => (
                            <li key={job.uuid}>
                                <div className="sys-adv-failed-head">
                                    <strong>{job.name}</strong>
                                    <Badge tone="neutral">{job.queue}</Badge>
                                </div>
                                <p className="sys-adv-failed-error">{job.error}</p>
                                <div className="sys-adv-failed-meta">
                                    <time title={job.failedAt ? formatDateTime(job.failedAt) : ''}>
                                        {job.failedAt ? relativeTime(job.failedAt) : '—'}
                                    </time>
                                    <span className="sys-adv-failed-buttons">
                                        <button
                                            type="button"
                                            className="sys-button sys-sec-small-button"
                                            onClick={() => onRetry(job.uuid)}
                                            disabled={pending[`retry:${job.uuid}`]}
                                        >
                                            {pending[`retry:${job.uuid}`] ? <Spinner size={12} /> : null}
                                            Retry
                                        </button>
                                        <button
                                            type="button"
                                            className="sys-button-danger sys-sec-small-button"
                                            onClick={() => onDelete(job.uuid)}
                                            disabled={pending[`delete:${job.uuid}`]}
                                        >
                                            {pending[`delete:${job.uuid}`] ? <Spinner size={12} /> : null}
                                            Delete
                                        </button>
                                    </span>
                                </div>
                            </li>
                        ))}
                    </ul>
                </>
            )}
        </Drawer>
    );
}

export function BackupsDrawer({ open, backups, loading, pending, onClose, onDelete }) {
    if (!open) {
        return null;
    }

    return (
        <Drawer
            title="Backups"
            subtitle="Platform registry backups on local server storage. Restores run from the server console (cluster:restore-registry)."
            onClose={onClose}
            labelId="sys-adv-backups-drawer-title"
        >
            {loading ? (
                <p className="sys-adv-note"><Spinner size={14} /> Loading backups…</p>
            ) : (backups || []).length === 0 ? (
                <p className="sys-adv-note">No backup records found. Run a backup to create the first one.</p>
            ) : (
                <ul className="sys-adv-backup-list">
                    {backups.map((backup) => (
                        <li key={backup.file}>
                            <div>
                                <strong>{formatDateTime(backup.createdAt)}</strong>
                                <p>
                                    <code>{backup.file}</code>
                                </p>
                            </div>
                            <span className="sys-adv-backup-meta">
                                <Badge tone={backup.encrypted ? 'green' : 'amber'}>
                                    {backup.encrypted ? 'Encrypted' : 'Plain JSON'}
                                </Badge>
                                <em>{backup.size}</em>
                                <button
                                    type="button"
                                    className="sys-button-danger sys-sec-small-button"
                                    onClick={() => onDelete(backup.file)}
                                    disabled={pending[`deleteBackup:${backup.file}`]}
                                >
                                    {pending[`deleteBackup:${backup.file}`] ? <Spinner size={12} /> : null}
                                    Delete
                                </button>
                            </span>
                        </li>
                    ))}
                </ul>
            )}
        </Drawer>
    );
}

export function FlagManagerDrawer({ open, flags, pending, onClose, onToggle }) {
    const [search, setSearch] = useState('');
    const [category, setCategory] = useState('all');

    if (!open) {
        return null;
    }

    const categories = ['all', ...new Set(flags.map((flag) => flag.category))];
    const visible = flags.filter((flag) => {
        if (category !== 'all' && flag.category !== category) {
            return false;
        }
        const haystack = `${flag.label} ${flag.description}`.toLowerCase();
        return haystack.includes(search.trim().toLowerCase());
    });

    return (
        <Drawer
            title="Manage Feature Flags"
            subtitle="Every flag is enforced server-side. Changes apply immediately and are audited."
            onClose={onClose}
            labelId="sys-adv-flags-drawer-title"
        >
            <div className="sys-adv-flag-filters">
                <input
                    type="search"
                    className="sys-sec-input"
                    placeholder="Search flags…"
                    value={search}
                    onChange={(event) => setSearch(event.target.value)}
                    aria-label="Search feature flags"
                />
                <select
                    className="sys-mnt-select"
                    value={category}
                    onChange={(event) => setCategory(event.target.value)}
                    aria-label="Filter by category"
                >
                    {categories.map((value) => (
                        <option key={value} value={value}>{value === 'all' ? 'All categories' : value}</option>
                    ))}
                </select>
            </div>

            {visible.length === 0 ? (
                <p className="sys-adv-note">No flags match the current filter.</p>
            ) : (
                <ul className="sys-adv-flag-manager">
                    {visible.map((flag) => (
                        <li key={flag.key}>
                            <div>
                                <strong>
                                    {flag.label}
                                    {flag.experimental ? <Badge tone="amber">Experimental</Badge> : null}
                                    {flag.core ? <Badge tone="blue">Core</Badge> : null}
                                    <Badge tone="neutral">{flag.category}</Badge>
                                </strong>
                                <p>{flag.description}</p>
                                {flag.lastChangedAt ? (
                                    <small>Last changed {relativeTime(flag.lastChangedAt)}</small>
                                ) : null}
                                {!flag.canToggle && flag.managedBy ? (
                                    <small>Managed from the {flag.managedBy}.</small>
                                ) : null}
                            </div>
                            {flag.canToggle ? (
                                <span className="sys-switch-wrap">
                                    {pending[`flag:${flag.key}`] ? <Spinner size={13} /> : null}
                                    <input
                                        type="checkbox"
                                        className="sys-switch-input"
                                        role="switch"
                                        checked={flag.enabled}
                                        disabled={Boolean(pending[`flag:${flag.key}`])}
                                        aria-label={flag.label}
                                        onChange={(event) => onToggle(flag, event.target.checked)}
                                    />
                                    <span className="sys-switch" aria-hidden="true" />
                                </span>
                            ) : (
                                <Badge tone={flag.enabled ? 'green' : 'neutral'}>{flag.enabled ? 'On' : 'Off'}</Badge>
                            )}
                        </li>
                    ))}
                </ul>
            )}
        </Drawer>
    );
}
