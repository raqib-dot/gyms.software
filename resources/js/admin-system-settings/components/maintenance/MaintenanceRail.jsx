import React from 'react';
import { AlertTriangle, CalendarClock, CheckCircle2, XCircle } from 'lucide-react';
import { Badge } from '../ui.jsx';
import { relativeTime } from '../security/securityPrimitives.jsx';

export function MaintenanceHealthCard({ health, onViewReport }) {
    return (
        <section className="sys-panel" aria-labelledby="sys-mnt-health-title">
            <header className="sys-panel-head">
                <div className="sys-panel-title">
                    <h2 id="sys-mnt-health-title">Maintenance Health</h2>
                </div>
            </header>

            {health ? (
                <>
                    <HealthGauge score={Number(health.score) || 0} level={health.level || ''} />
                    <ol className="sys-sec-health-list">
                        {summariseChecks(health).map((item) => (
                            <li key={item.key} className={`is-${item.tone}`}>
                                <span className="sys-sec-health-dot" aria-hidden="true" />
                                {item.label}
                            </li>
                        ))}
                    </ol>
                    <p className="sys-sec-health-ran">Preflight ran {relativeTime(health.ranAt)}</p>
                    <button type="button" className="sys-sec-link" onClick={onViewReport}>
                        View full report →
                    </button>
                </>
            ) : (
                <div className="sys-sec-health-empty">
                    <p><strong>No preflight yet</strong></p>
                    <p>Run a preflight check to score readiness from live checks.</p>
                </div>
            )}
        </section>
    );
}

function HealthGauge({ score, level }) {
    const radius = 44;
    const circumference = 2 * Math.PI * radius;
    const clamped = Math.max(0, Math.min(100, score));
    const dash = (clamped / 100) * circumference;
    const tone = clamped >= 90 ? 'green' : (clamped >= 70 ? 'blue' : (clamped >= 50 ? 'amber' : 'red'));

    return (
        <div className={`sys-sec-gauge is-${tone}`} role="img" aria-label={`Readiness ${clamped}% — ${level}`}>
            <svg viewBox="0 0 110 110" width="112" height="112">
                <circle className="sys-sec-gauge-track" cx="55" cy="55" r={radius} fill="none" strokeWidth="9" />
                <circle
                    className="sys-sec-gauge-value"
                    cx="55"
                    cy="55"
                    r={radius}
                    fill="none"
                    strokeWidth="9"
                    strokeLinecap="round"
                    strokeDasharray={`${dash} ${circumference - dash}`}
                    transform="rotate(-90 55 55)"
                />
            </svg>
            <div className="sys-sec-gauge-text">
                <strong>{clamped}%</strong>
                <span>{level}</span>
            </div>
        </div>
    );
}

const summariseChecks = (health) => {
    const checks = Array.isArray(health.checks) ? health.checks : [];
    const failed = checks.filter((c) => c.status === 'fail');
    const recommendations = checks.filter((c) => c.status === 'recommendation');
    const passed = checks.filter((c) => c.status === 'pass');

    const items = [];

    if (failed.length === 0) {
        items.push({ key: 'pass-all', tone: 'green', label: `${passed.length} checks passed` });
    } else {
        failed.slice(0, 3).forEach((check) => {
            items.push({ key: check.key, tone: 'red', label: `Failed: ${check.label}` });
        });
        items.push({ key: 'pass-count', tone: 'green', label: `${passed.length} checks passed` });
    }

    if (recommendations.length > 0) {
        items.push({
            key: 'recommendations',
            tone: 'amber',
            label: `${recommendations.length} recommendation${recommendations.length === 1 ? '' : 's'}`,
        });
    }

    return items;
};

const dateFormatter = new Intl.DateTimeFormat('en-GB', { day: 'numeric', month: 'short', year: 'numeric' });

const windowImpact = (schedule) => {
    const start = new Date(schedule.startAt);
    const end = new Date(schedule.endAt);
    if (Number.isNaN(start.getTime()) || Number.isNaN(end.getTime())) {
        return null;
    }

    const hours = (end.getTime() - start.getTime()) / 3600000;
    if (hours <= 2) {
        return { tone: 'green', label: 'Low' };
    }

    return hours <= 6 ? { tone: 'amber', label: 'Medium' } : { tone: 'red', label: 'High' };
};

const localTime = (iso, timezone) => {
    try {
        return new Intl.DateTimeFormat('en-GB', {
            hour: '2-digit',
            minute: '2-digit',
            hour12: false,
            timeZone: timezone,
        }).format(new Date(iso));
    } catch {
        return '—';
    }
};

export function UpcomingMaintenanceCard({ schedule, onEdit }) {
    return (
        <section className="sys-panel" aria-labelledby="sys-mnt-upcoming-title">
            <header className="sys-panel-head">
                <div className="sys-panel-title">
                    <h2 id="sys-mnt-upcoming-title">Upcoming Maintenance</h2>
                </div>
            </header>

            {schedule ? (
                <>
                    <dl className="sys-mnt-upcoming">
                        <div><dt>Date</dt><dd>{dateFormatter.format(new Date(schedule.startAt))}</dd></div>
                        <div><dt>Start Time</dt><dd>{localTime(schedule.startAt, schedule.timezone)}</dd></div>
                        <div><dt>End Time</dt><dd>{localTime(schedule.endAt, schedule.timezone)}</dd></div>
                        <div><dt>Timezone</dt><dd>{schedule.timezone}</dd></div>
                        <div><dt>Scope</dt><dd><Badge tone="blue">Platform-wide</Badge></dd></div>
                        {windowImpact(schedule) ? (
                            <div>
                                <dt>
                                    Impact
                                    <span className="sys-mnt-impact-hint" title="Estimated from the window length: up to 2 hours is low, up to 6 is medium, longer is high.">ⓘ</span>
                                </dt>
                                <dd><Badge tone={windowImpact(schedule).tone}>{windowImpact(schedule).label}</Badge></dd>
                            </div>
                        ) : null}
                    </dl>
                    {schedule.note ? <p className="sys-helper">{schedule.note}</p> : null}
                </>
            ) : (
                <p className="sys-sec-empty">No maintenance window is scheduled.</p>
            )}

            <button type="button" className="sys-button sys-mnt-button-full" onClick={onEdit}>
                <CalendarClock size={14} aria-hidden="true" />
                {schedule ? 'Edit window' : 'Schedule window'}
            </button>
        </section>
    );
}

const EVENT_ICONS = {
    ok: CheckCircle2,
    warning: AlertTriangle,
    danger: XCircle,
};

export function RecentMaintenanceEventsCard({ events, viewAllUrl }) {
    return (
        <section className="sys-panel" aria-labelledby="sys-mnt-events-title">
            <header className="sys-panel-head">
                <div className="sys-panel-title">
                    <h2 id="sys-mnt-events-title">Recent Maintenance Events</h2>
                </div>
            </header>

            {events.length === 0 ? (
                <p className="sys-sec-empty">No maintenance events recorded yet.</p>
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

            <a className="sys-sec-link" href={viewAllUrl}>View all events →</a>
        </section>
    );
}
