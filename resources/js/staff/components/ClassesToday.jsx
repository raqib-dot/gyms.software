import React from 'react';

/**
 * Every class on today's schedule and who is taking it. Rows with no trainer
 * are the ones that still need someone.
 */
export default function ClassesToday({ classes, scheduleUrl }) {
    if (!classes) {
        return null;
    }

    return (
        <section className="stf-panel stf-coverage">
            <header className="stf-panel-head">
                <div>
                    <h2>Classes today</h2>
                    <p>
                        {classes.total === 0
                            ? 'Nothing on the schedule today.'
                            : `${classes.total} on the schedule${classes.unassigned > 0 ? `, ${classes.unassigned} with no trainer` : ''}.`}
                    </p>
                </div>
                {scheduleUrl && (
                    <a className="stf-button stf-button-secondary" href={scheduleUrl}>Open schedule</a>
                )}
            </header>

            {classes.sessions.length > 0 && (
                <div className="stf-coverage-grid">
                    {classes.sessions.map((session) => {
                        const capacity = session.capacity > 0 ? session.capacity : null;
                        const fill = capacity ? Math.min(100, Math.round((session.booked / capacity) * 100)) : 0;

                        return (
                            <article className="stf-coverage-card" key={session.id} data-unassigned={session.trainer ? 'false' : 'true'}>
                                <div className="stf-coverage-top">
                                    <span className="stf-strong">{session.name}</span>
                                    <span className="stf-quiet">{session.time_label}</span>
                                </div>
                                <p className="stf-coverage-trainer">
                                    {session.trainer ?? 'No trainer assigned'}
                                </p>
                                <div className="stf-meter" role="img" aria-label={capacity ? `${session.booked} of ${capacity} booked` : `${session.booked} booked`}>
                                    <span style={{ width: `${fill}%` }} />
                                </div>
                                <p className="stf-quiet">
                                    {capacity ? `${session.booked}/${capacity} booked` : `${session.booked} booked`}
                                </p>
                            </article>
                        );
                    })}
                </div>
            )}
        </section>
    );
}
