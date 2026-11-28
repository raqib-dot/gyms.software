import React from 'react';
import { AlertTriangle, CheckCircle2, CircleDashed } from 'lucide-react';
import { formatPct } from '../lib/format';

const STATUS_META = {
    healthy: {
        icon: <CheckCircle2 size={22} aria-hidden="true" />,
        className: 'is-green',
        title: 'Healthy',
        text: 'All recent deliveries accepted.',
    },
    attention: {
        icon: <AlertTriangle size={22} aria-hidden="true" />,
        className: 'is-amber',
        title: 'Needs attention',
        text: 'Some recent deliveries failed.',
    },
    no_data: {
        icon: <CircleDashed size={22} aria-hidden="true" />,
        className: 'is-slate',
        title: 'No deliveries yet',
        text: 'No Stripe webhooks recorded on this node.',
    },
};

export default function WebhookHealthCard({ health, eventsUrl }) {
    const meta = STATUS_META[health?.status] ?? STATUS_META.no_data;

    return (
        <section className="spc-card spc-panel">
            <div className="spc-card-head">
                <div>
                    <h2>Webhook Health</h2>
                    <p className="spc-subtle">Stripe webhook delivery status.</p>
                </div>
            </div>

            <div className="spc-health-status">
                <span className={`spc-health-icon ${meta.className}`}>{meta.icon}</span>
                <div>
                    <p className={`spc-health-title ${meta.className}`}>{meta.title}</p>
                    <p className="spc-subtle">{meta.text}</p>
                </div>
            </div>

            <div className="spc-health-stats">
                <div>
                    <p className="spc-health-label">Success Rate ({health?.windowDays ?? 7}d)</p>
                    <p className="spc-health-value">{formatPct(health?.successRate) ?? '—'}</p>
                </div>
                <div>
                    <p className="spc-health-label">Failed Events ({health?.windowDays ?? 7}d)</p>
                    <p className="spc-health-value">{health?.total ? health.failed : '—'}</p>
                </div>
                <div>
                    <p className="spc-health-label">Avg Response Time</p>
                    <p className="spc-health-value">{health?.avgResponseMs !== null && health?.avgResponseMs !== undefined ? `${health.avgResponseMs}ms` : '—'}</p>
                </div>
            </div>

            <a className="spc-btn is-block" href={eventsUrl}>View Webhook Logs</a>
        </section>
    );
}
