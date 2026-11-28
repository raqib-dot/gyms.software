import React from 'react';
import { AlertTriangle, Info, ShieldAlert } from 'lucide-react';
import { Badge, Card } from './ui.jsx';

const SEVERITY = {
    critical: { tone: 'red', label: 'Critical', Icon: ShieldAlert },
    warning: { tone: 'amber', label: 'Warning', Icon: AlertTriangle },
    info: { tone: 'blue', label: 'Info', Icon: Info },
};

/**
 * Doors that did not open, entries that were turned away, and changes made on
 * this page — newest first.
 */
export default function EventsCard({ events = [], monitoringUrl }) {
    return (
        <Card
            id="ga-events"
            title="Recent access events"
            description="Failed entries, turnstile problems and edits to these settings."
            action={<a className="ga-link" href={monitoringUrl}>See live entries</a>}
        >
            {events.length === 0 ? (
                <p className="ga-empty">Nothing in the last seven days.</p>
            ) : (
                <div className="ga-table-scroll">
                    <table className="ga-table">
                        <thead>
                            <tr>
                                <th scope="col">Time</th>
                                <th scope="col">Event</th>
                                <th scope="col">Where</th>
                                <th scope="col">Details</th>
                                <th scope="col">Severity</th>
                            </tr>
                        </thead>
                        <tbody>
                            {events.map((event, index) => {
                                const severity = SEVERITY[event.severity] ?? SEVERITY.info;
                                const { Icon } = severity;

                                return (
                                    <tr key={`${event.when.iso ?? index}-${index}`}>
                                        <td>
                                            <span className="ga-row-name">{event.when.short}</span>
                                            <span className="ga-row-sub">{event.when.long}</span>
                                        </td>
                                        <td>
                                            <span className="ga-row-event">
                                                <Icon size={14} className={`ga-sev is-${severity.tone}`} aria-hidden="true" />
                                                {event.event}
                                            </span>
                                        </td>
                                        <td>{event.source}</td>
                                        <td className="ga-cell-detail">{event.detail}</td>
                                        <td><Badge tone={severity.tone}>{severity.label}</Badge></td>
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table>
                </div>
            )}
        </Card>
    );
}
