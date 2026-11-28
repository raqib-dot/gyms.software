import React from 'react';
import { AlertOctagon, ArrowRightCircle, CheckCircle2, CreditCard, Unplug, Webhook } from 'lucide-react';
import { timeAgo } from '../lib/format';

const TYPE_META = {
    connected: { className: 'is-green', icon: <CheckCircle2 size={15} aria-hidden="true" /> },
    started: { className: 'is-blue', icon: <ArrowRightCircle size={15} aria-hidden="true" /> },
    webhook: { className: 'is-violet', icon: <Webhook size={15} aria-hidden="true" /> },
    failed: { className: 'is-rose', icon: <AlertOctagon size={15} aria-hidden="true" /> },
    disconnected: { className: 'is-amber', icon: <Unplug size={15} aria-hidden="true" /> },
};

const DEFAULT_META = { className: 'is-slate', icon: <CreditCard size={15} aria-hidden="true" /> };

export default function RecentEventsCard({ events, eventsUrl, nowMs }) {
    return (
        <section className="spc-card spc-panel">
            <div className="spc-card-head">
                <div>
                    <h2>Recent Partner Events</h2>
                    <p className="spc-subtle">OAuth, webhook and admin activity on this node.</p>
                </div>
            </div>

            {events.length === 0 ? (
                <p className="spc-empty">No partner events recorded yet.</p>
            ) : (
                <ul className="spc-events">
                    {events.map((event) => {
                        const meta = TYPE_META[event.type] ?? DEFAULT_META;

                        return (
                            <li key={event.id} className="spc-event">
                                <span className={`spc-event-icon ${meta.className}`}>{meta.icon}</span>
                                <div className="spc-event-body">
                                    <p className="spc-event-title">{event.title}</p>
                                    {event.detail ? <p className="spc-event-detail">{event.detail}</p> : null}
                                </div>
                                <span className="spc-event-time">{timeAgo(event.occurredAt, nowMs)}</span>
                            </li>
                        );
                    })}
                </ul>
            )}

            <a className="spc-btn is-block" href={eventsUrl}>View All Events</a>
        </section>
    );
}
