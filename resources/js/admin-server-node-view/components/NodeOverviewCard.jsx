import React, { useState } from 'react';
import { Copy, Download, FileJson, RefreshCw, Search, Server } from 'lucide-react';
import { formatDateTime } from '../../admin-server-nodes/formatters';
import { copyText, downloadJson, postForm } from '../actions';

function OverviewField({ label, children, mono = false }) {
    return (
        <div className="snv-field">
            <dt>{label}</dt>
            <dd className={mono ? 'is-mono' : undefined}>{children}</dd>
        </div>
    );
}

export default function NodeOverviewCard({ payload, csrf, onOpenDiagnostics }) {
    const { node, heartbeat, stats, config, diagnostics, urls } = payload;
    const [copied, setCopied] = useState(false);

    const copyNodeId = async () => {
        try {
            await copyText(node.uuid);
            setCopied(true);
            window.setTimeout(() => setCopied(false), 2000);
        } catch {
            // Clipboard unavailable — leave the field selectable instead.
        }
    };

    const nextExpected = !node.isAdmin && heartbeat.nextDueIn != null && heartbeat.lastAt
        ? new Date(new Date(heartbeat.lastAt).getTime() + heartbeat.interval * 1000).toISOString()
        : null;

    return (
        <section className="snv-card snv-panel snv-overview">
            <header className="snv-card-head">
                <h2><Search size={16} aria-hidden="true" /> Node Overview</h2>
            </header>

            <div className="snv-overview-body">
                <div className="snv-overview-visual" aria-hidden="true">
                    <span className="snv-server-art"><Server size={34} /></span>
                </div>

                <dl className="snv-overview-grid">
                    <OverviewField label="Node ID" mono>
                        <span className="snv-node-id" title={node.uuid}>{node.uuid}</span>
                        <button type="button" className="snv-chip-btn" onClick={copyNodeId}>
                            <Copy size={12} aria-hidden="true" />
                            {copied ? 'Copied' : 'Copy'}
                        </button>
                    </OverviewField>
                    <OverviewField label="Heartbeat Interval">{heartbeat.interval}s</OverviewField>

                    <OverviewField label="Node Role">{config.nodeRole}</OverviewField>
                    <OverviewField label="Auth Cache TTL">{config.authCacheTtl}s</OverviewField>

                    <OverviewField label="Cluster Admin URL" mono>
                        {config.clusterAdminUrl ? (
                            <a href={config.clusterAdminUrl} target="_blank" rel="noreferrer noopener">{config.clusterAdminUrl}</a>
                        ) : '—'}
                    </OverviewField>
                    <OverviewField label="Last Heartbeat">
                        {node.isAdmin ? 'Local node' : formatDateTime(heartbeat.lastAt)}
                    </OverviewField>

                    <OverviewField label={node.isAdmin ? 'Admin hosts tenants' : 'Hosts tenants'}>
                        {node.hostsTenants ? 'Yes' : 'No'}
                    </OverviewField>
                    <OverviewField label="Next Expected">
                        {node.isAdmin ? '—' : (nextExpected ? formatDateTime(nextExpected) : 'Waiting for first heartbeat')}
                    </OverviewField>

                    <OverviewField label="Location">
                        {node.isAdmin || node.isCurrentServer ? 'Local Node' : (node.region ?? node.host ?? '—')}
                    </OverviewField>
                    <OverviewField label="Node Version">
                        {stats.statsVersion != null ? `v${stats.statsVersion}` : '—'}
                    </OverviewField>
                </dl>

                <div className="snv-overview-actions">
                    <button type="button" className="snv-action-link" onClick={copyNodeId}>
                        <Copy size={14} aria-hidden="true" />
                        {copied ? 'Node ID copied' : 'Copy Node ID'}
                    </button>
                    <button type="button" className="snv-action-link" onClick={() => postForm(urls.pollStats, csrf)}>
                        <RefreshCw size={14} aria-hidden="true" />
                        Refresh Stats
                    </button>
                    <button type="button" className="snv-action-link" onClick={onOpenDiagnostics}>
                        <FileJson size={14} aria-hidden="true" />
                        View Diagnostics
                    </button>
                    <button
                        type="button"
                        className="snv-action-link"
                        onClick={() => downloadJson(diagnostics.payload, `node-${node.name}-diagnostics.json`)}
                    >
                        <Download size={14} aria-hidden="true" />
                        Download Diagnostics
                        <span className="snv-mini-tag">JSON</span>
                    </button>
                </div>
            </div>

            {node.notes ? <p className="snv-overview-notes">{node.notes}</p> : null}
        </section>
    );
}
