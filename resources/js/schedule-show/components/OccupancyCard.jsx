import React from 'react';
import { fmtPercent } from './bits';

const SIZE = 150;
const STROKE = 16;
const RADIUS = (SIZE - STROKE) / 2;
const CIRCUMFERENCE = 2 * Math.PI * RADIUS;

/** Donut of how the session's spots are allocated: booked, waitlisted, still open. */
export default function OccupancyCard({ stats }) {
    const segments = [
        { key: 'confirmed', label: 'Confirmed', count: stats.booked, percent: stats.bookedPercent, color: 'var(--ssd-chart-green)' },
        { key: 'waitlisted', label: 'Waitlisted', count: stats.waitlisted, percent: stats.waitlistedPercent, color: 'var(--ssd-chart-amber)' },
        { key: 'available', label: 'Available', count: stats.available, percent: stats.availablePercent, color: 'var(--ssd-chart-blue)' },
    ];

    // The donut total includes the waitlist, so slices can sum past capacity.
    const total = segments.reduce((sum, segment) => sum + segment.count, 0);
    const drawn = segments.filter((segment) => segment.count > 0);
    const gap = drawn.length > 1 ? 2 : 0;

    let offset = 0;
    const arcs = drawn.map((segment) => {
        const length = Math.max(0, (segment.count / total) * CIRCUMFERENCE - gap);
        const arc = { ...segment, length, offset };
        offset += length + gap;
        return arc;
    });

    return (
        <section className="ssd-card">
            <div className="ssd-card-head">
                <h2>Occupancy</h2>
            </div>
            <div className="ssd-card-body">
                <div className="ssd-donut-wrap">
                    <div className="ssd-donut">
                        <svg viewBox={`0 0 ${SIZE} ${SIZE}`} role="img" aria-label={`Occupancy ${fmtPercent(stats.bookedPercent)} of capacity`}>
                            <circle
                                cx={SIZE / 2}
                                cy={SIZE / 2}
                                r={RADIUS}
                                fill="none"
                                stroke="var(--ssd-slate-soft)"
                                strokeWidth={STROKE}
                            />
                            {arcs.map((arc) => (
                                <circle
                                    key={arc.key}
                                    cx={SIZE / 2}
                                    cy={SIZE / 2}
                                    r={RADIUS}
                                    fill="none"
                                    stroke={arc.color}
                                    strokeWidth={STROKE}
                                    strokeDasharray={`${arc.length} ${CIRCUMFERENCE - arc.length}`}
                                    strokeDashoffset={-arc.offset}
                                    transform={`rotate(-90 ${SIZE / 2} ${SIZE / 2})`}
                                >
                                    <title>{`${arc.label}: ${arc.count} (${fmtPercent(arc.percent)})`}</title>
                                </circle>
                            ))}
                        </svg>
                        <div className="ssd-donut-center">
                            <strong>{fmtPercent(stats.bookedPercent)}</strong>
                            <span>of capacity</span>
                        </div>
                    </div>
                    <div className="ssd-legend">
                        {segments.map((segment) => (
                            <div key={segment.key} className="ssd-legend-row">
                                <span className="ssd-legend-swatch" style={{ background: segment.color }} aria-hidden="true" />
                                {segment.label}
                                <span className="ssd-legend-value">
                                    {segment.count} ({fmtPercent(segment.percent)})
                                </span>
                            </div>
                        ))}
                        <div className="ssd-legend-total">{stats.capacity} total spots</div>
                    </div>
                </div>
            </div>
        </section>
    );
}
