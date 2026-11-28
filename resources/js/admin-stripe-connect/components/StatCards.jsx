import React from 'react';
import { AlertTriangle, Building2, CheckCircle2, Clock, TrendingUp, Users } from 'lucide-react';
import { formatDateTime, formatPct, timeAgo } from '../lib/format';

export default function StatCards({ stats, nowMs }) {
    if (!stats) {
        return null;
    }

    const oauthRate = formatPct(stats.oauth?.successRate);
    const lastSyncRelative = timeAgo(stats.lastSyncAt, nowMs);

    const cards = [
        {
            key: 'tracked',
            label: 'Tracked Gyms',
            value: stats.trackedGyms,
            hint: 'Gyms with Stripe records',
            tone: 'blue',
            icon: <Building2 size={18} aria-hidden="true" />,
        },
        {
            key: 'healthy',
            label: 'Healthy Connections',
            value: stats.healthyGyms,
            hint: stats.healthyPct !== null ? `${formatPct(stats.healthyPct)} healthy` : 'No connections yet',
            tone: 'green',
            icon: <CheckCircle2 size={18} aria-hidden="true" />,
        },
        {
            key: 'attention',
            label: 'Needs Attention',
            value: stats.attentionGyms,
            hint: stats.attentionPct !== null ? `${formatPct(stats.attentionPct)} attention needed` : 'No connections yet',
            tone: 'amber',
            highlight: stats.attentionGyms > 0,
            icon: <AlertTriangle size={18} aria-hidden="true" />,
        },
        {
            key: 'connected',
            label: 'Connected Gyms',
            value: stats.connectedGyms,
            hint: 'Stripe connected',
            tone: 'violet',
            icon: <Users size={18} aria-hidden="true" />,
        },
        {
            key: 'oauth',
            label: 'OAuth Success Rate',
            value: oauthRate ?? '—',
            hint: oauthRate
                ? `Last ${stats.oauth?.windowDays ?? 30} days`
                : 'No OAuth attempts on this node yet',
            tone: 'blue',
            icon: <TrendingUp size={18} aria-hidden="true" />,
        },
        {
            key: 'lastSync',
            label: 'Last Sync',
            value: lastSyncRelative ?? 'Never',
            hint: formatDateTime(stats.lastSyncAt) ?? 'No verified connections yet',
            tone: 'slate',
            icon: <Clock size={18} aria-hidden="true" />,
        },
    ];

    return (
        <div className="spc-stats">
            {cards.map((card) => (
                <div key={card.key} className={`spc-card spc-stat${card.highlight ? ' is-highlight' : ''}`}>
                    <div className="spc-stat-top">
                        <span className={`spc-stat-icon is-${card.tone}`}>{card.icon}</span>
                        <span className="spc-stat-label">{card.label}</span>
                    </div>
                    <p className="spc-stat-value">{card.value}</p>
                    <p className="spc-stat-hint">{card.hint}</p>
                </div>
            ))}
        </div>
    );
}
