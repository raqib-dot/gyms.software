import React from 'react';
import { formatNumber, percentOf } from '../formatters';
import { IconAlertTriangle, IconBox, IconCheck, IconPlayCircle } from './icons';

export default function StatCards({ stats }) {
    const total = stats?.total ?? 0;
    const cards = [
        {
            key: 'total',
            label: 'Total Launches',
            value: total,
            hint: 'All time',
            tone: 'violet',
            icon: <IconBox />,
        },
        {
            key: 'running',
            label: 'Running',
            value: stats?.running ?? 0,
            hint: stats?.queued
                ? `${percentOf(stats.running, total)}% of total · ${formatNumber(stats.queued)} queued`
                : `${percentOf(stats?.running ?? 0, total)}% of total`,
            tone: 'green',
            icon: <IconPlayCircle />,
        },
        {
            key: 'completed',
            label: 'Completed',
            value: stats?.completed ?? 0,
            hint: `${percentOf(stats?.completed ?? 0, total)}% of total`,
            tone: 'blue',
            icon: <IconCheck />,
        },
        {
            key: 'failed',
            label: 'Failed',
            value: stats?.failed ?? 0,
            hint: `${percentOf(stats?.failed ?? 0, total)}% of total`,
            tone: 'rose',
            icon: <IconAlertTriangle />,
        },
    ];

    return (
        <section className="nl-stat-grid" aria-label="Launch totals">
            {cards.map((card) => (
                <article key={card.key} className={`nl-card nl-stat is-${card.tone}`}>
                    <div className="nl-stat-body">
                        <p className="nl-stat-label">{card.label}</p>
                        <p className="nl-stat-value">{formatNumber(card.value)}</p>
                        <p className="nl-stat-hint">{card.hint}</p>
                    </div>
                    <span className="nl-stat-icon">{card.icon}</span>
                </article>
            ))}
        </section>
    );
}
