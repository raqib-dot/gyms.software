import React from 'react';
import { AlertTriangle, Bell, CheckCircle2, Clock, Percent } from 'lucide-react';
import { formatPct, timeAgo } from '../lib/format';

export default function StatusStrip({ partner, stats, webhookHealth, nowMs }) {
    const partnerHealthy = Boolean(partner?.isReady);
    const webhookStatus = webhookHealth?.status ?? 'no_data';
    const attention = !partnerHealthy || webhookStatus === 'attention';

    const environmentLabel = {
        sandbox: 'Sandbox',
        live: 'Live',
        mixed: 'Mixed',
    }[stats?.environment] ?? 'None';

    const webhookLabel = {
        healthy: 'Delivering',
        attention: 'Failures detected',
        no_data: 'No deliveries yet',
    }[webhookStatus];

    const lastWebhook = timeAgo(webhookHealth?.lastDeliveredAt, nowMs);
    const successRate = formatPct(webhookHealth?.successRate);

    return (
        <div className={`gcp-strip${attention ? ' is-attention' : ''}`} role="status">
            <span className="gcp-strip-item">
                <span className="gcp-strip-icon">
                    {attention
                        ? <AlertTriangle size={15} aria-hidden="true" />
                        : <CheckCircle2 size={15} aria-hidden="true" />}
                </span>
                Partner Health: <strong>{partnerHealthy ? 'Healthy' : 'Config incomplete'}</strong>
            </span>
            <span className="gcp-strip-item">
                <Bell size={14} aria-hidden="true" />
                Webhook Status: <strong>{webhookLabel}</strong>
                <span
                    className={`gcp-strip-dot${webhookStatus === 'healthy' ? '' : (webhookStatus === 'attention' ? ' is-amber' : ' is-slate')}`}
                    aria-hidden="true"
                />
            </span>
            <span className="gcp-strip-item">
                Environment: <span className="gcp-pill is-blue">{environmentLabel}</span>
            </span>
            <span className="gcp-strip-item">
                <Clock size={14} aria-hidden="true" />
                Last Webhook: <strong>{lastWebhook ?? 'Never'}</strong>
            </span>
            <span className="gcp-strip-item">
                <Percent size={14} aria-hidden="true" />
                Delivery success (24h): <strong>{successRate ?? '—'}</strong>
            </span>
        </div>
    );
}
