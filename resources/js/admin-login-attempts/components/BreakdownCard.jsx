import React, { useState } from 'react';
import { formatNumber } from '../formatters';

const SEGMENTS = [
    { key: 'success', label: 'Successful' },
    { key: 'failed', label: 'Failed' },
    { key: 'blocked', label: 'Blocked' },
];

const SIZE = 168;
const STROKE = 26;
const RADIUS = (SIZE - STROKE) / 2;
const CIRCUMFERENCE = 2 * Math.PI * RADIUS;
const GAP = 2.5;

export default function BreakdownCard({ trend }) {
    const [hovered, setHovered] = useState(null);
    const totals = trend?.totals ?? {};
    const total = trend?.total ?? 0;

    const visible = SEGMENTS.filter((segment) => (totals[segment.key] ?? 0) > 0);
    let offset = 0;
    const arcs = visible.map((segment) => {
        const value = totals[segment.key] ?? 0;
        const length = total > 0 ? (value / total) * CIRCUMFERENCE : 0;
        // Trim a little from each arc so segments read as separate marks.
        const gap = visible.length > 1 ? GAP : 0;
        const arc = {
            ...segment,
            value,
            share: total > 0 ? (value / total) * 100 : 0,
            dasharray: `${Math.max(0, length - gap).toFixed(2)} ${(CIRCUMFERENCE - Math.max(0, length - gap)).toFixed(2)}`,
            dashoffset: (-offset).toFixed(2),
        };
        offset += length;
        return arc;
    });

    return (
        <section className="la-card la-panel la-breakdown">
            <div className="la-card-head">
                <h2>Attempt breakdown</h2>
                <span className="la-head-hint">Last {trend?.days ?? 7} days</span>
            </div>

            <div className="la-donut-wrap">
                <svg
                    viewBox={`0 0 ${SIZE} ${SIZE}`}
                    className="la-donut"
                    role="img"
                    aria-label={`Attempt outcomes for the last ${trend?.days ?? 7} days`}
                >
                    <circle className="la-donut-track" cx={SIZE / 2} cy={SIZE / 2} r={RADIUS} strokeWidth={STROKE} fill="none" />
                    {arcs.map((arc) => (
                        <circle
                            key={arc.key}
                            className={`la-donut-arc is-${arc.key}${hovered && hovered !== arc.key ? ' is-dimmed' : ''}`}
                            cx={SIZE / 2}
                            cy={SIZE / 2}
                            r={RADIUS}
                            strokeWidth={hovered === arc.key ? STROKE + 4 : STROKE}
                            fill="none"
                            strokeDasharray={arc.dasharray}
                            strokeDashoffset={arc.dashoffset}
                            transform={`rotate(-90 ${SIZE / 2} ${SIZE / 2})`}
                            onMouseEnter={() => setHovered(arc.key)}
                            onMouseLeave={() => setHovered(null)}
                        />
                    ))}
                    <text className="la-donut-total" x={SIZE / 2} y={SIZE / 2 - 4} textAnchor="middle">
                        {formatNumber(total)}
                    </text>
                    <text className="la-donut-caption" x={SIZE / 2} y={SIZE / 2 + 16} textAnchor="middle">
                        Total
                    </text>
                </svg>

                <div className="la-donut-legend">
                    {SEGMENTS.map((segment) => {
                        const value = totals[segment.key] ?? 0;
                        const share = total > 0 ? ((value / total) * 100).toFixed(1) : '0.0';
                        return (
                            <p
                                key={segment.key}
                                className={`la-tooltip-row${hovered && hovered !== segment.key ? ' is-dimmed' : ''}`}
                                onMouseEnter={() => setHovered(segment.key)}
                                onMouseLeave={() => setHovered(null)}
                            >
                                <span className={`la-swatch is-${segment.key}`} aria-hidden="true" />
                                {segment.label}
                                <strong>{formatNumber(value)} ({share}%)</strong>
                            </p>
                        );
                    })}
                </div>
            </div>
        </section>
    );
}
