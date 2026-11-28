import React from 'react';
import {
    ArrowRight, CalendarClock, CalendarDays, CheckCircle2, Clock3, FileText,
    Flame, Trash2, TrendingDown, TrendingUp, Users, Zap,
} from 'lucide-react';
import { formatNumber } from '../../reports-overview/helpers';

const INSIGHT_ICONS = {
    calendar: CalendarDays,
    clock: Clock3,
    members: Users,
    zap: Zap,
    'trend-up': TrendingUp,
    'trend-down': TrendingDown,
};

/**
 * Computed observations — every line restates a number already on the page.
 */
export function InsightsCard({ insights }) {
    return (
        <section className="ro-card">
            <div className="ro-card-head">
                <h2 className="ro-card-title">Key Insights</h2>
            </div>
            {insights.length === 0 ? (
                <p className="ro-empty">Not enough bookings in this period to point at anything yet.</p>
            ) : (
                <div className="mr-insights">
                    {insights.map((insight) => {
                        const Icon = INSIGHT_ICONS[insight.icon] ?? TrendingUp;

                        return (
                            <div key={insight.title} className="mr-insight">
                                <span className={`mr-insight-icon is-${insight.tone}`} aria-hidden="true">
                                    <Icon size={15} />
                                </span>
                                <span>
                                    <h4>{insight.title}</h4>
                                    <p>{insight.sub}</p>
                                </span>
                            </div>
                        );
                    })}
                </div>
            )}
        </section>
    );
}

/**
 * The fullest upcoming sessions over the next 7 days.
 */
export function UpcomingCard({ upcoming, scheduleUrl }) {
    return (
        <section className="ro-card cr-upcoming-card">
            <div className="ro-card-head">
                <h2 className="ro-card-title">Upcoming High-Demand Classes</h2>
            </div>
            {upcoming.length === 0 ? (
                <p className="ro-empty">No scheduled sessions in the next 7 days.</p>
            ) : (
                <div className="cr-upcoming">
                    {upcoming.map((session) => (
                        <div key={session.id} className="cr-upcoming-row">
                            <span className="cr-upcoming-icon" aria-hidden="true">
                                <Flame size={15} />
                            </span>
                            <span className="cr-upcoming-copy">
                                <h4>{session.name}</h4>
                                <p>{session.when}</p>
                            </span>
                            <span className="cr-upcoming-fill">
                                <strong>{formatNumber(session.booked)} / {formatNumber(session.capacity)}</strong>
                                <span>{session.pct}% full</span>
                            </span>
                        </div>
                    ))}
                </div>
            )}
            <a className="ro-card-link" href={scheduleUrl}>
                View full schedule
                <ArrowRight size={13} />
            </a>
        </section>
    );
}

/**
 * The gym's recent classes exports.
 */
export function ExportsCard({ exports }) {
    return (
        <section className="ro-card">
            <div className="ro-card-head">
                <h2 className="ro-card-title">Recent Exports</h2>
            </div>
            {exports.length === 0 ? (
                <p className="ro-empty">No exports yet. Export CSV or Export PDF saves a copy of this page's numbers.</p>
            ) : (
                <div className="ro-activity-list">
                    {exports.map((entry) => (
                        <div key={entry.id} className="ro-activity-row">
                            <span className="ro-activity-icon" aria-hidden="true">
                                <FileText size={15} />
                            </span>
                            <span className="ro-activity-copy">
                                <h4>{entry.title}</h4>
                                <p>{entry.sub}</p>
                            </span>
                            <span className="ro-activity-status" title="Exported">
                                <CheckCircle2 size={16} />
                            </span>
                        </div>
                    ))}
                </div>
            )}
        </section>
    );
}

/**
 * Scheduled classes reports, with on/off switches.
 */
export function SchedulesCard({ schedules, onManageSchedules, onToggleSchedule, onDeleteSchedule }) {
    return (
        <section className="ro-card">
            <div className="ro-card-head">
                <h2 className="ro-card-title">Scheduled Reports</h2>
            </div>
            {schedules.length === 0 ? (
                <p className="ro-empty">Nothing scheduled yet. Schedule Report emails one on a repeating schedule.</p>
            ) : (
                <div className="ro-activity-list">
                    {schedules.map((schedule) => (
                        <div key={schedule.id} className="ro-activity-row">
                            <span className="ro-activity-icon is-schedule" aria-hidden="true">
                                <CalendarClock size={15} />
                            </span>
                            <span className="ro-activity-copy">
                                <h4>{schedule.name}</h4>
                                <p>
                                    {schedule.cadence}
                                    {schedule.is_active && schedule.next_run ? ` · ${schedule.next_run}` : ''}
                                    {!schedule.is_active ? ' · Paused' : ''}
                                </p>
                            </span>
                            <span className="ro-activity-actions">
                                <button
                                    type="button"
                                    className={`mr-switch${schedule.is_active ? ' is-on' : ''}`}
                                    role="switch"
                                    aria-checked={schedule.is_active}
                                    aria-label={`${schedule.name} schedule ${schedule.is_active ? 'on' : 'off'}`}
                                    onClick={() => onToggleSchedule(schedule)}
                                >
                                    <i />
                                </button>
                                <button
                                    type="button"
                                    className="ro-icon-button is-danger"
                                    title="Delete this schedule"
                                    onClick={() => onDeleteSchedule(schedule)}
                                >
                                    <Trash2 size={15} />
                                </button>
                            </span>
                        </div>
                    ))}
                </div>
            )}
            <button type="button" className="ro-card-link" onClick={onManageSchedules}>
                Schedule a new report
                <ArrowRight size={13} />
            </button>
        </section>
    );
}
