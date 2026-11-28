import React from 'react';
import { CalendarPlus } from 'lucide-react';

export default function SessionsTable({ sessions = [], createUrl, canCreate }) {
    if (sessions.length === 0) {
        return (
            <div className="cls-empty">
                <CalendarPlus size={34} aria-hidden="true" />
                <p className="cls-empty-title">Nothing on the timetable this week</p>
                <p className="cls-empty-sub">
                    Move to another week, or clear the filters if you have narrowed the view.
                </p>
                {canCreate && createUrl && (
                    <a className="cls-button cls-button-primary" href={createUrl}>Schedule a session</a>
                )}
            </div>
        );
    }

    return (
        <div className="cls-table-scroll">
            <table className="cls-table">
                <thead>
                    <tr>
                        <th scope="col">Class</th>
                        <th scope="col">When</th>
                        <th scope="col">Trainer</th>
                        <th scope="col">Studio</th>
                        <th scope="col">Booked</th>
                        <th scope="col">Occupancy</th>
                        <th scope="col">Status</th>
                    </tr>
                </thead>
                <tbody>
                    {sessions.map((session) => (
                        <tr key={session.id} data-cancelled={session.is_cancelled ? 'true' : 'false'}>
                            <td>
                                <a className="cls-table-name" href={session.url}>
                                    <span className="cls-dot" style={{ '--cls-session-color': session.color }} aria-hidden="true" />
                                    {session.name}
                                </a>
                                {session.category_label && (
                                    <span className="cls-table-sub">{session.category_label}</span>
                                )}
                            </td>
                            <td>
                                {session.start_label}
                                <span className="cls-table-sub">
                                    {session.date}
                                    {session.duration_minutes > 0 && ` · ${session.duration_minutes} min`}
                                </span>
                            </td>
                            <td>{session.trainer ?? <span className="cls-muted">Unassigned</span>}</td>
                            <td>{session.location ?? <span className="cls-muted">—</span>}</td>
                            <td>
                                {session.capacity > 0 ? `${session.booked} / ${session.capacity}` : session.booked}
                                {session.waitlist > 0 && (
                                    <span className="cls-table-sub">{session.waitlist} waiting</span>
                                )}
                            </td>
                            <td>
                                {session.occupancy === null
                                    ? <span className="cls-muted">No capacity set</span>
                                    : (
                                        <span className="cls-meter" data-band={session.band}>
                                            <span className="cls-meter-track">
                                                <span style={{ width: `${Math.min(100, session.occupancy)}%` }} />
                                            </span>
                                            {session.occupancy}%
                                        </span>
                                    )}
                            </td>
                            <td>
                                <span className="cls-pill" data-status={session.status}>{session.status_label}</span>
                            </td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}
