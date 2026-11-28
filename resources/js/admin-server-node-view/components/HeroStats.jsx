import React from 'react';
import {
    Building2, Cpu, Gauge, Globe2, HeartPulse, MemoryStick, RefreshCcw, ShieldCheck, Timer,
} from 'lucide-react';
import { formatNumber, formatPct, stateLabel } from '../../admin-server-nodes/formatters';

function HeroTile({ icon: Icon, tone = 'blue', label, value, note }) {
    return (
        <div className="snv-hero-tile">
            <span className={`snv-hero-icon is-${tone}`} aria-hidden="true"><Icon size={16} /></span>
            <div className="snv-hero-copy">
                <span className="snv-hero-label">{label}</span>
                <span className="snv-hero-value">{value}</span>
                {note ? <span className="snv-hero-note">{note}</span> : null}
            </div>
        </div>
    );
}

const STATE_TONES = { healthy: 'green', attention: 'amber', maintenance: 'violet', offline: 'rose' };

export default function HeroStats({ payload }) {
    const { node, heartbeat, stats, syncQueue } = payload;

    let healthNote = 'All systems operational';
    if (node.state !== 'healthy') {
        healthNote = node.healthStatus !== 'healthy'
            ? node.healthStatus.charAt(0).toUpperCase() + node.healthStatus.slice(1)
            : (node.state === 'offline' ? 'No recent heartbeat' : 'Needs a look');
    }

    let liveResponse = { value: 'Local', note: 'Local runtime', tone: 'green' };
    if (!node.isAdmin) {
        if (heartbeat.isCurrent) {
            liveResponse = { value: 'On time', note: 'Live heartbeat', tone: 'green' };
        } else if (heartbeat.isStale) {
            liveResponse = { value: 'No response', note: `Stale after ${heartbeat.staleAfter}s`, tone: 'rose' };
        } else {
            liveResponse = { value: `+${heartbeat.lagSeconds ?? 0}s`, note: 'Heartbeat delayed', tone: 'amber' };
        }
    }

    const queueTotal = syncQueue ? syncQueue.pending + syncQueue.retrying : null;

    return (
        <div className="snv-hero">
            <HeroTile
                icon={ShieldCheck}
                tone={STATE_TONES[node.state] ?? 'blue'}
                label="Node Health"
                value={stateLabel(node.state)}
                note={healthNote}
            />
            <HeroTile
                icon={Building2}
                tone="blue"
                label="Hosted Tenants"
                value={formatNumber(node.tenants)}
                note={node.tenants === 0
                    ? 'No tenants hosted'
                    : (node.maxTenants != null ? `of ${formatNumber(node.maxTenants)} capacity` : 'On this node')}
            />
            <HeroTile
                icon={Globe2}
                tone="violet"
                label="Region"
                value={node.region ?? '—'}
                note={node.region ? 'Assigned region' : 'Not configured'}
            />
            <HeroTile
                icon={Timer}
                tone="green"
                label="Uptime (24h)"
                value={node.uptimePct24h != null ? formatPct(node.uptimePct24h, 2) : '—'}
                note={node.uptimePct24h != null ? 'From recorded outages' : 'No heartbeat history'}
            />
            <HeroTile
                icon={HeartPulse}
                tone={liveResponse.tone}
                label="Live Response"
                value={liveResponse.value}
                note={liveResponse.note}
            />
            <HeroTile
                icon={Cpu}
                tone="blue"
                label="CPU Usage"
                value={stats.cpuPct != null ? formatPct(stats.cpuPct, 1) : '—'}
                note={stats.load1m != null ? `load ${stats.load1m}` : 'No sample yet'}
            />
            <HeroTile
                icon={MemoryStick}
                tone="violet"
                label="Memory Usage"
                value={stats.ramPct != null ? formatPct(stats.ramPct, 0) : '—'}
                note={stats.memUsedMb != null && stats.memTotalMb != null
                    ? `${formatNumber(stats.memUsedMb)} / ${formatNumber(stats.memTotalMb)} MB`
                    : 'No sample yet'}
            />
            <HeroTile
                icon={Gauge}
                tone="amber"
                label="Load Average"
                value={stats.load1m != null ? String(stats.load1m) : '—'}
                note="1m"
            />
            <HeroTile
                icon={RefreshCcw}
                tone={syncQueue == null || syncQueue.healthy ? 'green' : 'rose'}
                label="Sync Queue"
                value={syncQueue == null ? '—' : (syncQueue.healthy ? 'Healthy' : 'Failures')}
                note={queueTotal != null ? `${formatNumber(queueTotal)} pending` : 'Queue table missing'}
            />
        </div>
    );
}
