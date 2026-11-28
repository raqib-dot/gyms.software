import React from 'react';
import { ArrowDownRight, ArrowUpRight, CalendarDays, Gauge, LayoutGrid, Users } from 'lucide-react';

const ICONS = {
    classes: LayoutGrid,
    sessions: CalendarDays,
    bookings: Users,
    occupancy: Gauge,
};

export default function MetricGrid({ metrics = [] }) {
    if (metrics.length === 0) {
        return null;
    }

    return (
        <section className="cls-metric-grid" aria-label="Timetable overview">
            {metrics.map((metric) => {
                const Icon = ICONS[metric.id] ?? LayoutGrid;
                const Arrow = metric.change?.direction === 'down' ? ArrowDownRight : ArrowUpRight;

                return (
                    <article className="cls-metric" data-metric={metric.id} key={metric.id}>
                        <span className="cls-metric-icon" aria-hidden="true"><Icon size={18} /></span>
                        <div className="cls-metric-body">
                            <span className="cls-metric-label">{metric.label}</span>
                            <span className="cls-metric-value">{metric.value}</span>
                            <span className="cls-metric-foot">{metric.foot}</span>
                        </div>
                        {metric.change && (
                            <span className="cls-metric-change" data-direction={metric.change.direction}>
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
