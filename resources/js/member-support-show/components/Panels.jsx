import React from 'react';
import { Chip } from './bits';

export function ActivityPanel({ activity }) {
    if (activity.length === 0) {
        return <p className="mss-panel-empty">No activity recorded on this case yet.</p>;
    }

    return (
        <ol className="sts-activity mss-activity">
            {activity.map((event) => (
                <li className="sts-activity-item" key={event.key}>
                    <span className="sts-activity-dot" data-tone={event.tone} aria-hidden="true" />
                    <div>
                        <p className="sts-activity-title">{event.title}</p>
                        <p className="sts-activity-meta">
                            {[event.by, event.when].filter(Boolean).join(' · ')}
                        </p>
                    </div>
                </li>
            ))}
        </ol>
    );
}

export function DetailsPanel({ details }) {
    return (
        <dl className="sts-details mss-details">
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
    );
}
