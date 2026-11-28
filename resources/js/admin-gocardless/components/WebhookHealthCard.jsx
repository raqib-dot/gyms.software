import React from 'react';
import { Activity } from 'lucide-react';
import { formatPct, timeAgo } from '../lib/format';

const eventPill = (event) => {
    if (event.verificationStatus === 'verified') {
        return { className: 'is-green', label: `${event.responseStatus || 200} OK` };
    }
    if (event.verificationStatus === 'invalid_signature') {
        return { className: 'is-rose', label: `${event.responseStatus || 401} Invalid` };
    }
    return { className: 'is-amber', label: `${event.responseStatus || 500} Failed` };
};

export default function WebhookHealthCard({ health, events, webhooksUrl, nowMs }) {
    return (
        <section className="gcp-card gcp-panel">
            <div className="gcp-card-head">
                <div>
                    <h2>
                        <span className="gcp-head-icon"><Activity size={13} aria-hidden="true" /></span>
                        Webhook Health
                    </h2>
                    <p className="gcp-subtle">GoCardless webhook deliveries recorded on this node (last 24 hours).</p>
                </div>
            </div>

            <div className="gcp-health-stats">
                <div>
                    <p className="gcp-health-label">Delivery Success (24h)</p>
                    <p className={`gcp-health-value${health?.successRate === 100 ? ' is-green' : ''}`}>
                        {formatPct(health?.successRate) ?? '—'}
                    </p>
                </div>
                <div>
                    <p className="gcp-health-label">Invalid Signatures (24h)</p>
                    <p className={`gcp-health-value${health?.invalidSignatures ? ' is-rose' : ''}`}>
                        {health?.total ? health.invalidSignatures : '—'}
                    </p>
                </div>
                <div>
                    <p className="gcp-health-label">Failed Events (24h)</p>
                    <p className={`gcp-health-value${health?.processingFailed ? ' is-rose' : ''}`}>
                        {health?.total ? health.processingFailed + health.missingSecret + health.otherErrors : '—'}
                    </p>
                </div>
                <div>
                    <p className="gcp-health-label">Avg Response Time</p>
                    <p className="gcp-health-value">
                        {health?.avgResponseMs !== null && health?.avgResponseMs !== undefined ? `${health.avgResponseMs}ms` : '—'}
                    </p>
                </div>
            </div>

            <p className="gcp-health-events-title">Recent Events</p>
            {events.length === 0 ? (
                <p className="gcp-empty">No webhook deliveries recorded on this node yet.</p>
            ) : (
                <ul className="gcp-health-events">
                    {events.map((event) => {
                        const pill = eventPill(event);

                        return (
                            <li key={event.id} className="gcp-health-event">
                                <span className="gcp-health-event-name">
                                    {event.eventTypes.length ? event.eventTypes.join(', ') : 'Webhook delivery'}
                                </span>
                                <span className="gcp-health-event-time">{timeAgo(event.occurredAt, nowMs) ?? '—'}</span>
                                <span className={`gcp-pill ${pill.className}`}>{pill.label}</span>
                                <span className="gcp-health-event-ms">{event.durationMs ? `${event.durationMs}ms` : '—'}</span>
                            </li>
                        );
                    })}
                </ul>
            )}

            <a className="gcp-btn is-block" href={webhooksUrl}>View all webhook events</a>
        </section>
    );
}
