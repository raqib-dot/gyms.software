import React from 'react';
import { CheckCircle2 } from 'lucide-react';

export default function AddonRecentStripeEvents({ events }) {
    return (
        <section className="adm-addons-side-panel">
            <header><h2>Recent Stripe Events</h2></header>
            {events.length === 0 ? (
                <div className="adm-addons-empty">
                    <p>No Stripe events loaded yet.</p>
                    <span>Stripe event history can be wired from webhooks later.</span>
                </div>
            ) : (
                <div className="adm-addons-events">
                    {events.map((event) => (
                        <div key={`${event.label}-${event.time}`}>
                            <CheckCircle2 size={15} aria-hidden="true" />
                            <span>{event.label}</span>
                            <time>{event.time}</time>
                        </div>
                    ))}
                </div>
            )}
        </section>
    );
}
