import React, { useEffect, useRef, useState } from 'react';
import { copyText } from '../api';
import { formatDateTime, formatDuration, liveDurationSeconds, shortUuid, timeAgo } from '../formatters';
import { IconArrowDown, IconArrowUp, IconArrowUpDown, IconCheckSmall, IconCopy, IconLayers, IconRocket } from './icons';
import Pagination from './Pagination';
import RowMenu from './RowMenu';

function SortHeader({ label, column, sort, dir, onSort, align }) {
    const active = sort === column;
    let icon = <IconArrowUpDown />;
    if (active) {
        icon = dir === 'asc' ? <IconArrowUp /> : <IconArrowDown />;
    }
    return (
        <th className={align === 'right' ? 'is-right' : undefined} aria-sort={active ? (dir === 'asc' ? 'ascending' : 'descending') : 'none'}>
            <button type="button" className={`nl-th-btn${active ? ' is-active' : ''}`} onClick={() => onSort(column)}>
                {label}
                {icon}
            </button>
        </th>
    );
}

function CopyUuid({ uuid }) {
    const [copied, setCopied] = useState(false);
    const timerRef = useRef(null);
    useEffect(() => () => clearTimeout(timerRef.current), []);

    const copy = async () => {
        try {
            await copyText(uuid);
            setCopied(true);
            clearTimeout(timerRef.current);
            timerRef.current = setTimeout(() => setCopied(false), 1500);
        } catch (error) {
            console.error('Copy failed.', error);
        }
    };

    return (
        <button type="button" className={`nl-copy${copied ? ' is-copied' : ''}`} onClick={copy} title={copied ? 'Copied' : 'Copy UUID'} aria-label="Copy launch UUID">
            {copied ? <IconCheckSmall /> : <IconCopy />}
        </button>
    );
}

export function StatusBadge({ launch }) {
    return (
        <span className={`nl-status is-${launch.status}`}>
            <span className="nl-status-dot" aria-hidden="true" />
            {launch.statusLabel ?? launch.status}
        </span>
    );
}

function ProgressCell({ launch }) {
    const percent = Math.max(0, Math.min(100, launch.progressPercent ?? 0));
    const stepText = launch.status === 'failed'
        ? (launch.errorMessage || launch.currentStepLabel)
        : launch.currentStepLabel;

    return (
        <div>
            <div className={`nl-progress is-${launch.status}`} role="progressbar" aria-valuemin={0} aria-valuemax={100} aria-valuenow={percent} aria-label={`Launch #${launch.id} progress`}>
                <span className="nl-progress-track">
                    <span className="nl-progress-bar" style={{ width: `${percent}%` }} />
                </span>
                <span className="nl-progress-label">{percent}%</span>
            </div>
            {stepText ? (
                <p className={`nl-progress-step${launch.status === 'failed' && launch.errorMessage ? ' is-error' : ''}`} title={stepText}>
                    {stepText}
                </p>
            ) : null}
        </div>
    );
}

function ServerCell({ launch }) {
    const server = launch.server;
    if (server) {
        return (
            <div className="nl-server">
                <span className="nl-server-icon"><IconLayers /></span>
                <div className="nl-server-meta">
                    <p className="nl-cell-primary"><a href={server.showUrl}>{server.name}</a></p>
                    <p className="nl-cell-sub">{server.host ?? launch.vultr?.ip ?? launch.node?.vultrRegion ?? '—'}</p>
                </div>
            </div>
        );
    }

    const sub = [launch.node?.vultrRegion, launch.node?.vultrPlan].filter(Boolean).join(' · ');
    return (
        <div className="nl-server">
            <span className="nl-server-icon is-empty"><IconLayers /></span>
            <div className="nl-server-meta">
                <p className="nl-cell-primary is-muted">{launch.vultr?.instanceId ? 'Provisioning' : 'Not created yet'}</p>
                <p className="nl-cell-sub">{launch.vultr?.ip ?? (sub || '—')}</p>
            </div>
        </div>
    );
}

export default function LaunchesTable({
    launches,
    pagination,
    perPageOptions,
    filters,
    generatedAt,
    nowMs,
    hasActiveFilters,
    busyIds,
    updatedIds,
    launchUrl,
    onSort,
    onPage,
    onPerPage,
    onDetails,
    onRetry,
    onCleanup,
    onCopyUuid,
    onClearFilters,
}) {
    const rows = launches ?? [];

    return (
        <>
            <div className="nl-table-wrap">
                <table className="nl-table">
                    <colgroup>
                        <col style={{ width: '15%' }} />
                        <col style={{ width: '15.5%' }} />
                        <col style={{ width: '15.5%' }} />
                        <col style={{ width: '11.5%' }} />
                        <col style={{ width: '14%' }} />
                        <col style={{ width: '14%' }} />
                        <col style={{ width: '9%' }} />
                        <col style={{ width: '5.5%' }} />
                    </colgroup>
                    <thead>
                        <tr>
                            <SortHeader label="Launch ID" column="id" sort={filters.sort} dir={filters.dir} onSort={onSort} />
                            <th>Node Name</th>
                            <th>Server</th>
                            <SortHeader label="Status" column="status" sort={filters.sort} dir={filters.dir} onSort={onSort} />
                            <SortHeader label="Progress" column="progress" sort={filters.sort} dir={filters.dir} onSort={onSort} />
                            <SortHeader label="Started At" column="started_at" sort={filters.sort} dir={filters.dir} onSort={onSort} />
                            <SortHeader label="Duration" column="duration" sort={filters.sort} dir={filters.dir} onSort={onSort} />
                            <th className="is-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        {rows.map((launch) => {
                            const durationSeconds = liveDurationSeconds(launch, generatedAt, nowMs);
                            const started = formatDateTime(launch.startedAt);
                            const nodeSub = [launch.node?.region, launch.gym?.name ? `for ${launch.gym.name}` : null].filter(Boolean).join(' · ');
                            return (
                                <tr key={launch.id} className={updatedIds?.has(launch.id) ? 'is-updated' : undefined}>
                                    <td>
                                        <p className="nl-cell-primary">
                                            <a href={launch.urls?.show}>#{launch.id}</a>
                                            {launch.status === 'running' ? <span className="nl-live-ring" title="Provisioning in progress" /> : null}
                                        </p>
                                        <p className="nl-cell-sub nl-mono" title={launch.uuid}>
                                            {shortUuid(launch.uuid)}
                                            <CopyUuid uuid={launch.uuid} />
                                        </p>
                                    </td>
                                    <td>
                                        <p className="nl-cell-primary">
                                            <span className="nl-ellipsis" title={launch.node?.name}>{launch.node?.name}</span>
                                            {launch.source === 'auto' ? <span className="nl-tag" title="Launched automatically after a paid gym signup">Auto</span> : null}
                                        </p>
                                        <p className="nl-cell-sub" title={nodeSub || launch.node?.subdomain || undefined}>{nodeSub || launch.node?.subdomain || '—'}</p>
                                    </td>
                                    <td><ServerCell launch={launch} /></td>
                                    <td><StatusBadge launch={launch} /></td>
                                    <td><ProgressCell launch={launch} /></td>
                                    <td className="nl-date-cell">
                                        {started ? (
                                            <>
                                                <span>{started}</span>
                                                <p className="nl-cell-sub">{timeAgo(launch.startedAt, nowMs)}</p>
                                            </>
                                        ) : (
                                            <>
                                                <span className="nl-subtle">Not started</span>
                                                <p className="nl-cell-sub">queued {timeAgo(launch.createdAt, nowMs)}</p>
                                            </>
                                        )}
                                    </td>
                                    <td>
                                        <span className={`nl-duration${launch.isInFlight && launch.startedAt ? ' is-live' : ''}`}>
                                            {formatDuration(durationSeconds) ?? '—'}
                                        </span>
                                    </td>
                                    <td className="is-right">
                                        <RowMenu
                                            launch={launch}
                                            busy={busyIds?.has(launch.id)}
                                            onDetails={onDetails}
                                            onRetry={onRetry}
                                            onCleanup={onCleanup}
                                            onCopyUuid={onCopyUuid}
                                        />
                                    </td>
                                </tr>
                            );
                        })}
                        {rows.length === 0 ? (
                            <tr>
                                <td colSpan={8}>
                                    <div className="nl-empty">
                                        <span className="nl-empty-icon"><IconRocket size={20} /></span>
                                        <h3>{hasActiveFilters ? 'No launches match these filters' : 'No node launches yet'}</h3>
                                        <p>
                                            {hasActiveFilters
                                                ? 'Try a different search term, status, server or date range.'
                                                : 'Launches appear here as soon as a node is provisioned — manually or after a paid gym signup.'}
                                        </p>
                                        {hasActiveFilters ? (
                                            <button type="button" className="nl-btn nl-btn-outline nl-btn-sm" onClick={onClearFilters}>Clear filters</button>
                                        ) : (
                                            <a className="nl-btn nl-btn-primary nl-btn-sm" href={launchUrl}><IconRocket />Launch New Node</a>
                                        )}
                                    </div>
                                </td>
                            </tr>
                        ) : null}
                    </tbody>
                </table>
            </div>
            {pagination ? (
                <Pagination pagination={pagination} perPageOptions={perPageOptions} onPage={onPage} onPerPage={onPerPage} />
            ) : null}
        </>
    );
}
