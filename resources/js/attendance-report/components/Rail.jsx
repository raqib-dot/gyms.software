import React from 'react';
import {
    ArrowRight, CalendarClock, CalendarDays, CheckCircle2, Clock3, FileText,
    ScanLine, Trash2, TrendingDown, TrendingUp, Users,
} from 'lucide-react';

const INSIGHT_ICONS = {
    calendar: CalendarDays,
    clock: Clock3,
    method: ScanLine,
    members: Users,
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
                <p className="ro-empty">Not enough check-ins in this period to point at anything yet.</p>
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
 * The gym's recent attendance exports.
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
 * Scheduled attendance reports, with the mockup's on/off switches.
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
