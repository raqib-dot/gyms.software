import React from 'react';
import { CalendarPlus, Users } from 'lucide-react';

function SessionCard({ session }) {
    return (
        <a
            className="cls-session"
            href={session.url}
            data-cancelled={session.is_cancelled ? 'true' : 'false'}
            style={{ '--cls-session-color': session.color }}
        >
            <span className="cls-session-name">
                <span className="cls-dot" aria-hidden="true" />
                {session.name}
            </span>
            <span className="cls-session-trainer">
                {session.trainer ?? 'No trainer assigned'}
                {session.is_substitute && ' (cover)'}
            </span>
            <span className="cls-session-foot">
                <Users size={11} aria-hidden="true" />
                {session.capacity > 0 ? `${session.booked} / ${session.capacity}` : `${session.booked} booked`}
                {session.waitlist > 0 && <span className="cls-session-wait">+{session.waitlist} waiting</span>}
            </span>
            {session.is_cancelled
                ? <span className="cls-session-flag">Cancelled</span>
                : session.occupancy !== null && (
                    <span className="cls-session-bar" data-band={session.band}>
                        <span style={{ width: `${Math.min(100, session.occupancy)}%` }} />
                    </span>
                )}
        </a>
    );
}

export default function WeekCalendar({ days = [], timeRows = [], sessions = [], createUrl, canCreate }) {
    if (timeRows.length === 0) {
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

    const byCell = new Map();
    sessions.forEach((session) => {
        const key = `${session.date}|${session.time_row}`;
        const bucket = byCell.get(key);

        if (bucket) {
            bucket.push(session);
        } else {
            byCell.set(key, [session]);
        }
    });

    return (
        <div className="cls-calendar-scroll">
            <div className="cls-calendar" style={{ '--cls-columns': days.length }}>
                <div className="cls-calendar-head">
                    <div className="cls-calendar-corner">Time</div>
                    {days.map((day) => (
                        <div
                            className="cls-calendar-day"
                            key={day.date}
                            data-today={day.is_today ? 'true' : 'false'}
                            data-weekend={day.is_weekend ? 'true' : 'false'}
                        >
                            <span className="cls-calendar-weekday">{day.weekday}</span>
                            <span className="cls-calendar-date">{day.label}</span>
                        </div>
                    ))}
                </div>

                {timeRows.map((row) => (
                    <div className="cls-calendar-row" key={row.id}>
                        <div className="cls-calendar-time">{row.label}</div>
                        {days.map((day) => {
                            const cell = byCell.get(`${day.date}|${row.id}`) ?? [];

                            return (
                                <div
                                    className="cls-calendar-cell"
                                    key={day.date}
                                    data-today={day.is_today ? 'true' : 'false'}
                                >
                                    {cell.map((session) => (
                                        <SessionCard session={session} key={session.id} />
                                    ))}
                                </div>
                            );
                        })}
                    </div>
                ))}
            </div>
        </div>
    );
}
