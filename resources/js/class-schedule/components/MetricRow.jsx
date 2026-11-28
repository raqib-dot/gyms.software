import React from 'react';
import { ArrowDownRight, ArrowUpRight } from 'lucide-react';

import Sparkline from './Sparkline';

const TONES = {
    bookings: 'blue',
    occupancy: 'green',
    sessions: 'slate',
    waitlist: 'red',
};

export default function MetricRow({ metrics = [] }) {
    if (metrics.length === 0) {
        return null;
    }

    return (
        <section className="sch-metric-row" aria-label="Timetable figures">
            {metrics.map((metric) => {
                const Arrow = metric.change?.direction === 'down' ? ArrowDownRight : ArrowUpRight;

                return (
                    <article className="sch-metric" key={metric.id}>
                        <span className="sch-metric-label">{metric.label}</span>
                        <span className="sch-metric-window">{metric.window}</span>
                        <span className="sch-metric-figure">
                            <span className="sch-metric-value">{metric.value}</span>
                            {metric.change && (
                                <span className="sch-metric-change" data-direction={metric.change.direction}>
                                    {metric.change.direction !== 'flat' && <Arrow size={12} aria-hidden="true" />}
                                    {metric.change.label}
                                </span>
                            )}
                        </span>
                        <span className="sch-metric-foot">{metric.foot}</span>
                        <Sparkline points={metric.series} tone={TONES[metric.id] ?? 'blue'} />
                    </article>
                );
            })}
        </section>
    );
}
