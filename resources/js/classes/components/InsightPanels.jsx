import React from 'react';
import { ChartPie, Clock, TrendingUp } from 'lucide-react';

export function WaitlistPanel({ rows = [], scheduleUrl }) {
    return (
        <section className="cls-panel">
            <header className="cls-panel-head">
                <h2><Clock size={15} aria-hidden="true" /> Upcoming waitlist</h2>
            </header>
            {rows.length === 0
                ? <p className="cls-panel-empty">Nobody is waiting on a seat right now.</p>
                : (
                    <ul className="cls-waitlist">
                        {rows.map((row) => (
                            <li key={row.id}>
                                <a href={row.url}>
                                    <span className="cls-dot" style={{ '--cls-session-color': row.color }} aria-hidden="true" />
                                    <span className="cls-waitlist-body">
                                        <span className="cls-waitlist-name">{row.name}</span>
                                        <span className="cls-waitlist-when">
                                            {row.when}
                                            {row.trainer && ` · ${row.trainer}`}
                                        </span>
                                    </span>
                                    <span className="cls-waitlist-count">{row.waiting}</span>
                                </a>
                            </li>
                        ))}
                    </ul>
                )}
            {scheduleUrl && (
                <a className="cls-panel-link" href={scheduleUrl}>Open the schedule</a>
            )}
        </section>
    );
}

export function TopClassesPanel({ rows = [], weekLabel }) {
    return (
        <section className="cls-panel">
            <header className="cls-panel-head">
                <h2><TrendingUp size={15} aria-hidden="true" /> Best attended classes</h2>
                <span className="cls-panel-note">{weekLabel}</span>
            </header>
            {rows.length === 0
                ? <p className="cls-panel-empty">No session this week has a capacity set, so there is nothing to rank.</p>
                : (
                    <ul className="cls-ranked">
                        {rows.map((row) => (
                            <li key={row.id}>
                                <a href={row.url ?? undefined}>
                                    <span className="cls-ranked-top">
                                        <span className="cls-ranked-name">
                                            <span className="cls-dot" style={{ '--cls-session-color': row.color }} aria-hidden="true" />
                                            {row.name}
                                        </span>
                                        <span className="cls-ranked-value">{row.occupancy}%</span>
                                    </span>
                                    <span className="cls-meter-track" data-band={row.band}>
                                        <span style={{ width: `${Math.min(100, row.occupancy)}%` }} />
                                    </span>
                                    <span className="cls-ranked-foot">
                                        {row.trainer ? `${row.trainer} · ` : ''}
                                        {row.sessions} {row.sessions === 1 ? 'session' : 'sessions'} · {row.booked} of {row.capacity} seats on average
                                    </span>
                                </a>
                            </li>
                        ))}
                    </ul>
                )}
        </section>
    );
}

/** Donut segments, drawn as dash offsets around a single circle. */
function Donut({ bands = [], average }) {
    const radius = 52;
    const circumference = 2 * Math.PI * radius;
    const total = bands.reduce((sum, band) => sum + band.count, 0);
    let offset = 0;

    return (
        <div className="cls-donut">
            <svg viewBox="0 0 140 140" role="img" aria-label={`Average occupancy ${average ?? 0} percent`}>
                <circle className="cls-donut-track" cx="70" cy="70" r={radius} />
                {total > 0 && bands.map((band) => {
                    const length = (band.count / total) * circumference;
                    const dash = `${length} ${circumference - length}`;
                    const rotation = offset;
                    offset += length;

                    if (band.count === 0) {
                        return null;
                    }

                    return (
                        <circle
                            key={band.id}
                            className="cls-donut-segment"
                            data-band={band.id}
                            cx="70"
                            cy="70"
                            r={radius}
                            strokeDasharray={dash}
                            strokeDashoffset={-rotation}
                        />
                    );
                })}
            </svg>
            <div className="cls-donut-centre">
                <strong>{average === null || average === undefined ? '—' : `${average}%`}</strong>
                <span>average full</span>
            </div>
        </div>
    );
}

export function UtilisationPanel({ utilisation = {} }) {
    const bands = utilisation.bands ?? [];
    const measured = utilisation.measured ?? 0;

    return (
        <section className="cls-panel">
            <header className="cls-panel-head">
                <h2><ChartPie size={15} aria-hidden="true" /> How full sessions ran</h2>
            </header>
            {measured === 0
                ? <p className="cls-panel-empty">Set a capacity on a class or a session to see how full it ran.</p>
                : (
                    <div className="cls-utilisation">
                        <Donut bands={bands} average={utilisation.average} />
                        <ul className="cls-band-list">
                            {bands.map((band) => (
                                <li key={band.id}>
                                    <span className="cls-dot" data-band={band.id} aria-hidden="true" />
                                    <span className="cls-band-label">{band.label}</span>
                                    <span className="cls-band-range">{band.range}</span>
                                    <span className="cls-band-count">
                                        {band.count} {band.count === 1 ? 'session' : 'sessions'}
                                    </span>
                                </li>
                            ))}
                        </ul>
                    </div>
                )}
            {utilisation.unmeasured > 0 && (
                <p className="cls-panel-note">
                    {utilisation.unmeasured} {utilisation.unmeasured === 1 ? 'session has' : 'sessions have'} no capacity set and sit outside this.
                </p>
            )}
        </section>
    );
}

export function LegendPanel({ rows = [] }) {
    if (rows.length === 0) {
        return null;
    }

    return (
        <section className="cls-panel cls-panel-legend">
            <header className="cls-panel-head">
                <h2>Colour key</h2>
            </header>
            <ul className="cls-legend">
                {rows.map((row) => (
                    <li key={row.key}>
                        <span className="cls-dot" style={{ '--cls-session-color': row.color }} aria-hidden="true" />
                        <span className="cls-legend-label">{row.label}</span>
                        <span className="cls-legend-count">{row.sessions}</span>
                    </li>
                ))}
            </ul>
        </section>
    );
}
