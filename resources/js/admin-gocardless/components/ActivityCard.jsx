import React from 'react';
import { AlertOctagon, ArrowRightCircle, Banknote, CheckCircle2, History, Settings2, Unplug } from 'lucide-react';
import { timeAgo } from '../lib/format';

const TYPE_META = {
    connected: { className: 'is-green', icon: <CheckCircle2 size={15} aria-hidden="true" /> },
    started: { className: 'is-blue', icon: <ArrowRightCircle size={15} aria-hidden="true" /> },
    failed: { className: 'is-rose', icon: <AlertOctagon size={15} aria-hidden="true" /> },
    disconnected: { className: 'is-amber', icon: <Unplug size={15} aria-hidden="true" /> },
    settings: { className: 'is-violet', icon: <Settings2 size={15} aria-hidden="true" /> },
    outbound: { className: 'is-blue', icon: <Banknote size={15} aria-hidden="true" /> },
};

const DEFAULT_META = { className: 'is-slate', icon: <History size={15} aria-hidden="true" /> };

export default function ActivityCard({ activity, nowMs }) {
    return (
        <section className="gcp-card gcp-panel">
            <div className="gcp-card-head">
                <div>
                    <h2>
                        <span className="gcp-head-icon"><History size={13} aria-hidden="true" /></span>
                        Recent Partner Activity
                    </h2>
                    <p className="gcp-subtle">OAuth, admin and outbound payment activity on this node.</p>
                </div>
            </div>

            {activity.length === 0 ? (
                <p className="gcp-empty">No partner activity recorded yet.</p>
            ) : (
                <ul className="gcp-events">
                    {activity.map((event) => {
                        const meta = TYPE_META[event.type] ?? DEFAULT_META;

                        return (
                            <li key={event.id} className="gcp-event">
                                <span className={`gcp-event-icon ${meta.className}`}>{meta.icon}</span>
                                <div className="gcp-event-body">
                                    <p className="gcp-event-title">{event.title}</p>
                                    {event.detail ? <p className="gcp-event-detail">{event.detail}</p> : null}
                                </div>
                                <span className="gcp-event-time">{timeAgo(event.occurredAt, nowMs)}</span>
                            </li>
                        );
                    })}
                </ul>
            )}
        </section>
    );
}
