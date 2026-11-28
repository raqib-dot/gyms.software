import React from 'react';
import { ArrowRight } from 'lucide-react';
import { Card, ProviderMark } from './ui.jsx';

export default function RecentActivityCard({ activity = [], ledgerUrl }) {
    return (
        <Card
            id="gb-activity"
            title="Recent payments"
            action={<a className="gb-link" href={ledgerUrl}>View all</a>}
        >
            {activity.length === 0 ? (
                <p className="gb-empty">No payments yet. They show up here as soon as the first one goes through.</p>
            ) : (
                <ul className="gb-activity">
                    {activity.map((row) => (
                        <li key={row.id}>
                            <a href={row.url}>
                                <ProviderMark provider={row.provider} size="sm" />
                                <span className="gb-activity-text">
                                    <strong>{row.providerLabel}</strong>
                                    <span className={`gb-activity-status is-${row.tone}`}>{row.status}</span>
                                </span>
                                <span className="gb-activity-meta">
                                    <strong>{row.amount}</strong>
                                    <span>{row.when}</span>
                                </span>
                            </a>
                        </li>
                    ))}
                </ul>
            )}

            <a className="gb-activity-more" href={ledgerUrl}>
                View all payments
                <ArrowRight size={14} aria-hidden="true" />
            </a>
        </Card>
    );
}
