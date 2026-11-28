import React from 'react';
import { AlertTriangle, ArrowRight, CheckCircle2, ShieldCheck } from 'lucide-react';
import { EmptyState, Panel, Skeleton } from './Panel';
import { titleize } from './formatters';

const statusIcon = {
    operational: CheckCircle2,
    configured: CheckCircle2,
    warning: AlertTriangle,
    degraded: AlertTriangle,
    down: AlertTriangle,
};

const formatHealthValue = (item) => {
    if (item.label === 'Open Incidents') {
        const count = Number(item.value ?? 0);
        return `${count} ${count === 1 ? 'incident' : 'incidents'}`;
    }

    return String(item.value);
};

export default function PlatformHealthPanel({ data, loading }) {
    const items = Array.isArray(data?.items) ? data.items : [];
    const allOk = data?.overallStatus === 'operational';

    return (
        <Panel
            title="Platform Health"
            action={<span className={`ad-system-ok ${allOk ? '' : 'is-warning'}`}>{allOk ? 'All systems operational' : 'Attention needed'}</span>}
        >
            {loading && !data ? (
                <Skeleton rows={6} />
            ) : items.length === 0 ? (
                <EmptyState>No platform health signals are available yet.</EmptyState>
            ) : (
                <div className="ad-health-list">
                    {items.map((item) => {
                        const Icon = statusIcon[item.status] ?? ShieldCheck;

                        return (
                            <a className={`ad-health-row status-${item.status}`} href={item.route ?? data.route} key={item.label}>
                                <span className="ad-health-icon"><Icon size={15} aria-hidden="true" /></span>
                                <span>{item.label}</span>
                                <strong>{formatHealthValue(item)}</strong>
                                <small className="sr-only">{titleize(item.status)}</small>
                            </a>
                        );
                    })}
                </div>
            )}
            {data?.route && (
                <a className="ad-panel-link" href={data.route}>
                    <span>View infrastructure status</span>
                    <ArrowRight size={16} aria-hidden="true" />
                </a>
            )}
        </Panel>
    );
}
