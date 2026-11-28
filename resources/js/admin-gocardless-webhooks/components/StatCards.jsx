import React from 'react';
import { AlertTriangle, Clock, ShieldCheck, ShieldX, TrendingUp } from 'lucide-react';
import { timeAgo } from '../../admin-gocardless/lib/format';

export default function StatCards({ health, nowMs }) {
    const lastVerifiedRelative = timeAgo(health?.lastVerifiedAt, nowMs);

    const cards = [
        {
            key: 'total',
            label: 'Total (24h)',
            value: health?.total ?? 0,
            hint: 'All deliveries',
            tone: 'blue',
            icon: <TrendingUp size={18} aria-hidden="true" />,
        },
        {
            key: 'verified',
            label: 'Verified',
            value: health?.verified ?? 0,
            hint: 'Valid signatures',
            tone: 'green',
            icon: <ShieldCheck size={18} aria-hidden="true" />,
        },
        {
            key: 'invalid',
            label: 'Invalid Signature',
            value: health?.invalidSignatures ?? 0,
            hint: 'Signature mismatches',
            tone: 'rose',
            highlight: (health?.invalidSignatures ?? 0) > 0,
            icon: <ShieldX size={18} aria-hidden="true" />,
        },
        {
            key: 'failed',
            label: 'Processing Failed',
            value: health?.processingFailed ?? 0,
            hint: 'Handler errors',
            tone: 'amber',
            highlight: (health?.processingFailed ?? 0) > 0,
            icon: <AlertTriangle size={18} aria-hidden="true" />,
        },
        {
            key: 'last-verified',
            label: 'Last Verified',
            value: lastVerifiedRelative ?? 'No verified webhook yet',
            valueSize: lastVerifiedRelative ? 'normal' : 'small',
            hint: null,
            tone: 'slate',
            icon: <Clock size={18} aria-hidden="true" />,
        },
    ];

    return (
        <div className="gcw-stats">
            {cards.map((card) => (
                <div key={card.key} className={`gcw-card gcw-stat${card.highlight ? ' is-highlight' : ''}`}>
                    <div className="gcw-stat-top">
                        <span className={`gcw-stat-icon is-${card.tone}`}>{card.icon}</span>
                        <span className="gcw-stat-label">{card.label}</span>
                    </div>
                    <p className={`gcw-stat-value${card.valueSize === 'small' ? ' is-small' : ''}`}>{card.value}</p>
                    {card.hint ? <p className="gcw-stat-hint">{card.hint}</p> : null}
                </div>
            ))}
        </div>
    );
}
