import React from 'react';
import {
    Clock3,
    Flag,
    FolderOpen,
    MessageCircleReply,
    Ticket,
    Timer,
} from 'lucide-react';
import { Sparkline } from './SupportAtoms';

const metricIcons = {
    total: Ticket,
    open: FolderOpen,
    awaiting: Clock3,
    answered: MessageCircleReply,
    urgent: Flag,
    response: Timer,
};

function SupportKpiCard({ metric }) {
    const Icon = metricIcons[metric.id] ?? Ticket;
    const direction = metric.direction === 'down' ? 'down' : 'up';
    const hasTrend = Boolean(metric.trend && metric.comparison);
    const showSparkline = hasTrend && Boolean(metric.sparkline?.length);

    return (
        <section className={`asc-metric-card tone-${metric.tone || 'blue'}`}>
            <div className="asc-metric-top">
                <span className="asc-metric-icon">
                    <Icon size={24} aria-hidden="true" />
                </span>
                <div>
                    <p>{metric.label}</p>
                    <strong>{metric.value}</strong>
                </div>
            </div>
            <div className="asc-metric-bottom">
                {hasTrend ? (
                    <>
                        <span className={`asc-trend is-${direction}`}>
                            {direction === 'up' ? '+' : '-'} {metric.trend}
                        </span>
                        <span>{metric.comparison}</span>
                    </>
                ) : (
                    <span className="asc-kpi-subtext">{metric.subtext ?? 'Live queue'}</span>
                )}
            </div>
            {showSparkline && <Sparkline values={metric.sparkline} tone={metric.tone} />}
        </section>
    );
}

export default function SupportKpiGrid({ kpis = [] }) {
    return (
        <section className="asc-metric-grid" aria-label="Support metrics">
            {kpis.map((metric) => (
                <SupportKpiCard metric={metric} key={metric.id} />
            ))}
        </section>
    );
}
