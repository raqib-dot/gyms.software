import React from 'react';
import { Badge, Card, ProviderMark } from './ui.jsx';

/**
 * What the providers have told us about payments, and what staff have changed
 * on this page, newest first.
 */
export default function ProviderEventsCard({ events = [], ledgerUrl }) {
    return (
        <Card
            id="gb-events"
            title="Provider events and changes"
            description="Webhooks from your payment providers, and edits made to the settings on this page."
            action={<a className="gb-link" href={ledgerUrl}>View all logs</a>}
        >
            {events.length === 0 ? (
                <p className="gb-empty">
                    Nothing yet. Provider webhooks appear here once a payment settles, and your own changes appear as soon as you save.
                </p>
            ) : (
                <div className="gb-table-scroll">
                    <table className="gb-table">
                        <thead>
                            <tr>
                                <th scope="col">Date and time</th>
                                <th scope="col">Event</th>
                                <th scope="col">Source</th>
                                <th scope="col">Details</th>
                                <th scope="col">Status</th>
                                <th scope="col">By</th>
                            </tr>
                        </thead>
                        <tbody>
                            {events.map((event, index) => (
                                <tr key={`${event.when}-${index}`}>
                                    <td>{event.when}</td>
                                    <td>{event.event}</td>
                                    <td>
                                        <span className="gb-table-provider">
                                            <ProviderMark provider={event.provider} size="sm" />
                                            {event.providerLabel}
                                        </span>
                                    </td>
                                    <td>{event.detail}</td>
                                    <td><Badge tone={event.tone}>{event.status}</Badge></td>
                                    <td>{event.by}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
        </Card>
    );
}
