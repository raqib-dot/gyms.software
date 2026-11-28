import React from 'react';
import { Rocket, CloudOff } from 'lucide-react';
import { formatDateTime, timeAgo } from '../formatters';

const LAUNCH_TONES = {
    completed: 'is-green',
    succeeded: 'is-green',
    failed: 'is-risk',
    error: 'is-risk',
    pending: 'is-amber',
    running: 'is-blue',
};

export default function ActivityPanel({ launches, incidents, nowMs }) {
    return (
        <div className="srv-activity-grid">
            <section className="srv-card srv-panel">
                <header className="srv-rail-head">
                    <h2>
                        <span className="srv-rail-icon is-blue" aria-hidden="true"><Rocket size={15} /></span>
                        Recent node launches
                    </h2>
                </header>
                {launches.length === 0 ? (
                    <p className="srv-rail-empty">No launches recorded. Provisioned nodes will show their build history here.</p>
                ) : (
                    <div className="srv-table-wrap">
                        <table className="srv-table srv-table-compact">
                            <thead>
                                <tr>
                                    <th>Launch</th>
                                    <th>Status</th>
                                    <th>Step</th>
                                    <th>Progress</th>
                                    <th>Node</th>
                                    <th>Updated</th>
                                </tr>
                            </thead>
                            <tbody>
                                {launches.map((launch) => (
                                    <tr key={launch.id}>
                                        <td><a href={launch.url} className="srv-link">#{launch.id}</a></td>
                                        <td>
                                            <span className={`srv-tag ${LAUNCH_TONES[launch.status] ?? ''}`}>{launch.status}</span>
                                        </td>
                                        <td>{launch.step ?? '—'}</td>
                                        <td>
                                            <div className="srv-progress">
                                                <span className="srv-meter" role="presentation">
                                                    <span style={{ width: `${launch.progressPercent}%` }} />
                                                </span>
                                                <small>{launch.progressPercent}%</small>
                                            </div>
                                        </td>
                                        <td>{launch.node ?? '—'}</td>
                                        <td title={formatDateTime(launch.updatedAt)}>{timeAgo(launch.updatedAt, nowMs) ?? '—'}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </section>

            <section className="srv-card srv-panel">
                <header className="srv-rail-head">
                    <h2>
                        <span className="srv-rail-icon is-amber" aria-hidden="true"><CloudOff size={15} /></span>
                        Outages (last 24h)
                    </h2>
                </header>
                {incidents.length === 0 ? (
                    <p className="srv-rail-empty">No outage windows opened in the last 24 hours.</p>
                ) : (
                    <div className="srv-incident-list">
                        {incidents.map((incident) => (
                            <div className={`srv-incident ${incident.active ? 'is-open' : ''}`} key={incident.id}>
                                <div>
                                    <strong>{incident.node}</strong>
                                    <span>
                                        Started {formatDateTime(incident.startedAt)}
                                        {incident.resolvedAt ? ` · resolved ${formatDateTime(incident.resolvedAt)}` : ''}
                                    </span>
                                </div>
                                <span className={`srv-tag ${incident.active ? 'is-risk' : 'is-green'}`}>
                                    {incident.active ? 'Open' : 'Resolved'}
                                </span>
                            </div>
                        ))}
                    </div>
                )}
            </section>
        </div>
    );
}
