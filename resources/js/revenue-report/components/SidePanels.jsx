import React from 'react';
import {
    ArrowRight, CalendarClock, FileSpreadsheet, FileText, Lightbulb,
    PauseCircle, Play, PieChart, Trash2, TrendingDown, TrendingUp, Wallet,
} from 'lucide-react';

const INSIGHT_ICONS = {
    'trend-up': TrendingUp,
    'trend-down': TrendingDown,
    category: PieChart,
    method: Wallet,
    source: TrendingUp,
};

export function InsightsCard({ insights }) {
    return (
        <section className="ro-card">
            <div className="ro-card-head">
                <h2 className="ro-card-title">
                    <Lightbulb size={15} className="rr-title-icon" aria-hidden="true" />
                    Key Insights
                </h2>
            </div>
            {insights.length === 0 ? (
                <p className="ro-empty">Not enough data in this period to compare against the previous one.</p>
            ) : (
                <div className="rr-insights">
                    {insights.map((insight) => {
                        const Icon = INSIGHT_ICONS[insight.icon] ?? TrendingUp;

                        return (
                            <div key={insight.title} className="rr-insight">
                                <span className={`rr-insight-icon is-${insight.tone}`} aria-hidden="true">
                                    <Icon size={14} />
                                </span>
                                <span className="rr-insight-copy">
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
                            <span className={`ro-activity-icon${entry.format === 'pdf' ? ' is-pdf' : ''}`} aria-hidden="true">
                                {entry.format === 'pdf' ? <FileText size={15} /> : <FileSpreadsheet size={15} />}
                            </span>
                            <span className="ro-activity-copy">
                                <h4>{entry.title}</h4>
                                <p>{entry.sub}</p>
                            </span>
                        </div>
                    ))}
                </div>
            )}
        </section>
    );
}

export function SchedulesCard({ schedules, onToggle, onDelete, onSchedule }) {
    return (
        <section className="ro-card">
            <div className="ro-card-head">
                <h2 className="ro-card-title">Scheduled Reports</h2>
            </div>
            {schedules.length === 0 ? (
                <p className="ro-empty">Nothing scheduled. Schedule Report emails this report as a CSV on a repeating schedule.</p>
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
                                    className="ro-icon-button"
                                    title={schedule.is_active ? 'Pause this schedule' : 'Resume this schedule'}
                                    onClick={() => onToggle(schedule)}
                                >
                                    {schedule.is_active ? <PauseCircle size={15} /> : <Play size={15} />}
                                </button>
                                <button
                                    type="button"
                                    className="ro-icon-button is-danger"
                                    title="Delete this schedule"
                                    onClick={() => onDelete(schedule)}
                                >
                                    <Trash2 size={15} />
                                </button>
                            </span>
                        </div>
                    ))}
                </div>
            )}
            <button type="button" className="ro-card-link" onClick={onSchedule}>
                Schedule a new report
                <ArrowRight size={13} />
            </button>
        </section>
    );
}
