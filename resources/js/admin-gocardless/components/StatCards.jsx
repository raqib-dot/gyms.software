import React from 'react';
import { AlertTriangle, Building2, CheckCircle2, Link2, RefreshCw } from 'lucide-react';
import { formatDateTime, formatPct, timeAgo } from '../lib/format';

export default function StatCards({ stats, webhookHealth, nowMs }) {
    if (!stats) {
        return null;
    }

    const lastWebhookRelative = timeAgo(stats.lastWebhookAt, nowMs);

    const cards = [
        {
            key: 'tracked',
            label: 'Tracked Gyms',
            value: stats.trackedGyms,
            hint: 'All gyms with GoCardless records',
            tone: 'blue',
            icon: <Building2 size={18} aria-hidden="true" />,
        },
        {
            key: 'healthy',
            label: 'Healthy',
            value: stats.healthyGyms,
            hint: stats.healthyPct !== null ? `${formatPct(stats.healthyPct)} of tracked` : 'No connections yet',
            tone: 'green',
            icon: <CheckCircle2 size={18} aria-hidden="true" />,
        },
        {
            key: 'attention',
            label: 'Needs Attention',
            value: stats.attentionGyms,
            hint: stats.attentionPct !== null ? `${formatPct(stats.attentionPct)} of tracked` : 'No connections yet',
            tone: 'amber',
            highlight: stats.attentionGyms > 0,
            icon: <AlertTriangle size={18} aria-hidden="true" />,
        },
        {
            key: 'connected',
            label: 'Connected Gyms',
            value: stats.connectedGyms,
            hint: stats.connectedPct !== null ? `${formatPct(stats.connectedPct)} connected` : 'No connections yet',
            tone: 'violet',
            icon: <Link2 size={18} aria-hidden="true" />,
        },
        {
            key: 'webhook',
            label: 'Last Webhook',
            value: lastWebhookRelative ?? 'Never',
            hint: webhookHealth?.status === 'healthy'
                ? 'All recent deliveries verified'
                : (formatDateTime(stats.lastWebhookAt) ?? 'No webhooks recorded on this node'),
            tone: 'slate',
            icon: <RefreshCw size={18} aria-hidden="true" />,
        },
    ];

    return (
        <div className="gcp-stats">
            {cards.map((card) => (
                <div key={card.key} className={`gcp-card gcp-stat${card.highlight ? ' is-highlight' : ''}`}>
                    <div className="gcp-stat-top">
                        <span className={`gcp-stat-icon is-${card.tone}`}>{card.icon}</span>
                        <span className="gcp-stat-label">{card.label}</span>
                    </div>
                    <p className="gcp-stat-value">{card.value}</p>
                    <p className="gcp-stat-hint">{card.hint}</p>
                </div>
            ))}
        </div>
    );
}
