import React from 'react';
import { ArrowRight } from 'lucide-react';
import { Card } from './ui.jsx';

export default function RecentActivityCard({ rows = [], viewAllUrl }) {
    return (
        <Card
            labelId="sov-activity-heading"
            title="Recent activity"
            className="sov-activity-card"
            action={
                viewAllUrl ? (
                    <a className="sov-btn sov-btn-ghost" href={viewAllUrl}>
                        View all <ArrowRight size={14} aria-hidden="true" />
                    </a>
                ) : null
            }
        >
            {rows.length === 0 ? (
                <p className="sov-empty">Nothing has changed yet. Edits to your gym, staff and plans show up here.</p>
            ) : (
                <div className="sov-table-wrap">
                    <table className="sov-table">
                        <thead>
                            <tr>
                                <th scope="col">Activity</th>
                                <th scope="col">Details</th>
                                <th scope="col">By</th>
                                <th scope="col">When</th>
                            </tr>
                        </thead>
                        <tbody>
                            {rows.map((row) => (
                                <tr key={row.id}>
                                    <td className="sov-activity-title">{row.title}</td>
                                    <td className="sov-activity-detail">{row.detail}</td>
                                    <td>
                                        <span className="sov-actor">
                                            <span className="sov-actor-avatar" aria-hidden="true">
                                                {row.actorInitials ?? 'SY'}
                                            </span>
                                            <span className="sov-actor-name">
                                                {row.actor}
                                                {row.actorRole ? <small>{row.actorRole}</small> : null}
                                            </span>
                                        </span>
                                    </td>
                                    <td className="sov-activity-when">{row.atLabel}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
        </Card>
    );
}
