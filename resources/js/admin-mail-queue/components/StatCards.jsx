import React from 'react';
import { AlertTriangle, ArrowDownRight, ArrowUpRight, BarChart3, Clock, FileText, Mail, Timer } from 'lucide-react';
import { formatDeltaPct, formatNumber, formatSeconds } from '../lib/format';

const DeltaHint = ({ delta, downIsGood, fallback }) => {
    if (!delta) {
        return <p className="amq-stat-hint">{fallback}</p>;
    }

    const improving = delta.direction === 'flat'
        ? null
        : (delta.direction === 'down') === downIsGood;
    const tone = improving === null ? '' : improving ? ' is-green' : ' is-rose';

    return (
        <p className={`amq-stat-hint${tone}`}>
            {delta.direction === 'down'
                ? <ArrowDownRight size={11} aria-hidden="true" />
                : delta.direction === 'up'
                    ? <ArrowUpRight size={11} aria-hidden="true" />
                    : null}
            {delta.label}
        </p>
    );
};

export default function StatCards({ stats, health }) {
    if (!stats) {
        return null;
    }

    const avgSeconds = stats.avgProcessing?.seconds;
    const avgDelta = stats.avgProcessing?.deltaSeconds;
    const workersPaused = Boolean(health?.workers?.paused);

    return (
        <div className="amq-stats">
            <div className="amq-card amq-stat">
                <span className="amq-stat-icon is-blue"><Mail size={18} aria-hidden="true" /></span>
                <div>
                    <p className="amq-stat-label">Queued Jobs</p>
                    <p className="amq-stat-value">{formatNumber(stats.queued?.value)}</p>
                    <p className="amq-stat-hint">
                        {stats.queued?.value > 0
                            ? `${formatNumber(stats.queued?.availableNow)} available now`
                            : 'Queue is clear'}
                    </p>
                </div>
            </div>

            <div className="amq-card amq-stat">
                <span className="amq-stat-icon is-amber"><Clock size={18} aria-hidden="true" /></span>
                <div>
                    <p className="amq-stat-label">In Progress</p>
                    <p className="amq-stat-value">{formatNumber(stats.inProgress?.value)}</p>
                    <p className={`amq-stat-hint${workersPaused ? ' is-rose' : stats.inProgress?.value > 0 ? ' is-green' : ''}`}>
                        {workersPaused
                            ? 'Workers paused'
                            : stats.inProgress?.value > 0
                                ? 'Reserved by a worker'
                                : 'No jobs reserved'}
                    </p>
                </div>
            </div>

            <div className="amq-card amq-stat">
                <span className="amq-stat-icon is-rose"><AlertTriangle size={18} aria-hidden="true" /></span>
                <div>
                    <p className="amq-stat-label">Failed Mail Jobs</p>
                    <p className="amq-stat-value">{formatNumber(stats.failed?.value)}</p>
                    <DeltaHint
                        delta={formatDeltaPct(stats.failed?.deltaPct)}
                        downIsGood
                        fallback={stats.failed?.value > 0 ? 'Awaiting review' : 'None on record'}
                    />
                </div>
            </div>

            <div className="amq-card amq-stat">
                <span className="amq-stat-icon is-violet"><FileText size={18} aria-hidden="true" /></span>
                <div>
                    <p className="amq-stat-label">Pending Mail Logs</p>
                    <p className="amq-stat-value">{formatNumber(stats.pendingLogs?.value)}</p>
                    <p className="amq-stat-hint">
                        {stats.pendingLogs?.value > 0 ? 'New logs awaiting' : 'Nothing pending'}
                    </p>
                </div>
            </div>

            <div className="amq-card amq-stat">
                <span className="amq-stat-icon is-green"><BarChart3 size={18} aria-hidden="true" /></span>
                <div>
                    <p className="amq-stat-label">Throughput (24h)</p>
                    <p className="amq-stat-value">{formatNumber(stats.throughput24h?.value)}</p>
                    <DeltaHint
                        delta={formatDeltaPct(stats.throughput24h?.deltaPct)}
                        downIsGood={false}
                        fallback="Emails sent in last 24h"
                    />
                </div>
            </div>

            <div className="amq-card amq-stat">
                <span className="amq-stat-icon is-blue"><Timer size={18} aria-hidden="true" /></span>
                <div>
                    <p className="amq-stat-label">Avg Processing Time</p>
                    <p className="amq-stat-value">{avgSeconds === null || avgSeconds === undefined ? '—' : formatSeconds(avgSeconds)}</p>
                    <p className={`amq-stat-hint${avgDelta === null || avgDelta === undefined || avgDelta === 0 ? '' : avgDelta < 0 ? ' is-green' : ' is-rose'}`}>
                        {avgDelta === null || avgDelta === undefined
                            ? 'Queue to send, last 24h'
                            : avgDelta === 0
                                ? 'No change vs yesterday'
                                : `${avgDelta < 0 ? '' : '+'}${avgDelta.toFixed(2)}s vs yesterday`}
                    </p>
                </div>
            </div>
        </div>
    );
}
