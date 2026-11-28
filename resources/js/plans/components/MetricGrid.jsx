import React from 'react';
import { ArrowDownRight, ArrowUpRight, ClipboardList, Coins, TrendingUp, Users } from 'lucide-react';

const ICONS = {
    plans: ClipboardList,
    members: Users,
    income: TrendingUp,
    average: Coins,
};

export default function MetricGrid({ metrics = [] }) {
    if (metrics.length === 0) {
        return null;
    }

    return (
        <section className="pln-metric-grid" aria-label="Plan overview">
            {metrics.map((metric) => {
                const Icon = ICONS[metric.key] ?? ClipboardList;
                const Arrow = metric.delta?.direction === 'down' ? ArrowDownRight : ArrowUpRight;

                return (
                    <article className="pln-metric" data-metric={metric.key} key={metric.key}>
                        <span className="pln-metric-icon" aria-hidden="true"><Icon size={18} /></span>
                        <div className="pln-metric-body">
                            <span className="pln-metric-label">{metric.label}</span>
                            <span className="pln-metric-value">{metric.value}</span>
                            <span className="pln-metric-foot">{metric.foot}</span>
                        </div>
                        {metric.delta && (
                            <span
                                className="pln-metric-delta"
                                data-direction={metric.delta.direction}
                                title={metric.delta.note}
                            >
                                {metric.delta.direction !== 'flat' && <Arrow size={13} aria-hidden="true" />}
                                {metric.delta.value}
                            </span>
                        )}
                    </article>
                );
            })}
        </section>
    );
}
