import React from 'react';

import SessionBlock from './SessionBlock';

const WEEKDAYS = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];

/** Sessions listed inside one month cell before it says how many are left. */
const PER_CELL = 3;

const chunk = (items, size) => {
    const rows = [];

    for (let index = 0; index < items.length; index += size) {
        rows.push(items.slice(index, index + size));
    }

    return rows;
};

export default function MonthGrid({ days = [], sessions = [], dayUrl }) {
    const byDate = new Map();
    sessions.forEach((session) => {
        const bucket = byDate.get(session.date);

        if (bucket) {
            bucket.push(session);
        } else {
            byDate.set(session.date, [session]);
        }
    });

    return (
        <div className="sch-month">
            <div className="sch-month-head">
                {WEEKDAYS.map((day) => <span key={day}>{day}</span>)}
            </div>

            {chunk(days, 7).map((week) => (
                <div className="sch-month-week" key={week[0].date}>
                    {week.map((day) => {
                        const cell = byDate.get(day.date) ?? [];
                        const rest = cell.length - PER_CELL;

                        return (
                            <div
                                className="sch-month-cell"
                                key={day.date}
                                data-today={day.is_today ? 'true' : 'false'}
                                data-outside={day.is_outside ? 'true' : 'false'}
                            >
                                <span className="sch-month-date">{day.day}</span>
                                {cell.slice(0, PER_CELL).map((session) => (
                                    <SessionBlock session={session} key={session.id} compact />
                                ))}
                                {rest > 0 && (
                                    <a className="sch-month-more" href={dayUrl(day.date)}>
                                        +{rest} more
                                    </a>
                                )}
                            </div>
                        );
                    })}
                </div>
            ))}
        </div>
    );
}
