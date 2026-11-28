import React, { useId } from 'react';
import { AlertTriangle, CheckCircle2, Clock, TrendingDown, TrendingUp, UserMinus, Users } from 'lucide-react';

const ICONS = {
    total: Users,
    active: CheckCircle2,
    expiring: Clock,
    at_risk: AlertTriangle,
    no_membership: UserMinus,
};

/**
 * Twelve weekly readings drawn as one line. The path is built in a 0–100 by
 * 0–32 box and stretched by the SVG viewBox, so it scales with the card.
 */
function Sparkline({ series = [], tone }) {
    const gradientId = useId();

    if (series.length < 2) {
        return <div className="mbr-metric-spark" aria-hidden="true" />;
    }

    const min = Math.min(...series);
    const max = Math.max(...series);
    const span = max - min || 1;
    const step = 100 / (series.length - 1);

    const points = series.map((value, index) => [
        index * step,
        30 - ((value - min) / span) * 26,
    ]);

    const line = points.map(([x, y], index) => `${index === 0 ? 'M' : 'L'}${x.toFixed(2)} ${y.toFixed(2)}`).join(' ');
    const area = `${line} L100 32 L0 32 Z`;

    return (
        <svg className="mbr-metric-spark" viewBox="0 0 100 32" preserveAspectRatio="none" aria-hidden="true">
            <defs>
                <linearGradient id={gradientId} x1="0" y1="0" x2="0" y2="1">
                    <stop offset="0%" stopColor={`var(--mbr-${tone})`} stopOpacity="0.22" />
                    <stop offset="100%" stopColor={`var(--mbr-${tone})`} stopOpacity="0" />
                </linearGradient>
            </defs>
            <path d={area} fill={`url(#${gradientId})`} />
            <path
                d={line}
                fill="none"
                stroke={`var(--mbr-${tone})`}
                strokeWidth="1.6"
                strokeLinecap="round"
                strokeLinejoin="round"
                vectorEffect="non-scaling-stroke"
            />
        </svg>
    );
}

function MetricCard({ metric }) {
    const Icon = ICONS[metric.id] ?? Users;
    const direction = metric.delta?.direction ?? 'flat';
    const DeltaIcon = direction === 'down' ? TrendingDown : TrendingUp;

    return (
        <article className="mbr-metric" data-tone={metric.tone}>
            <div className="mbr-metric-head">
                <span className="mbr-metric-icon" aria-hidden="true">
                    <Icon size={16} />
                </span>
                <span className="mbr-metric-label">{metric.label}</span>
            </div>
            <div className="mbr-metric-value">{Number(metric.value ?? 0).toLocaleString()}</div>
            <div className="mbr-metric-foot">
                <span className="mbr-metric-delta" data-direction={direction}>
                    {direction !== 'flat' && <DeltaIcon size={13} aria-hidden="true" />}
                    {metric.delta?.label}
                </span>
                <Sparkline series={metric.series ?? []} tone={metric.tone} />
            </div>
        </article>
    );
}

export default function MetricGrid({ metrics = [] }) {
    if (metrics.length === 0) {
        return null;
    }

    return (
        <section className="mbr-metric-grid" aria-label="Membership overview">
            {metrics.map((metric) => <MetricCard key={metric.id} metric={metric} />)}
        </section>
    );
}
