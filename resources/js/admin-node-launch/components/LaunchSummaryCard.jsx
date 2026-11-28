import React from 'react';
import {
    Activity, Building2, Calendar, Clock, Cpu, Flag, GitBranch, Layers, MapPin, Play, Server, Timer, User,
} from 'lucide-react';
import { durationSeconds, formatDateTime, formatDuration } from '../format';

const Row = ({ icon: Icon, label, children, tone }) => (
    <li className="nld-summary-row">
        <span className="nld-summary-icon"><Icon size={15} aria-hidden="true" /></span>
        <span className="nld-summary-label">{label}</span>
        <span className={`nld-summary-value${tone ? ` ${tone}` : ''}`}>{children ?? '—'}</span>
    </li>
);

const ENV_TONE = {
    production: 'is-badge is-green',
    staging: 'is-badge is-amber',
    preview: 'is-badge is-violet',
    local: 'is-badge is-blue',
    testing: 'is-badge is-blue',
};

export default function LaunchSummaryCard({ launch, gym, requestedBy, status, now }) {
    const server = status.server_node;
    const ended = status.finished_at || status.failed_at;
    const endedLabel = status.finished_at ? 'Finished At' : 'Failed At';
    const duration = formatDuration(durationSeconds(status, now));
    const inFlight = status.status === 'pending' || status.status === 'running';
    const createdBy = requestedBy
        ? requestedBy.name
        : (launch?.source === 'auto' ? 'System (gym auto-launch)' : 'System');
    const environment = server?.environment ? server.environment : null;
    const node = launch?.node ?? {};

    return (
        <section className="nld-card nld-card-body nld-summary-card" aria-label="Launch summary">
            <div className="nld-card-head">
                <h2 className="nld-card-title">Launch Summary</h2>
            </div>
            <ul className="nld-summary-list">
                <Row icon={Calendar} label="Created At">{formatDateTime(launch?.createdAt || status.created_at)}</Row>
                <Row icon={User} label="Created By">
                    <span title={requestedBy?.email || undefined}>{createdBy}</span>
                </Row>
                <Row icon={Play} label="Started At">{formatDateTime(status.started_at) || 'Not started'}</Row>
                <Row icon={Clock} label="Last Updated">{formatDateTime(status.updated_at)}</Row>
                {ended ? <Row icon={Flag} label={endedLabel}>{formatDateTime(ended)}</Row> : null}
                <Row icon={Timer} label={inFlight ? 'Elapsed' : 'Duration'}>{duration || '—'}</Row>
                {gym ? (
                    <Row icon={Building2} label="Gym">
                        <a href={gym.url}>{gym.name}</a>
                    </Row>
                ) : null}
                <Row icon={Server} label="Node Name">{server?.name || node.name || '—'}</Row>
                {node.subdomain ? <Row icon={Layers} label="Subdomain">{node.subdomain}</Row> : null}
                <Row icon={MapPin} label="Region">
                    {[node.region || server?.region, node.vultrRegion ? `Vultr ${node.vultrRegion}` : null].filter(Boolean).join(' · ') || '—'}
                </Row>
                {node.vultrPlan ? <Row icon={Cpu} label="Vultr Plan">{node.vultrPlan}</Row> : null}
                {node.repo ? <Row icon={GitBranch} label="Repository">{node.repo}</Row> : null}
                <Row icon={Activity} label="Node Version">
                    {server?.laravel_version || server?.php_version
                        ? [server?.laravel_version ? `Laravel ${server.laravel_version}` : null, server?.php_version ? `PHP ${server.php_version}` : null].filter(Boolean).join(' · ')
                        : (server ? 'Waiting for first heartbeat' : '—')}
                </Row>
                <Row icon={Layers} label="Environment" tone={environment ? ENV_TONE[environment] || 'is-badge is-blue' : undefined}>
                    {environment ? environment.charAt(0).toUpperCase() + environment.slice(1) : (server ? 'Unknown' : '—')}
                </Row>
            </ul>
        </section>
    );
}
