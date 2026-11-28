import React, { useEffect, useRef, useState } from 'react';
import { Calendar, CalendarRange, ExternalLink, Eye, MoreVertical } from 'lucide-react';
import { Avatar, Badge } from './bits';

const progressTone = (percent) => {
    if (percent === null || percent === undefined) {
        return 'blue';
    }
    if (percent >= 100) {
        return 'red';
    }
    if (percent >= 85) {
        return 'amber';
    }
    return 'green';
};

function RowMenu({ session }) {
    const [open, setOpen] = useState(false);
    const menuRef = useRef(null);

    useEffect(() => {
        if (!open) {
            return undefined;
        }

        const onPointerDown = (event) => {
            if (!menuRef.current?.contains(event.target)) {
                setOpen(false);
            }
        };
        const onKey = (event) => {
            if (event.key === 'Escape') {
                setOpen(false);
            }
        };

        document.addEventListener('mousedown', onPointerDown);
        document.addEventListener('keydown', onKey);
        return () => {
            document.removeEventListener('mousedown', onPointerDown);
            document.removeEventListener('keydown', onKey);
        };
    }, [open]);

    return (
        <div className="csd-row-menu" ref={menuRef}>
            <button
                type="button"
                className="csd-row-menu-trigger"
                aria-haspopup="menu"
                aria-expanded={open}
                aria-label={`Actions for the session on ${session.dateLabel}`}
                onClick={() => setOpen((current) => !current)}
            >
                <MoreVertical size={15} aria-hidden="true" />
            </button>
            {open && (
                <div className="csd-row-menu-list" role="menu">
                    <a role="menuitem" href={session.url}>
                        <Eye size={14} aria-hidden="true" />
                        View session details
                    </a>
                    <a role="menuitem" href={session.timetableUrl}>
                        <CalendarRange size={14} aria-hidden="true" />
                        Open week in timetable
                    </a>
                </div>
            )}
        </div>
    );
}

export default function SessionsTable({ sessions, urls }) {
    return (
        <section className="csd-card">
            <div className="csd-card-head">
                <div style={{ minWidth: 0 }}>
                    <h2>Upcoming Sessions</h2>
                    <p className="csd-card-head-sub">Next scheduled sessions for this class.</p>
                </div>
                <a className="csd-button" href={urls.timetable} style={{ marginLeft: 'auto' }}>
                    <ExternalLink size={14} aria-hidden="true" />
                    View Full Timetable
                </a>
            </div>
            <div className="csd-card-body" data-flush="true">
                <div className="csd-table-scroll">
                    <table className="csd-table">
                        <thead>
                            <tr>
                                <th>Date</th>
                                <th>Start</th>
                                <th>End</th>
                                <th>Trainer</th>
                                <th>Studio</th>
                                <th>Capacity</th>
                                <th>Bookings</th>
                                <th>Waitlist</th>
                                <th>Status</th>
                                <th aria-label="Actions" />
                            </tr>
                        </thead>
                        <tbody>
                            {sessions.length === 0 && (
                                <tr>
                                    <td className="csd-table-empty" colSpan={10}>
                                        No upcoming sessions yet. Use{' '}
                                        <a href={urls.scheduleCreate} style={{ color: 'var(--csd-blue)' }}>Schedule a Session</a>{' '}
                                        to add one.
                                    </td>
                                </tr>
                            )}
                            {sessions.map((session) => (
                                <tr key={session.id}>
                                    <td>
                                        <a className="csd-cell-date" href={session.url} style={{ color: 'inherit', textDecoration: 'none' }}>
                                            <Calendar size={14} aria-hidden="true" />
                                            {session.dateLabel}
                                        </a>
                                    </td>
                                    <td>{session.startLabel}</td>
                                    <td>{session.endLabel}</td>
                                    <td>
                                        {session.trainer ? (
                                            <span className="csd-person">
                                                <Avatar person={session.trainer} />
                                                {session.trainer.name}
                                            </span>
                                        ) : (
                                            <span style={{ color: 'var(--csd-faint)' }}>Unassigned</span>
                                        )}
                                    </td>
                                    <td>{session.studio || '—'}</td>
                                    <td>{session.capacity || '—'}</td>
                                    <td className="csd-bookings-cell">
                                        <span className="csd-bookings-label">
                                            {session.booked}
                                            {session.percent !== null && (
                                                <span className="csd-bookings-pct"> ({session.percent}%)</span>
                                            )}
                                        </span>
                                        {session.percent !== null && (
                                            <div className="csd-progress" role="presentation">
                                                <div
                                                    className="csd-progress-fill"
                                                    data-tone={progressTone(session.percent)}
                                                    style={{ width: `${Math.min(session.percent, 100)}%` }}
                                                />
                                            </div>
                                        )}
                                    </td>
                                    <td>{session.waitlist}</td>
                                    <td>
                                        <Badge tone={session.statusTone}>{session.statusLabel}</Badge>
                                    </td>
                                    <td style={{ textAlign: 'right' }}>
                                        <RowMenu session={session} />
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </div>
        </section>
    );
}
