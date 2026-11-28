import React from 'react';
import { ArrowDownRight, ArrowUpRight, CalendarCheck, CalendarDays, Gauge, Star, Users } from 'lucide-react';

const ICONS = {
    trainers: Users,
    today: CalendarCheck,
    sessions: CalendarDays,
    occupancy: Gauge,
    rating: Star,
};

export default function MetricGrid({ metrics = [] }) {
    if (metrics.length === 0) {
        return null;
    }

    return (
        <section className="trn-metric-grid" aria-label="Trainer overview">
            {metrics.map((metric) => {
                const Icon = ICONS[metric.id] ?? Users;
                const Arrow = metric.change?.direction === 'down' ? ArrowDownRight : ArrowUpRight;

                return (
                    <article className="trn-metric" data-metric={metric.id} key={metric.id}>
                        <span className="trn-metric-icon" aria-hidden="true"><Icon size={18} /></span>
                        <div className="trn-metric-body">
                            <span className="trn-metric-label">{metric.label}</span>
                            <span className="trn-metric-value">{metric.value}</span>
                            <span className="trn-metric-foot">{metric.foot}</span>
                        </div>
                        {metric.change && (
                            <span className="trn-metric-change" data-direction={metric.change.direction}>
                                {metric.change.direction !== 'flat' && <Arrow size={13} aria-hidden="true" />}
                                {metric.change.label}
                            </span>
                        )}
                    </article>
                );
            })}
        </section>
    );
}
