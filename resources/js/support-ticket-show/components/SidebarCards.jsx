import React from 'react';
import { Card, Chip } from './bits';

export function DetailsCard({ details }) {
    return (
        <Card title="Ticket details" flush>
            <dl className="sts-details">
                {details.map((row) => (
                    <div className="sts-details-row" key={row.label}>
                        <dt>{row.label}</dt>
                        <dd>
                            {row.badge
                                ? <Chip tone={row.badge.tone}>{row.badge.label}</Chip>
                                : (row.value ?? '—')}
                        </dd>
                    </div>
                ))}
            </dl>
        </Card>
    );
}

export function ActivityCard({ activity }) {
    if (activity.length === 0) {
        return null;
    }

    return (
        <Card title="Recent activity">
            <div className="sts-activity">
                {activity.map((event) => (
                    <div className="sts-activity-item" key={event.key}>
                        <span className="sts-activity-dot" data-tone={event.tone} aria-hidden="true" />
                        <div>
                            <p className="sts-activity-title">{event.title}</p>
                            <p className="sts-activity-meta">
                                {event.when}
                                {event.by ? ` · ${event.by}` : ''}
                            </p>
                        </div>
                    </div>
                ))}
            </div>
        </Card>
    );
}

export function OtherTicketsCard({ tickets, indexUrl }) {
    return (
        <Card title="Your other open tickets" flush>
            {tickets.length === 0 ? (
                <p className="sts-other-empty">No other open tickets — everything else is resolved.</p>
            ) : (
                <div className="sts-other-list">
                    {tickets.map((ticket) => (
                        <a className="sts-other-ticket" href={ticket.url} key={ticket.id}>
                            <span className="sts-other-ticket-top">
                                <p className="sts-other-ticket-subject">{ticket.subject}</p>
                                <Chip tone={ticket.priority.tone}>{ticket.priority.label}</Chip>
                            </span>
                            <p className="sts-other-ticket-meta">
                                {ticket.reference}
                                {ticket.updated_relative ? ` · updated ${ticket.updated_relative}` : ''}
                            </p>
                        </a>
                    ))}
                </div>
            )}
            <div className="sts-card-body" style={{ paddingTop: 10, paddingBottom: 12 }}>
                <a href={indexUrl} className="sts-button" style={{ width: '100%', justifyContent: 'center' }}>
                    View all tickets
                </a>
            </div>
        </Card>
    );
}
