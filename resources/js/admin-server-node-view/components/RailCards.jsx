import React, { useState } from 'react';
import { Copy, FileJson, Network, ScrollText, Users } from 'lucide-react';
import { formatDateTime, timeAgo } from '../../admin-server-nodes/formatters';
import { copyText } from '../actions';

const CONNECTIVITY = {
    local: { label: 'Local', tone: 'green' },
    connected: { label: 'Connected', tone: 'green' },
    lagging: { label: 'Lagging', tone: 'amber' },
    offline: { label: 'Offline', tone: 'rose' },
};

function RailRow({ label, children }) {
    return (
        <div className="snv-rail-row">
            <span>{label}</span>
            <span className="snv-rail-value">{children}</span>
        </div>
    );
}

export function NetworkCard({ network, node, nowMs }) {
    const connectivity = CONNECTIVITY[network.connectivity] ?? { label: network.connectivity, tone: 'neutral' };

    return (
        <section className="snv-card snv-panel snv-rail-card">
            <header className="snv-card-head">
                <h2><Network size={16} aria-hidden="true" /> Network / Cluster Status</h2>
            </header>
            <div className="snv-rail-rows">
                <RailRow label="Cluster Connectivity">
                    <span className={`snv-badge is-${connectivity.tone}`}>{connectivity.label}</span>
                </RailRow>
                <RailRow label="Cluster Admin">
                    <span className={`snv-badge is-${network.adminReachable ? 'green' : 'rose'}`}>
                        {network.adminReachable ? 'Reachable' : 'Unreachable'}
                    </span>
                </RailRow>
                <RailRow label="Last Checked">
                    {network.lastCheckedAt ? timeAgo(network.lastCheckedAt, nowMs) : 'Never'}
                </RailRow>
                {network.adminHost ? <RailRow label="Admin Host">{network.adminHost}</RailRow> : null}
                {network.nodeIp ? <RailRow label={node.isAdmin ? 'Internal IP' : 'Instance IP'}>{network.nodeIp}</RailRow> : null}
                {node.host ? <RailRow label="Node Host">{node.host}</RailRow> : null}
            </div>
        </section>
    );
}

export function DiagnosticsCard({ diagnostics }) {
    const [copied, setCopied] = useState(false);

    const copyFullPayload = async () => {
        try {
            await copyText(JSON.stringify(diagnostics.payload, null, 2));
            setCopied(true);
            window.setTimeout(() => setCopied(false), 2000);
        } catch {
            // Clipboard unavailable.
        }
    };

    return (
        <section className="snv-card snv-panel snv-rail-card">
            <header className="snv-card-head">
                <h2><FileJson size={16} aria-hidden="true" /> Diagnostics Payload</h2>
            </header>
            <pre className="snv-json">{JSON.stringify(diagnostics.summary, null, 2)}</pre>
            <button type="button" className="snv-btn snv-btn-outline snv-btn-sm snv-self-end" onClick={copyFullPayload}>
                <Copy size={13} aria-hidden="true" />
                {copied ? 'Copied' : 'Copy JSON'}
            </button>
        </section>
    );
}

export function LoginActivityCard({ logins, urls, nowMs }) {
    return (
        <section className="snv-card snv-panel snv-rail-card">
            <header className="snv-card-head">
                <h2><Users size={16} aria-hidden="true" /> Recent Login Activity</h2>
                <a className="snv-head-link" href={urls.loginAttempts}>View All</a>
            </header>
            {logins == null || logins.items.length === 0 ? (
                <p className="snv-empty">No login activity recorded for this node yet.</p>
            ) : (
                <ul className="snv-feed">
                    {logins.items.map((item) => (
                        <li key={item.id}>
                            <span className={`snv-dot ${item.status === 'success' ? 'is-green' : (item.status === 'blocked' ? 'is-amber' : 'is-rose')}`} aria-hidden="true" />
                            <div className="snv-feed-copy">
                                <span className="snv-feed-title">
                                    {item.user}
                                    <span className={`snv-badge snv-badge-xs is-${item.status === 'success' ? 'green' : (item.status === 'blocked' ? 'amber' : 'rose')}`}>
                                        {item.status}
                                    </span>
                                </span>
                                <span className="snv-feed-note">
                                    {[item.ip, item.method].filter(Boolean).join(' · ') || '—'}
                                </span>
                            </div>
                            <time className="snv-feed-time" dateTime={item.at ?? undefined} title={formatDateTime(item.at)}>
                                {timeAgo(item.at, nowMs)}
                            </time>
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}

export function NodeEventsCard({ events, nowMs }) {
    return (
        <section className="snv-card snv-panel snv-rail-card">
            <header className="snv-card-head">
                <h2><ScrollText size={16} aria-hidden="true" /> Recent Node Events</h2>
            </header>
            {events.length === 0 ? (
                <p className="snv-empty">No recorded events yet — heartbeats, outages and monitor sweeps appear here.</p>
            ) : (
                <ul className="snv-feed">
                    {events.map((event) => (
                        <li key={`${event.label}-${event.at}`}>
                            <span className={`snv-dot ${event.tone === 'risk' ? 'is-rose' : 'is-green'}`} aria-hidden="true" />
                            <div className="snv-feed-copy">
                                <span className="snv-feed-title">{event.label}</span>
                                {event.detail ? <span className="snv-feed-note">{event.detail}</span> : null}
                            </div>
                            <time className="snv-feed-time" dateTime={event.at} title={formatDateTime(event.at)}>
                                {timeAgo(event.at, nowMs)}
                            </time>
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}
