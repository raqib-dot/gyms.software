import React from 'react';
import { formatNumber } from '../../admin-server-nodes/formatters';

const SEGMENTS = [
    { key: 'pending', label: 'Pending', tone: 'violet' },
    { key: 'retrying', label: 'Retrying', tone: 'amber' },
    { key: 'failed', label: 'Failed', tone: 'rose' },
    { key: 'delivered', label: 'Delivered', tone: 'green' },
];

function Donut({ counts, total }) {
    const radius = 15.9155;
    const circumference = 100;
    let offset = 25; // start at 12 o'clock

    return (
        <svg viewBox="0 0 42 42" className="csq-donut" role="img" aria-label="Queue status breakdown">
            <circle className="csq-donut-track" cx="21" cy="21" r={radius} fill="none" strokeWidth="6" />
            {total > 0 ? SEGMENTS.map((segment) => {
                const value = counts?.[segment.key] ?? 0;
                const share = (value / total) * circumference;
                const circle = value > 0 ? (
                    <circle
                        key={segment.key}
                        className={`csq-donut-seg is-${segment.tone}`}
                        cx="21"
                        cy="21"
                        r={radius}
                        fill="none"
                        strokeWidth="6"
                        strokeDasharray={`${share} ${circumference - share}`}
                        strokeDashoffset={offset}
                    />
                ) : null;
                offset -= share;
                return circle;
            }) : null}
        </svg>
    );
}

export default function QueueOverviewCard({ counts, total }) {
    return (
        <section className="csq-card csq-panel">
            <header className="csq-card-head">
                <h2>Queue Overview</h2>
            </header>
            <div className="csq-overview">
                <Donut counts={counts} total={total} />
                <ul className="csq-legend">
                    {SEGMENTS.map((segment) => {
                        const value = counts?.[segment.key] ?? 0;
                        const pct = total > 0 ? Math.round((value / total) * 100) : 0;
                        return (
                            <li key={segment.key}>
                                <span className={`csq-legend-dot is-${segment.tone}`} aria-hidden="true" />
                                <span className="csq-legend-label">{segment.label}</span>
                                <span className="csq-legend-value">{formatNumber(value)} ({pct}%)</span>
                            </li>
                        );
                    })}
                    <li className="csq-legend-total">
                        <span className="csq-legend-label">Total</span>
                        <span className="csq-legend-value">{formatNumber(total)}</span>
                    </li>
                </ul>
            </div>
        </section>
    );
}
