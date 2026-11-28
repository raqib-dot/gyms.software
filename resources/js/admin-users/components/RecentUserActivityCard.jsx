import React from 'react';
import { Activity, ExternalLink } from 'lucide-react';

function initials(name = 'System') {
    return name
        .split(/\s+/)
        .filter(Boolean)
        .slice(0, 2)
        .map((part) => part[0])
        .join('')
        .toUpperCase() || 'S';
}

export default function RecentUserActivityCard({ items, activityUrl = '/super-admin/activity' }) {
    const rows = Array.isArray(items) ? items : [];

    return (
        <section className="aus-panel aus-activity-panel">
            <header>
                <h2>Recent User Activity</h2>
                <a href={activityUrl} className="aus-mini-button">
                    <span>View All</span>
                    <ExternalLink size={13} aria-hidden="true" />
                </a>
            </header>
            {rows.length === 0 ? (
                <div className="aus-card-empty">
                    <Activity size={18} aria-hidden="true" />
                    <span>No recent user activity.</span>
                </div>
            ) : (
                <div className="aus-activity-list">
                    {rows.map((item) => (
                        <article className={`aus-activity is-${item.type || 'updated'}`} key={item.id}>
                            <span className="aus-avatar is-small tone-blue">{initials(item.actor?.name || item.target_user?.name)}</span>
                            <div>
                                <strong>{item.title}</strong>
                                <small>{item.actor?.name || 'System'} - {item.relative_time || 'Just now'}</small>
                            </div>
                        </article>
                    ))}
                </div>
            )}
        </section>
    );
}
