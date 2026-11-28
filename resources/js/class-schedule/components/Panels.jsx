import React from 'react';
import { Users } from 'lucide-react';

function Panel({ title, subtitle, action, children }) {
    return (
        <section className="sch-panel">
            <header className="sch-panel-head">
                <div>
                    <h2>{title}</h2>
                    {subtitle && <p>{subtitle}</p>}
                </div>
                {action}
            </header>
            {children}
        </section>
    );
}

export function TodaysClasses({ today }) {
    const rows = today?.rows ?? [];
    const hidden = (today?.total ?? 0) - rows.length;

    return (
        <Panel
            title="Today's classes"
            subtitle={today?.date_label}
            action={today?.day_url && <a className="sch-panel-link" href={today.day_url}>View the day</a>}
        >
            {rows.length === 0
                ? <p className="sch-panel-empty">Nothing is running today.</p>
                : (
                    <ul className="sch-list">
                        {rows.map((session) => (
                            <li key={session.id}>
                                <a href={session.url} style={{ '--sch-session-color': session.color }}>
                                    <span className="sch-list-bar" aria-hidden="true" />
                                    <span className="sch-list-body">
                                        <span className="sch-list-name">{session.name}</span>
                                        <span className="sch-list-meta">
                                            {session.trainer_short ?? 'No trainer'} · {session.time_label}
                                        </span>
                                    </span>
                                    <span className="sch-list-right">
                                        <span className="sch-list-count">
                                            <Users size={11} aria-hidden="true" />
                                            {session.capacity > 0
                                                ? `${session.booked}/${session.capacity}`
                                                : session.booked}
                                        </span>
                                        {session.occupancy !== null && (
                                            <span className="sch-list-pill">{session.occupancy}%</span>
                                        )}
                                    </span>
                                </a>
                            </li>
                        ))}
                    </ul>
                )}
            {hidden > 0 && <p className="sch-panel-foot">{hidden} more later today.</p>}
        </Panel>
    );
}

export function UpcomingWaitlist({ rows = [] }) {
    return (
        <Panel title="Upcoming waitlist" subtitle="Members waiting on a seat">
            {rows.length === 0
                ? <p className="sch-panel-empty">Nobody is waiting on a seat.</p>
                : (
                    <ul className="sch-list">
                        {rows.map((row) => (
                            <li key={row.id}>
                                <a href={row.url} style={{ '--sch-session-color': row.color }}>
                                    <span className="sch-list-bar" aria-hidden="true" />
                                    <span className="sch-list-body">
                                        <span className="sch-list-name">{row.name}</span>
                                        <span className="sch-list-meta">
                                            {row.when}
                                            {row.trainer ? ` · ${row.trainer}` : ''}
                                        </span>
                                    </span>
                                    <span className="sch-list-pill" data-tone="warn">
                                        {row.waiting} waiting
                                    </span>
                                </a>
                            </li>
                        ))}
                    </ul>
                )}
        </Panel>
    );
}

export function TopClasses({ rows = [], window: rangeLabel }) {
    return (
        <Panel title="Top performing classes" subtitle={`By average occupancy · ${rangeLabel ?? ''}`.trim()}>
            {rows.length === 0
                ? <p className="sch-panel-empty">No class here has a capacity set, so nothing can be ranked.</p>
                : (
                    <ol className="sch-rank">
                        {rows.map((row, index) => (
                            <li key={row.id}>
                                <span className="sch-rank-index">{index + 1}</span>
                                <span className="sch-rank-body">
                                    <span className="sch-rank-top">
                                        <span className="sch-rank-name">{row.name}</span>
                                        <span className="sch-rank-value">{row.occupancy}%</span>
                                    </span>
                                    <span className="sch-rank-track">
                                        <span
                                            style={{
                                                width: `${Math.min(100, row.occupancy)}%`,
                                                background: row.color,
                                            }}
                                        />
                                    </span>
                                    <span className="sch-rank-foot">
                                        {row.sessions === 1 ? '1 session' : `${row.sessions} sessions`} ·{' '}
                                        {row.booked} booked
                                    </span>
                                </span>
                            </li>
                        ))}
                    </ol>
                )}
        </Panel>
    );
}

export function TrainerWorkload({ rows = [], window: rangeLabel, trainersUrl }) {
    return (
        <Panel
            title="Trainer workload"
            subtitle={rangeLabel}
            action={trainersUrl && <a className="sch-panel-link" href={trainersUrl}>All trainers</a>}
        >
            {rows.length === 0
                ? <p className="sch-panel-empty">No classes to share out here.</p>
                : (
                    <ul className="sch-rank sch-rank-plain">
                        {rows.map((row) => (
                            <li key={row.id}>
                                <span className="sch-rank-body">
                                    <span className="sch-rank-top">
                                        <span className="sch-rank-name" data-muted={row.unassigned ? 'true' : 'false'}>
                                            {row.name}
                                        </span>
                                        <span className="sch-rank-value">
                                            {row.sessions === 1 ? '1 class' : `${row.sessions} classes`}
                                        </span>
                                    </span>
                                    <span className="sch-rank-track">
                                        <span data-unassigned={row.unassigned ? 'true' : 'false'} style={{ width: `${row.share}%` }} />
                                    </span>
                                </span>
                            </li>
                        ))}
                    </ul>
                )}
        </Panel>
    );
}
