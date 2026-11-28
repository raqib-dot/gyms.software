import React from 'react';
import { AlertTriangle, BarChart3, CheckCircle2, Settings2, XCircle } from 'lucide-react';
import { relativeTime } from '../security/securityPrimitives.jsx';

export function RegionalFormatsCard({ previews, onEdit }) {
    const rows = [
        ['Date Format', previews.date],
        ['Time Format', previews.time],
        ['Date Time Format', previews.dateTime],
        ['Number Format', previews.number],
        ['Currency', previews.currency],
        ['First Day of Week', previews.firstDayOfWeek],
        ['Week Numbering', previews.weekNumbering],
    ];

    return (
        <section className="sys-panel" aria-labelledby="sys-loc-formats-title">
            <header className="sys-panel-head">
                <div className="sys-panel-title">
                    <h2 id="sys-loc-formats-title">Regional Formats</h2>
                    <p>Default regional and formatting preferences.</p>
                </div>
            </header>

            <dl className="sys-loc-format-rows">
                {rows.map(([label, value]) => (
                    <div key={label}>
                        <dt>{label}</dt>
                        <dd>{value || '—'}</dd>
                    </div>
                ))}
            </dl>

            <button type="button" className="sys-button sys-mnt-button-full" onClick={onEdit}>
                <Settings2 size={14} aria-hidden="true" />
                Edit Regional Formats
            </button>
        </section>
    );
}

const healthLevel = (score) => {
    if (score >= 95) {
        return 'Excellent';
    }
    if (score >= 80) {
        return 'Good';
    }
    return score >= 60 ? 'Fair' : 'Needs work';
};

export function TranslationHealthCard({ health, onViewReport }) {
    const totals = health?.totals || { complete: 0, partial: 0, missing: 0, total: 0, score: 100 };
    const total = Math.max(1, totals.total);
    const score = Number(totals.score) || 0;

    const radius = 44;
    const circumference = 2 * Math.PI * radius;
    const seg = (count) => (count / total) * circumference;

    const completeDash = seg(totals.complete);
    const partialDash = seg(totals.partial);
    const missingDash = seg(totals.missing);

    const percent = (count) => Math.round((count / total) * 100);

    const legend = [
        { key: 'complete', label: 'Complete', tone: 'green', count: totals.complete },
        { key: 'partial', label: 'Partial', tone: 'amber', count: totals.partial },
        { key: 'missing', label: 'Missing', tone: 'red', count: totals.missing },
    ];

    return (
        <section className="sys-panel" aria-labelledby="sys-loc-health-title">
            <header className="sys-panel-head">
                <div className="sys-panel-title">
                    <h2 id="sys-loc-health-title">Translation Health</h2>
                </div>
            </header>

            <div className="sys-loc-health">
                <div
                    className="sys-loc-donut"
                    role="img"
                    aria-label={`Translation health ${score}% — ${healthLevel(score)}`}
                >
                    <svg viewBox="0 0 110 110" width="112" height="112">
                        <circle className="sys-sec-gauge-track" cx="55" cy="55" r={radius} fill="none" strokeWidth="9" />
                        <circle
                            className="sys-loc-donut-complete"
                            cx="55" cy="55" r={radius} fill="none" strokeWidth="9" strokeLinecap="butt"
                            strokeDasharray={`${completeDash} ${circumference - completeDash}`}
                            transform="rotate(-90 55 55)"
                        />
                        <circle
                            className="sys-loc-donut-partial"
                            cx="55" cy="55" r={radius} fill="none" strokeWidth="9" strokeLinecap="butt"
                            strokeDasharray={`${partialDash} ${circumference - partialDash}`}
                            strokeDashoffset={-completeDash}
                            transform="rotate(-90 55 55)"
                        />
                        <circle
                            className="sys-loc-donut-missing"
                            cx="55" cy="55" r={radius} fill="none" strokeWidth="9" strokeLinecap="butt"
                            strokeDasharray={`${missingDash} ${circumference - missingDash}`}
                            strokeDashoffset={-(completeDash + partialDash)}
                            transform="rotate(-90 55 55)"
                        />
                    </svg>
                    <div className="sys-sec-gauge-text">
                        <strong>{score}%</strong>
                        <span>{healthLevel(score)}</span>
                    </div>
                </div>

                <ul className="sys-loc-health-legend">
                    {legend.map((item) => (
                        <li key={item.key} className={`is-${item.tone}`}>
                            <span className="sys-loc-legend-dot" aria-hidden="true" />
                            <span className="sys-loc-legend-label">{item.label}</span>
                            <span className="sys-loc-legend-count">
                                {item.count.toLocaleString()} ({percent(item.count)}%)
                            </span>
                        </li>
                    ))}
                </ul>
            </div>

            <p className="sys-helper">
                Partial means the value still matches the English text — usually an untranslated copy.
            </p>

            <button type="button" className="sys-sec-link" onClick={onViewReport}>
                <BarChart3 size={12} aria-hidden="true" /> View translation report →
            </button>
        </section>
    );
}

const EVENT_ICONS = {
    ok: CheckCircle2,
    warning: AlertTriangle,
    danger: XCircle,
};

export function RecentLocalizationEventsCard({ events, viewAllUrl }) {
    return (
        <section className="sys-panel" aria-labelledby="sys-loc-events-title">
            <header className="sys-panel-head">
                <div className="sys-panel-title">
                    <h2 id="sys-loc-events-title">Recent Localization Events</h2>
                </div>
                <a className="sys-view-all" href={viewAllUrl}>View All</a>
            </header>

            {events.length === 0 ? (
                <p className="sys-sec-empty">No localization events recorded yet.</p>
            ) : (
                <ul className="sys-sec-event-list">
                    {events.map((event) => {
                        const Icon = EVENT_ICONS[event.severity] || CheckCircle2;
                        const fullTimestamp = event.createdAt ? new Date(event.createdAt).toLocaleString() : '';

                        return (
                            <li key={event.id} className={`is-${event.severity}`} title={fullTimestamp}>
                                <Icon size={14} aria-hidden="true" />
                                <div className="sys-sec-event-copy">
                                    <strong>{event.title}</strong>
                                    {event.detail ? <span>{event.detail}</span> : null}
                                </div>
                                <time dateTime={event.createdAt || undefined} aria-label={fullTimestamp || undefined}>
                                    {relativeTime(event.createdAt)}
                                </time>
                            </li>
                        );
                    })}
                </ul>
            )}
        </section>
    );
}
