import React, { useMemo, useState } from 'react';
import { ExternalLink, Search, Server } from 'lucide-react';
import Sparkline from './Sparkline';
import { formatGb, formatPct, mbToGb, timeAgo } from '../formatters';

const stateLabel = { online: 'Online', warning: 'Warning', offline: 'Offline' };

const barTone = (pct) => {
    if (pct == null) {
        return 'none';
    }
    if (pct >= 90) {
        return 'risk';
    }
    if (pct >= 75) {
        return 'warn';
    }
    return 'good';
};

const uptimeTone = (pct) => {
    if (pct == null) {
        return 'none';
    }
    if (pct < 95) {
        return 'risk';
    }
    if (pct < 99) {
        return 'warn';
    }
    return 'good';
};

function UsageBar({ pct, tone }) {
    if (pct == null) {
        return <span className="asr-cell-muted">—</span>;
    }
    return (
        <span className="asr-usage">
            <span className={`asr-usage-bar tone-${tone ?? barTone(pct)}`}>
                <span style={{ width: `${Math.min(100, Math.max(0, pct))}%` }} />
            </span>
            <span className="asr-usage-pct">{formatPct(pct, 0)}</span>
        </span>
    );
}

const buildRows = (node, heartbeat, nowMs) => {
    const memUsedGb = mbToGb(node.memUsedMb);
    const memTotalGb = mbToGb(node.memTotalMb);
    const memFreeGb = node.memUsedMb != null && node.memTotalMb != null
        ? mbToGb(node.memTotalMb - node.memUsedMb)
        : null;
    const diskUsedGb = node.diskFreeGb != null && node.diskTotalGb != null
        ? Math.round((node.diskTotalGb - node.diskFreeGb) * 10) / 10
        : null;
    const sparks = {
        cpu: node.samples.map((s) => s.cpu),
        ram: node.samples.map((s) => s.ramPct),
        disk: node.samples.map((s) => s.diskFreeGb),
        connections: node.samples.map((s) => s.connections),
    };

    return [
        {
            key: 'cpu',
            label: 'CPU Usage',
            value: node.cpuPct != null ? formatPct(node.cpuPct) : '—',
            pct: node.cpuPct,
            spark: sparks.cpu,
            details: node.load1m != null ? `Load ${node.load1m} (1m)` : 'No load data yet',
        },
        {
            key: 'ram',
            label: 'RAM Usage',
            value: memUsedGb != null && memTotalGb != null ? `${memUsedGb} / ${memTotalGb} GB` : '—',
            pct: node.ramPct,
            spark: sparks.ram,
            details: memFreeGb != null ? `Available: ${formatGb(memFreeGb)}` : 'No memory data yet',
        },
        {
            key: 'disk',
            label: 'Disk Usage',
            value: diskUsedGb != null
                ? `${diskUsedGb} / ${Math.round(node.diskTotalGb * 10) / 10} GB`
                : (node.diskFreeGb != null ? `${formatGb(node.diskFreeGb)} free` : '—'),
            pct: node.diskUsedPct,
            spark: sparks.disk,
            sparkLabel: 'free GB',
            details: node.diskFreeGb != null ? `Free: ${formatGb(node.diskFreeGb)}` : 'No disk data yet',
        },
        {
            key: 'tenants',
            label: 'Tenants',
            value: node.maxTenants != null ? `${node.tenants} / ${node.maxTenants}` : String(node.tenants),
            pct: node.maxTenants > 0 ? Math.round((node.tenants / node.maxTenants) * 100) : null,
            details: node.maxTenants != null ? `Capacity ${node.maxTenants}` : 'No tenant cap set',
        },
        {
            key: 'connections',
            label: 'DB Connections',
            value: node.connections != null ? String(node.connections) : '—',
            spark: sparks.connections,
            details: 'Active MySQL connections',
        },
        {
            key: 'response',
            label: 'Response Time',
            value: node.responseMs != null ? `${node.responseMs} ms` : '—',
            details: node.isAdmin
                ? 'Local node — not pinged'
                : (node.responseMs != null ? 'Round-trip to /up' : 'No response within 2s'),
        },
        {
            key: 'uptime',
            label: 'Uptime (24h)',
            value: node.uptimePct24h != null ? formatPct(node.uptimePct24h, 2) : '—',
            pct: node.uptimePct24h,
            pctTone: uptimeTone(node.uptimePct24h),
            details: node.activeOutageSince
                ? `Outage open since ${timeAgo(node.activeOutageSince, nowMs)}`
                : 'From recorded outages',
        },
        {
            key: 'heartbeat',
            label: 'Last Heartbeat',
            value: node.isAdmin
                ? 'Local'
                : (node.lastHeartbeatAt ? timeAgo(node.lastHeartbeatAt, nowMs) : 'Never'),
            details: node.isAdmin
                ? 'The admin node reports its own stats'
                : `Expected every ${heartbeat.interval}s`,
        },
    ];
};

export default function NodeDetail({ node, heartbeat, serverBaseUrl, nowMs }) {
    const [search, setSearch] = useState('');

    const rows = useMemo(() => {
        const all = buildRows(node, heartbeat, nowMs);
        const term = search.trim().toLowerCase();
        if (!term) {
            return all;
        }
        return all.filter((row) => row.label.toLowerCase().includes(term));
    }, [node, heartbeat, nowMs, search]);

    const chips = [
        node.host,
        node.region ? `Region: ${node.region}` : null,
        node.phpVersion ? `PHP: ${node.phpVersion}` : null,
        node.laravelVersion ? `Laravel: ${node.laravelVersion}` : null,
        node.mysqlVersion ? `MySQL: ${node.mysqlVersion}` : null,
    ].filter(Boolean);

    return (
        <section className="asr-card asr-panel asr-detail-panel">
            <div className="asr-detail-head">
                <div className="asr-detail-title">
                    <span className="asr-detail-icon" aria-hidden="true"><Server size={20} /></span>
                    <div>
                        <h2>
                            {node.name}
                            <span className={`asr-pill asr-state-${node.state}`}>{stateLabel[node.state] ?? node.state}</span>
                        </h2>
                        <ul className="asr-chips">
                            {chips.map((chip) => <li key={chip}>{chip}</li>)}
                            {!node.isAdmin && (
                                <li>
                                    Last heartbeat: {node.lastHeartbeatAt ? timeAgo(node.lastHeartbeatAt, nowMs) : 'never'}
                                </li>
                            )}
                        </ul>
                    </div>
                </div>
                <div className="asr-detail-actions">
                    <label className="asr-search">
                        <Search size={14} aria-hidden="true" />
                        <input
                            type="search"
                            placeholder="Search metrics…"
                            value={search}
                            onChange={(event) => setSearch(event.target.value)}
                            aria-label="Search metrics"
                        />
                    </label>
                    <a className="asr-ghost-btn" href={`${serverBaseUrl}/${node.id}`}>
                        <ExternalLink size={13} aria-hidden="true" />
                        Manage node
                    </a>
                </div>
            </div>

            <div className="asr-table-scroll">
                <table className="asr-metrics-table">
                    <thead>
                        <tr>
                            <th scope="col">Metric</th>
                            <th scope="col">Value</th>
                            <th scope="col">% / Usage</th>
                            <th scope="col">Trend (24h)</th>
                            <th scope="col">Details</th>
                        </tr>
                    </thead>
                    <tbody>
                        {rows.map((row) => (
                            <tr key={row.key}>
                                <td className="asr-metric-name">{row.label}</td>
                                <td className="asr-metric-value">{row.value}</td>
                                <td><UsageBar pct={row.pct} tone={row.pctTone} /></td>
                                <td>
                                    {row.spark
                                        ? <Sparkline values={row.spark} color="var(--asr-blue)" />
                                        : <span className="asr-cell-muted">—</span>}
                                </td>
                                <td className="asr-cell-muted">{row.details}</td>
                            </tr>
                        ))}
                        {rows.length === 0 && (
                            <tr>
                                <td colSpan={5} className="asr-empty-cell">No metrics match this search.</td>
                            </tr>
                        )}
                    </tbody>
                </table>
            </div>

            <div className="asr-detail-foot">
                <span className="asr-availability" title="Last hour in 5-minute segments">
                    <span className="asr-availability-label">Last hour</span>
                    {node.availability.map((up, index) => (
                        <span key={index} className={`asr-seg ${up ? 'is-up' : 'is-down'}`} />
                    ))}
                </span>
                <span className="asr-cell-muted">
                    Health: {node.healthStatus} · Status: {node.status}
                </span>
            </div>
        </section>
    );
}
