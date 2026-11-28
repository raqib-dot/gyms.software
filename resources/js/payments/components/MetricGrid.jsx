import React from 'react';
import {
    ArrowDownRight,
    ArrowUpRight,
    CircleAlert,
    CircleCheck,
    Clock,
    RotateCcw,
    TrendingUp,
    Wallet,
} from 'lucide-react';

const ICONS = {
    total: Wallet,
    pending: Clock,
    failed: CircleAlert,
    collected: CircleCheck,
    month_revenue: TrendingUp,
    recovery: RotateCcw,
};

export default function MetricGrid({ metrics = [] }) {
    if (metrics.length === 0) {
        return null;
    }

    return (
        <section className="pay-metric-grid" aria-label="Payment overview">
            {metrics.map((metric) => {
                const Icon = ICONS[metric.key] ?? Wallet;
                const Arrow = metric.delta?.direction === 'down' ? ArrowDownRight : ArrowUpRight;

                return (
                    <article className="pay-metric" data-metric={metric.key} key={metric.key}>
                        <div className="pay-metric-head">
                            <span className="pay-metric-label">{metric.label}</span>
                            <span className="pay-metric-icon" aria-hidden="true"><Icon size={16} /></span>
                        </div>
                        <span className="pay-metric-value">{metric.value}</span>
                        <div className="pay-metric-foot">
                            <span>{metric.foot}</span>
                            {metric.delta && (
                                <span
                                    className="pay-metric-delta"
                                    data-direction={metric.delta.direction}
                                    title={metric.delta.note}
                                >
                                    {metric.delta.direction !== 'flat' && <Arrow size={12} aria-hidden="true" />}
                                    {metric.delta.value}
                                </span>
                            )}
                        </div>
                    </article>
                );
            })}
        </section>
    );
}
