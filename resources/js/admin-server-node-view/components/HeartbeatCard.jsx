import React, { useMemo, useState } from 'react';
import { Activity, FileJson, TerminalSquare } from 'lucide-react';
import { formatDateTime } from '../../admin-server-nodes/formatters';
import { copyText } from '../actions';
import TrendChart from './TrendChart';

export default function HeartbeatCard({
    node, heartbeat, metricSamples, outages, diagnostics,
    autoRefresh, onToggleAutoRefresh, onOpenDiagnostics, nowMs,
}) {
    const [copyStatus, setCopyStatus] = useState(null);

    // Client nodes chart their heartbeat cadence (gap between samples); the
    // admin node has no heartbeats, so it charts local CPU history instead.
    const chart = useMemo(() => {
        const samples = heartbeat.samples ?? [];
        if (!node.isAdmin && samples.length >= 2) {
            return {
                unit: 's',
                caption: 'Heartbeat cadence over the last hour (seconds between heartbeats)',
                points: samples.slice(1).map((epoch, index) => ({ t: epoch, v: epoch - samples[index] })),
            };
        }

        const dayAgo = Math.floor(nowMs / 1000) - 86400;
        return {
            unit: '%',
            caption: 'CPU usage over the last 24 hours (5-minute samples)',
            points: (metricSamples ?? [])
                .filter((sample) => sample.t >= dayAgo)
                .map((sample) => ({ t: sample.t, v: sample.cpu })),
        };
    }, [node.isAdmin, heartbeat.samples, metricSamples, nowMs]);

    const copyCli = async () => {
        try {
            await copyText(diagnostics.cliCommand);
            setCopyStatus('Command copied');
        } catch {
            setCopyStatus('Copy failed');
        }
        window.setTimeout(() => setCopyStatus(null), 2000);
    };

    let statusDot = { className: 'is-green', label: 'Live' };
    if (!node.isAdmin) {
        if (heartbeat.isStale) {
            statusDot = { className: 'is-rose', label: 'No response' };
        } else if (!heartbeat.isCurrent) {
            statusDot = { className: 'is-amber', label: `Delayed +${heartbeat.lagSeconds ?? 0}s` };
        }
    }

    const nextExpectedIso = !node.isAdmin && heartbeat.lastAt
        ? new Date(new Date(heartbeat.lastAt).getTime() + heartbeat.interval * 1000).toISOString()
        : null;

    return (
        <section className="snv-card snv-panel snv-heartbeat">
            <header className="snv-card-head">
                <h2><Activity size={16} aria-hidden="true" /> Live Heartbeat Monitoring</h2>
                <div className="snv-refresh">
                    <span>Auto-refresh</span>
                    <button
                        type="button"
                        role="switch"
                        aria-checked={autoRefresh}
                        aria-label="Toggle auto-refresh"
                        className={`snv-switch ${autoRefresh ? 'is-on' : ''}`}
                        onClick={onToggleAutoRefresh}
                    >
                        <span aria-hidden="true" />
                    </button>
                </div>
            </header>

            <div className="snv-heartbeat-meta">
                <div>
                    <span className="snv-meta-label">Heartbeat Status</span>
                    <span className="snv-meta-value">
                        <span className={`snv-dot ${statusDot.className}`} aria-hidden="true" />
                        {statusDot.label}
                    </span>
                </div>
                <div>
                    <span className="snv-meta-label">Last Run</span>
                    <span className="snv-meta-value">{node.isAdmin ? 'Local runtime' : formatDateTime(heartbeat.lastAt)}</span>
                </div>
                <div>
                    <span className="snv-meta-label">Next Expected</span>
                    <span className="snv-meta-value">
                        {node.isAdmin ? '—' : (nextExpectedIso ? formatDateTime(nextExpectedIso) : 'Waiting for first heartbeat')}
                    </span>
                </div>
            </div>

            <div className="snv-chart-wrap">
                <TrendChart points={chart.points} unit={chart.unit} ariaLabel={chart.caption} />
                <p className="snv-chart-caption">{chart.caption}</p>
            </div>

            {!node.isAdmin && (heartbeat.graph ?? []).length > 0 ? (
                <div className="snv-status-graph">
                    <span className="snv-meta-label">Status graph (60m)</span>
                    <div className="snv-status-bars" role="img" aria-label="Availability over the last hour in 5-minute segments">
                        {heartbeat.graph.map((point, index) => (
                            // eslint-disable-next-line react/no-array-index-key
                            <span key={index} className={point ? 'is-up' : 'is-down'} title={point ? 'responding' : 'down/stale'} />
                        ))}
                    </div>
                </div>
            ) : null}

            <div className={`snv-note ${heartbeat.monitor.running ? 'is-ok' : 'is-warn'}`}>
                {heartbeat.monitor.lastRunAt
                    ? `Outage monitor last ran ${formatDateTime(heartbeat.monitor.lastRunAt)}.`
                    : (heartbeat.monitor.runtimeIsAdmin
                        ? 'Monitor run marker missing. Ensure the admin scheduler runs every minute.'
                        : 'Monitor markers are generated on the admin runtime only.')}
            </div>

            {outages.active ? (
                <div className="snv-note is-risk">
                    <strong>Active outage</strong> since {formatDateTime(outages.active.startedAt)}
                    {outages.active.lastAlertSentAt ? ` · last alert ${formatDateTime(outages.active.lastAlertSentAt)}` : ' · no alert sent yet'}
                </div>
            ) : null}

            {(outages.recent ?? []).length > 0 ? (
                <table className="snv-mini-table">
                    <thead>
                        <tr><th>Status</th><th>Started</th><th>Resolved</th></tr>
                    </thead>
                    <tbody>
                        {outages.recent.slice(0, 4).map((outage) => (
                            <tr key={outage.id}>
                                <td>
                                    <span className={`snv-badge ${outage.active ? 'is-rose' : 'is-neutral'}`}>
                                        {outage.active ? 'Active' : 'Resolved'}
                                    </span>
                                </td>
                                <td>{formatDateTime(outage.startedAt)}</td>
                                <td>{outage.resolvedAt ? formatDateTime(outage.resolvedAt) : '—'}</td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            ) : null}

            <footer className="snv-heartbeat-actions">
                <button type="button" className="snv-btn snv-btn-outline snv-btn-sm" onClick={copyCli}>
                    <TerminalSquare size={13} aria-hidden="true" />
                    Copy CLI Command
                </button>
                <button type="button" className="snv-btn snv-btn-outline snv-btn-sm" onClick={onOpenDiagnostics}>
                    <FileJson size={13} aria-hidden="true" />
                    View JSON Payload
                </button>
                {copyStatus ? <span className="snv-copy-status" role="status">{copyStatus}</span> : null}
            </footer>
        </section>
    );
}
