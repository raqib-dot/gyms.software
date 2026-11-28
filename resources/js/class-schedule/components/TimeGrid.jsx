import React from 'react';
import { CalendarPlus } from 'lucide-react';

import SessionBlock from './SessionBlock';

/**
 * The week and day views share this grid — a day is simply the same grid with
 * one column.
 */
export default function TimeGrid({ days = [], timeRows = [], sessions = [], createUrl, canCreate }) {
    if (sessions.length === 0) {
        return (
            <div className="sch-empty">
                <CalendarPlus size={32} aria-hidden="true" />
                <p className="sch-empty-title">Nothing on the timetable here</p>
                <p>Move to another date, or clear the filters if you have narrowed the view.</p>
                {canCreate && createUrl && (
                    <a className="sch-button sch-button-primary" href={createUrl}>Schedule a class</a>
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
        <div className="sch-grid-scroll">
            <div className="sch-grid" style={{ '--sch-columns': days.length }}>
                <div className="sch-grid-head">
                    <div className="sch-grid-corner" />
                    {days.map((day) => (
                        <div
                            className="sch-grid-day"
                            key={day.date}
                            data-today={day.is_today ? 'true' : 'false'}
                            data-weekend={day.is_weekend ? 'true' : 'false'}
                        >
                            <span className="sch-grid-weekday">{day.weekday}</span>
                            <span className="sch-grid-date">{day.day}</span>
                        </div>
                    ))}
                </div>

                {timeRows.map((row) => (
                    <div className="sch-grid-row" key={row.id}>
                        <div className="sch-grid-time">{row.label}</div>
                        {days.map((day) => (
                            <div
                                className="sch-grid-cell"
                                key={day.date}
                                data-today={day.is_today ? 'true' : 'false'}
                            >
                                {(byCell.get(`${day.date}|${row.id}`) ?? []).map((session) => (
                                    <SessionBlock session={session} key={session.id} />
                                ))}
                            </div>
                        ))}
                    </div>
                ))}
            </div>
        </div>
    );
}
