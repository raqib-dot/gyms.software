import React from 'react';
import { CloudOff } from 'lucide-react';
import { formatDateTime, formatDuration } from '../formatters';

export default function IncidentsCard({ incidents }) {
    return (
        <section className="asr-card asr-panel asr-list-card">
            <div className="asr-panel-head">
                <h2>
                    Recent Incidents
                    {incidents.length > 0 && <span className="asr-count-badge">{incidents.length}</span>}
                </h2>
            </div>
            {incidents.length === 0 ? (
                <p className="asr-empty">No outages in the last 7 days.</p>
            ) : (
                <ul className="asr-list">
                    {incidents.slice(0, 6).map((incident) => (
                        <li key={incident.id}>
                            <span className="asr-list-row">
                                <span className={`asr-list-icon sev-${incident.active ? 'critical' : 'resolved'}`} aria-hidden="true">
                                    <CloudOff size={15} />
                                </span>
                                <span className="asr-list-body">
                                    <span className="asr-list-title">
                                        {incident.node} offline
                                        <span className={`asr-pill ${incident.active ? 'asr-state-offline' : 'asr-state-online'}`}>
                                            {incident.active ? 'Open' : 'Resolved'}
                                        </span>
                                    </span>
                                    <span className="asr-list-sub">
                                        {formatDateTime(incident.startedAt)} · {formatDuration(incident.durationSeconds)}
                                    </span>
                                </span>
                            </span>
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}
