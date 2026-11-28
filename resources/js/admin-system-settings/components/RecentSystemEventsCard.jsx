import React from 'react';

const timeFormatter = new Intl.DateTimeFormat('en-GB', { hour: 'numeric', minute: '2-digit', hour12: true });
const dateFormatter = new Intl.DateTimeFormat('en-GB', { day: 'numeric', month: 'short' });

const sameDay = (a, b) => a.getFullYear() === b.getFullYear()
    && a.getMonth() === b.getMonth()
    && a.getDate() === b.getDate();

export const formatEventTime = (iso) => {
    if (!iso) {
        return '—';
    }

    const date = new Date(iso);
    if (Number.isNaN(date.getTime())) {
        return '—';
    }

    const now = new Date();
    const yesterday = new Date(now);
    yesterday.setDate(now.getDate() - 1);

    const time = timeFormatter.format(date).toUpperCase();

    if (sameDay(date, now)) {
        return `Today, ${time}`;
    }

    if (sameDay(date, yesterday)) {
        return `Yesterday, ${time}`;
    }

    return `${dateFormatter.format(date)}, ${time}`;
};

export function SystemEventRow({ event }) {
    const fullTimestamp = event.createdAt ? new Date(event.createdAt).toLocaleString() : '';

    return (
        <li className="sys-event-row" title={fullTimestamp}>
            <span className={`sys-event-dot is-${event.tone || 'blue'}`} aria-hidden="true" />
            <span className="sys-event-title">{event.title}</span>
            <time className="sys-event-time" dateTime={event.createdAt || undefined} aria-label={fullTimestamp || undefined}>
                {formatEventTime(event.createdAt)}
            </time>
        </li>
    );
}

export default function RecentSystemEventsCard({ events, viewAllUrl }) {
    return (
        <section className="sys-panel" aria-labelledby="sys-events-title">
            <header className="sys-panel-head">
                <div className="sys-panel-title">
                    <h2 id="sys-events-title">Recent System Events</h2>
                </div>
                <a className="sys-view-all" href={viewAllUrl}>View All</a>
            </header>
            {events.length === 0 ? (
                <p className="sys-events-empty">
                    No system events yet. Saving settings and running quick actions will show up here.
                </p>
            ) : (
                <ul className="sys-event-rows">
                    {events.map((event) => (
                        <SystemEventRow key={event.id} event={event} />
                    ))}
                </ul>
            )}
        </section>
    );
}
