import React from 'react';
import { ArrowDownRight, ArrowUpRight, ExternalLink } from 'lucide-react';
import { formatDuration, formatSeconds } from '../lib/format';

const Sparkline = ({ points }) => {
    const values = Array.isArray(points) ? points.map((value) => Math.max(0, Number(value) || 0)) : [];
    if (values.length < 2) {
        return null;
    }

    const width = 220;
    const height = 56;
    const max = Math.max(...values, 1);
    const step = width / (values.length - 1);
    const coords = values.map((value, index) => {
        const x = index * step;
        const y = height - 6 - (value / max) * (height - 12);
        return `${x.toFixed(1)},${y.toFixed(1)}`;
    });

    return (
        <svg
            className="amq-sparkline"
            viewBox={`0 0 ${width} ${height}`}
            preserveAspectRatio="none"
            role="img"
            aria-label="Emails per hour over the last 24 hours"
        >
            <polyline
                points={`0,${height} ${coords.join(' ')} ${width},${height}`}
                fill="currentColor"
                opacity="0.12"
                stroke="none"
            />
            <polyline points={coords.join(' ')} fill="none" stroke="currentColor" strokeWidth="1.8" />
        </svg>
    );
};

export default function QueueHealth({ health, workerSettingsUrl }) {
    if (!health) {
        return null;
    }

    const healthy = health.status === 'healthy';
    const trend = Number(health.trendPct);
    const hasTrend = health.trendPct !== null && health.trendPct !== undefined && Number.isFinite(trend);

    return (
        <aside className={`amq-card amq-health${healthy ? ' is-healthy' : ' is-attention'}`}>
            <div className="amq-health-head">
                <h2>Queue Health</h2>
                <span className={`amq-health-pill${healthy ? ' is-green' : ' is-amber'}`}>
                    <span className="amq-dot" />
                    {healthy ? 'Healthy' : 'Attention'}
                </span>
            </div>
            <p className="amq-health-summary">{health.summary}</p>

            <dl className="amq-health-rows">
                <div className="amq-health-row">
                    <dt>Workers</dt>
                    <dd>
                        <span className={`amq-health-worker${health.workers?.paused ? ' is-rose' : ' is-green'}`}>
                            {health.workers?.label}
                            <span className="amq-dot" />
                        </span>
                        <span className="amq-health-row-sub">{health.workers?.detail}</span>
                    </dd>
                </div>

                <div className="amq-health-row">
                    <dt>Processing Latency</dt>
                    <dd>
                        {health.latencySeconds === null || health.latencySeconds === undefined
                            ? '—'
                            : formatSeconds(health.latencySeconds)}
                        {health.latencyRating ? (
                            <span className={`amq-health-pill is-small${health.latencyRating === 'good' ? ' is-green' : health.latencyRating === 'fair' ? ' is-amber' : ' is-rose'}`}>
                                {health.latencyRating === 'good' ? 'Good' : health.latencyRating === 'fair' ? 'Fair' : 'Slow'}
                            </span>
                        ) : null}
                    </dd>
                </div>

                <div className="amq-health-row">
                    <dt>Oldest Job</dt>
                    <dd>
                        {health.oldestJobSeconds === null || health.oldestJobSeconds === undefined
                            ? 'None queued'
                            : `${formatDuration(health.oldestJobSeconds)} ago`}
                    </dd>
                </div>

                <div className="amq-health-row">
                    <dt>Mail Volume (24h)</dt>
                    <dd>
                        {hasTrend ? (
                            <span className={`amq-health-trend${trend >= 0 ? ' is-green' : ' is-rose'}`}>
                                {trend >= 0
                                    ? <ArrowUpRight size={12} aria-hidden="true" />
                                    : <ArrowDownRight size={12} aria-hidden="true" />}
                                {Math.abs(trend)}% vs yesterday
                            </span>
                        ) : 'No previous day to compare'}
                    </dd>
                </div>
            </dl>

            <Sparkline points={health.sparkline} />

            <a className="amq-btn amq-health-cta" href={workerSettingsUrl}>
                View Worker Details
                <ExternalLink size={13} aria-hidden="true" />
            </a>
        </aside>
    );
}
