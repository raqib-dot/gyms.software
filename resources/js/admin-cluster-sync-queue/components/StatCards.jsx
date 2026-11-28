import React from 'react';
import { formatNumber } from '../../admin-server-nodes/formatters';

const CARDS = [
    {
        key: 'pending',
        label: 'Pending',
        hint: 'Waiting to be processed',
        tone: 'violet',
        icon: (
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
                <circle cx="12" cy="12" r="9" />
                <polyline points="12 7 12 12 15 14" />
            </svg>
        ),
    },
    {
        key: 'retrying',
        label: 'Retrying',
        hint: 'Jobs being retried',
        tone: 'amber',
        icon: (
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
                <path d="M3 12a9 9 0 1 0 2.64-6.36" />
                <polyline points="3 3 3 9 9 9" />
            </svg>
        ),
    },
    {
        key: 'failed',
        label: 'Failed',
        hint: 'Require attention',
        tone: 'rose',
        icon: (
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
                <circle cx="12" cy="12" r="9" />
                <line x1="12" y1="8" x2="12" y2="12" />
                <line x1="12" y1="16" x2="12.01" y2="16" />
            </svg>
        ),
    },
    {
        key: 'delivered',
        label: 'Delivered',
        hint: 'Successfully delivered',
        tone: 'green',
        icon: (
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
                <circle cx="12" cy="12" r="9" />
                <polyline points="8 12 11 15 16 9" />
            </svg>
        ),
    },
];

function Sparkline({ points, tone }) {
    const values = Array.isArray(points) && points.length > 1 ? points : [0, 0];
    const max = Math.max(...values, 1);
    const width = 96;
    const height = 32;
    const step = width / (values.length - 1);
    const path = values
        .map((value, index) => {
            const x = (index * step).toFixed(1);
            const y = (height - 4 - (value / max) * (height - 8)).toFixed(1);
            return `${index === 0 ? 'M' : 'L'}${x},${y}`;
        })
        .join(' ');

    return (
        <svg className={`csq-sparkline is-${tone}`} viewBox={`0 0 ${width} ${height}`} preserveAspectRatio="none" aria-hidden="true">
            <path d={path} fill="none" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" />
        </svg>
    );
}

export default function StatCards({ counts, sparklines }) {
    return (
        <div className="csq-stat-grid">
            {CARDS.map((card) => (
                <section key={card.key} className={`csq-card csq-stat is-${card.tone}`}>
                    <span className="csq-stat-icon" aria-hidden="true">{card.icon}</span>
                    <div className="csq-stat-body">
                        <p className="csq-stat-label">{card.label}</p>
                        <p className="csq-stat-value">{formatNumber(counts?.[card.key] ?? 0)}</p>
                        <p className="csq-stat-hint">{card.hint}</p>
                    </div>
                    <Sparkline points={sparklines?.[card.key]} tone={card.tone} />
                </section>
            ))}
        </div>
    );
}
