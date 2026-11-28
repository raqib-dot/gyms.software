import React, { useEffect, useMemo, useRef, useState } from 'react';
import { BookOpen, ChevronDown, ChevronUp, ChevronsUpDown, PackageOpen, Settings2 } from 'lucide-react';
import { formatDateTime, timeAgo } from '../../admin-gocardless/lib/format';

const STATUS_META = {
    verified: { label: 'Verified', className: 'is-green' },
    invalid_signature: { label: 'Invalid signature', className: 'is-rose' },
    processing_failed: { label: 'Processing failed', className: 'is-amber' },
    missing_secret: { label: 'Missing secret', className: 'is-rose' },
    error: { label: 'Error', className: 'is-slate' },
};

const COLUMNS = [
    { key: 'time', label: 'Time', sortable: true },
    { key: 'status', label: 'Status', sortable: true },
    { key: 'environment', label: 'Environment', sortable: true },
    { key: 'response', label: 'Response', sortable: true },
    { key: 'source', label: 'Source', sortable: true },
    { key: 'events', label: 'Events', sortable: true },
    { key: 'details', label: 'Details', sortable: false },
];

const COLUMNS_STORAGE_KEY = 'gcw-delivery-log-columns';

const sortValue = (log, key) => {
    switch (key) {
        case 'time':
            return log.occurredAt ?? '';
        case 'status':
            return log.verificationStatus;
        case 'environment':
            return log.environmentHint;
        case 'response':
            return log.responseStatus;
        case 'source':
            return log.origin;
        case 'events':
            return log.eventsCount;
        default:
            return '';
    }
};

const readStoredColumns = () => {
    try {
        const raw = window.localStorage.getItem(COLUMNS_STORAGE_KEY);
        if (!raw) {
            return null;
        }
        const parsed = JSON.parse(raw);
        return Array.isArray(parsed) ? parsed.filter((key) => COLUMNS.some((column) => column.key === key)) : null;
    } catch {
        return null;
    }
};

const statusPill = (status) => STATUS_META[status] ?? {
    label: status.replace(/_/g, ' ').replace(/^./, (c) => c.toUpperCase()),
    className: 'is-slate',
};

function DiagnosticsPanel({ log }) {
    const expectedSecretKey = typeof log.diagnostics?.expected_secret_key === 'string'
        ? log.diagnostics.expected_secret_key.trim()
        : '';
    const expectedSecretConfigured = Boolean(log.diagnostics?.expected_secret_configured);
    const hasDiagnostics = log.diagnostics && Object.keys(log.diagnostics).length > 0;

    return (
        <div className="gcw-diagnostics">
            <p><span>Matched secret key:</span> {log.matchedSecretKey || '—'}</p>
            <p><span>Webhook ID:</span> {log.webhookId || '—'}</p>
            {log.eventIds.length ? <p><span>Event IDs:</span> {log.eventIds.join(', ')}</p> : null}
            <p>
                <span>Signature:</span> {log.signaturePresent ? 'present' : 'missing'}
                {log.signatureFingerprint ? ` (${log.signatureFingerprint})` : ''}
            </p>
            <p><span>Payload:</span> {log.payloadBytes} bytes, sha256 {log.payloadSha256 || '—'}</p>
            {log.durationMs ? <p><span>Duration:</span> {log.durationMs}ms</p> : null}
            {expectedSecretKey ? (
                <p>
                    <span>Expected key for this environment:</span> {expectedSecretKey}{' '}
                    (configured: {expectedSecretConfigured ? 'yes' : 'no'})
                </p>
            ) : null}
            {log.verificationStatus === 'invalid_signature' && expectedSecretKey && !expectedSecretConfigured ? (
                <p className="gcw-diagnostics-warning">
                    This webhook came from {log.environmentHint.toUpperCase()} but that environment-specific
                    secret is missing. Add the endpoint secret from GoCardless for this callback URL.
                </p>
            ) : null}
            {log.error ? <p><span>Error:</span> {log.error}</p> : null}
            {hasDiagnostics ? (
                <pre>{JSON.stringify(log.diagnostics, null, 2)}</pre>
            ) : null}
            {log.payloadPreview ? <pre>{log.payloadPreview}</pre> : null}
        </div>
    );
}

export default function DeliveryLog({ logs, totalMatching, displayLimit, truncated, webhooksGuideUrl, nowMs }) {
    const [sort, setSort] = useState({ key: 'time', direction: 'desc' });
    const [expandedId, setExpandedId] = useState(null);
    const [visibleColumns, setVisibleColumns] = useState(() => readStoredColumns() ?? COLUMNS.map((column) => column.key));
    const [settingsOpen, setSettingsOpen] = useState(false);
    const settingsRef = useRef(null);

    useEffect(() => {
        if (!settingsOpen) {
            return undefined;
        }
        const close = (event) => {
            if (!settingsRef.current?.contains(event.target)) {
                setSettingsOpen(false);
            }
        };
        document.addEventListener('mousedown', close);
        return () => document.removeEventListener('mousedown', close);
    }, [settingsOpen]);

    const toggleColumn = (key) => {
        setVisibleColumns((prev) => {
            const next = prev.includes(key) ? prev.filter((column) => column !== key) : [...prev, key];
            try {
                window.localStorage.setItem(COLUMNS_STORAGE_KEY, JSON.stringify(next));
            } catch {
                // Private browsing or storage full — column choices just won't persist.
            }
            return next;
        });
    };

    const toggleSort = (key) => {
        setSort((prev) => (prev.key === key
            ? { key, direction: prev.direction === 'asc' ? 'desc' : 'asc' }
            : { key, direction: key === 'time' ? 'desc' : 'asc' }));
    };

    const sortedLogs = useMemo(() => {
        const rows = [...logs];
        rows.sort((a, b) => {
            const left = sortValue(a, sort.key);
            const right = sortValue(b, sort.key);
            const comparison = typeof left === 'number' && typeof right === 'number'
                ? left - right
                : String(left).localeCompare(String(right));
            return sort.direction === 'asc' ? comparison : -comparison;
        });
        return rows;
    }, [logs, sort]);

    const columns = COLUMNS.filter((column) => visibleColumns.includes(column.key));

    const sortIcon = (column) => {
        if (!column.sortable) {
            return null;
        }
        if (sort.key !== column.key) {
            return <ChevronsUpDown size={12} aria-hidden="true" />;
        }
        return sort.direction === 'asc'
            ? <ChevronUp size={12} aria-hidden="true" />
            : <ChevronDown size={12} aria-hidden="true" />;
    };

    return (
        <section className="gcw-card gcw-log">
            <div className="gcw-log-head">
                <div>
                    <h2>
                        Delivery Log
                        <span className="gcw-count-pill">
                            {totalMatching} {totalMatching === 1 ? 'result' : 'results'}
                        </span>
                    </h2>
                    <p className="gcw-subtle">Recent webhook delivery attempts to the GoCardless endpoint.</p>
                </div>
                <div className="gcw-log-settings" ref={settingsRef}>
                    <button
                        type="button"
                        className="gcw-btn"
                        aria-haspopup="menu"
                        aria-expanded={settingsOpen}
                        onClick={() => setSettingsOpen((open) => !open)}
                    >
                        <Settings2 size={14} aria-hidden="true" />
                        Column settings
                    </button>
                    {settingsOpen ? (
                        <div className="gcw-menu" role="menu">
                            {COLUMNS.map((column) => (
                                <label key={column.key} className="gcw-menu-check">
                                    <input
                                        type="checkbox"
                                        checked={visibleColumns.includes(column.key)}
                                        onChange={() => toggleColumn(column.key)}
                                    />
                                    {column.label}
                                </label>
                            ))}
                        </div>
                    ) : null}
                </div>
            </div>

            {(totalMatching > displayLimit || truncated) ? (
                <p className="gcw-log-cap">Showing the latest {Math.min(totalMatching, displayLimit)} deliveries. Narrow the filters to see older ones.</p>
            ) : null}

            <div className="gcw-table-wrap">
                <table className="gcw-table">
                    <thead>
                        <tr>
                            {columns.map((column) => (
                                <th key={column.key}>
                                    {column.sortable ? (
                                        <button type="button" className="gcw-th-sort" onClick={() => toggleSort(column.key)}>
                                            {column.label}
                                            {sortIcon(column)}
                                        </button>
                                    ) : column.label}
                                </th>
                            ))}
                        </tr>
                    </thead>
                    <tbody>
                        {sortedLogs.length === 0 ? (
                            <tr>
                                <td colSpan={columns.length}>
                                    <div className="gcw-log-empty">
                                        <span className="gcw-log-empty-art" aria-hidden="true"><PackageOpen size={44} /></span>
                                        <p className="gcw-log-empty-title">No GoCardless webhook deliveries captured yet</p>
                                        <p className="gcw-log-empty-hint">
                                            Webhook deliveries will appear here when GoCardless sends events to your endpoint.
                                        </p>
                                        <a className="gcw-btn" href={webhooksGuideUrl} target="_blank" rel="noreferrer">
                                            <BookOpen size={14} aria-hidden="true" />
                                            Learn how webhooks work
                                        </a>
                                    </div>
                                </td>
                            </tr>
                        ) : sortedLogs.map((log) => {
                            const pill = statusPill(log.verificationStatus);
                            const expanded = expandedId === log.id;

                            return (
                                <React.Fragment key={log.id}>
                                    <tr className={expanded ? 'is-expanded' : undefined}>
                                        {visibleColumns.includes('time') ? (
                                            <td>
                                                <p className="gcw-cell-primary">{formatDateTime(log.occurredAt) ?? '—'}</p>
                                                <p className="gcw-cell-secondary">{timeAgo(log.occurredAt, nowMs) ?? ''}</p>
                                            </td>
                                        ) : null}
                                        {visibleColumns.includes('status') ? (
                                            <td><span className={`gcw-pill ${pill.className}`}>{pill.label}</span></td>
                                        ) : null}
                                        {visibleColumns.includes('environment') ? (
                                            <td className="gcw-cell-env">{log.environmentHint.toUpperCase()}</td>
                                        ) : null}
                                        {visibleColumns.includes('response') ? (
                                            <td>
                                                <p className="gcw-cell-primary">{log.responseStatus || '—'}</p>
                                                <p className="gcw-cell-secondary">{log.responseMessage || '—'}</p>
                                            </td>
                                        ) : null}
                                        {visibleColumns.includes('source') ? (
                                            <td className="gcw-cell-source">
                                                <p className="gcw-cell-primary">{log.origin || '—'}</p>
                                                <p className="gcw-cell-secondary">{log.userAgent || 'No user-agent'}</p>
                                            </td>
                                        ) : null}
                                        {visibleColumns.includes('events') ? (
                                            <td>
                                                <p className="gcw-cell-primary">{log.eventsCount}</p>
                                                <p className="gcw-cell-secondary">{log.eventTypes.length ? log.eventTypes.join(', ') : '—'}</p>
                                            </td>
                                        ) : null}
                                        {visibleColumns.includes('details') ? (
                                            <td>
                                                <button
                                                    type="button"
                                                    className="gcw-link-btn"
                                                    aria-expanded={expanded}
                                                    onClick={() => setExpandedId(expanded ? null : log.id)}
                                                >
                                                    {expanded ? 'Hide diagnostics' : 'View diagnostics'}
                                                </button>
                                            </td>
                                        ) : null}
                                    </tr>
                                    {expanded ? (
                                        <tr className="gcw-diagnostics-row">
                                            <td colSpan={columns.length}>
                                                <DiagnosticsPanel log={log} />
                                            </td>
                                        </tr>
                                    ) : null}
                                </React.Fragment>
                            );
                        })}
                    </tbody>
                </table>
            </div>
        </section>
    );
}
