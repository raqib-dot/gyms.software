import React from 'react';
import { ArrowRight, CalendarClock, CheckCircle2, FileText, PauseCircle, Play, Trash2 } from 'lucide-react';
import { Cell, Pie, PieChart, ResponsiveContainer, Tooltip } from 'recharts';
import { formatNumber, initials, shortName } from '../helpers';

const hexToRgb = (hex) => {
    const match = /^#?([0-9a-f]{6})$/i.exec(hex);
    if (!match) {
        return '0, 107, 255';
    }
    const value = parseInt(match[1], 16);

    return `${(value >> 16) & 255}, ${(value >> 8) & 255}, ${value & 255}`;
};

export function TopClassesCard({ classes, reportUrl }) {
    return (
        <section className="ro-card">
            <div className="ro-card-head">
                <h2 className="ro-card-title">Top Performing Classes</h2>
            </div>
            {classes.length === 0 ? (
                <p className="ro-empty">No class bookings in this period.</p>
            ) : (
                <div style={{ overflowX: 'auto' }}>
                    <table className="ro-classes-table">
                        <thead>
                            <tr>
                                <th>Class</th>
                                <th className="num">Bookings</th>
                                <th className="num">Occupancy</th>
                                <th>Instructor</th>
                            </tr>
                        </thead>
                        <tbody>
                            {classes.map((entry, index) => (
                                <tr key={entry.id}>
                                    <td>
                                        <span className="ro-class-name">
                                            <span className="ro-class-rank">{index + 1}</span>
                                            {entry.name}
                                        </span>
                                    </td>
                                    <td className="num">{formatNumber(entry.bookings)}</td>
                                    <td className="num">{entry.occupancy === null ? '—' : `${entry.occupancy}%`}</td>
                                    <td>
                                        {entry.instructor ? (
                                            <span className="ro-instructor">
                                                <span className="ro-avatar" aria-hidden="true">{initials(entry.instructor)}</span>
                                                {shortName(entry.instructor)}
                                            </span>
                                        ) : '—'}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
            <a className="ro-card-link" href={reportUrl}>
                View all classes report
                <ArrowRight size={13} />
            </a>
        </section>
    );
}

export function PeakHoursCard({ peakHours, palette }) {
    const rgb = hexToRgb(palette.blue);
    const max = peakHours.max > 0 ? peakHours.max : 1;

    return (
        <section className="ro-card">
            <div className="ro-card-head">
                <h2 className="ro-card-title">Peak Gym Hours <span style={{ fontWeight: 500, color: 'var(--ro-faint)', fontSize: 11.5 }}>(Avg Check-ins)</span></h2>
            </div>
            <div className="ro-heat" role="img" aria-label="Average check-ins by weekday and time of day">
                <span className="ro-heat-corner" />
                {peakHours.days.map((day) => (
                    <span key={day} className="ro-heat-day">{day}</span>
                ))}
                {peakHours.buckets.map((bucket, bucketIndex) => (
                    <React.Fragment key={bucket}>
                        <span className="ro-heat-hour">{bucket}</span>
                        {peakHours.days.map((day, dayIndex) => {
                            const value = peakHours.matrix[bucketIndex][dayIndex];
                            const alpha = value <= 0 ? 0 : 0.12 + (value / max) * 0.85;

                            return (
                                <span
                                    key={`${bucket}-${day}`}
                                    className="ro-heat-cell"
                                    style={value > 0 ? { background: `rgba(${rgb}, ${Math.min(alpha, 1)})` } : undefined}
                                    title={`${day} ${bucket}: ${value} avg check-ins`}
                                />
                            );
                        })}
                    </React.Fragment>
                ))}
            </div>
            <div className="ro-heat-legend">
                Low
                <span
                    className="ro-heat-scale"
                    style={{ background: `linear-gradient(to right, rgba(${rgb}, 0.08), rgba(${rgb}, 1))` }}
                />
                High
            </div>
            {peakHours.peak && <p className="ro-heat-peak">{peakHours.peak}</p>}
        </section>
    );
}

function DonutTip({ active, payload }) {
    if (!active || !payload?.length) {
        return null;
    }
    const item = payload[0];

    return (
        <div className="ro-chart-tip">
            <p className="ro-chart-tip-label">{item.name}</p>
            <p className="ro-chart-tip-value">{formatNumber(item.value)} members</p>
        </div>
    );
}

export function MembershipBreakdownCard({ breakdown, palette, reportUrl }) {
    return (
        <section className="ro-card">
            <div className="ro-card-head">
                <h2 className="ro-card-title">Membership Breakdown</h2>
            </div>
            {breakdown.items.length === 0 ? (
                <p className="ro-empty">No active memberships yet.</p>
            ) : (
                <div className="ro-donut-wrap">
                    <div className="ro-donut">
                        <ResponsiveContainer width="100%" height="100%">
                            <PieChart>
                                <Tooltip content={<DonutTip />} />
                                <Pie
                                    data={breakdown.items}
                                    dataKey="count"
                                    nameKey="name"
                                    innerRadius="68%"
                                    outerRadius="100%"
                                    paddingAngle={2}
                                    strokeWidth={0}
                                >
                                    {breakdown.items.map((item, index) => (
                                        <Cell key={item.name} fill={palette.donut[index % palette.donut.length]} />
                                    ))}
                                </Pie>
                            </PieChart>
                        </ResponsiveContainer>
                        <span className="ro-donut-center">
                            <strong>{formatNumber(breakdown.total)}</strong>
                            <span>Total</span>
                        </span>
                    </div>
                    <div className="ro-donut-legend">
                        {breakdown.items.map((item, index) => (
                            <span key={item.name} className="ro-donut-row">
                                <span
                                    className="ro-donut-dot"
                                    style={{ background: palette.donut[index % palette.donut.length] }}
                                    aria-hidden="true"
                                />
                                <span className="ro-donut-name">{item.name}</span>
                                <span className="ro-donut-count">{formatNumber(item.count)} ({item.pct}%)</span>
                            </span>
                        ))}
                    </div>
                </div>
            )}
            <a className="ro-card-link" href={reportUrl}>
                View full membership report
                <ArrowRight size={13} />
            </a>
        </section>
    );
}

export function ActivityCard({ activity, onManageSchedules, onToggleSchedule, onDeleteSchedule }) {
    const hasAnything = activity.exports.length > 0 || activity.schedules.length > 0;

    return (
        <section className="ro-card">
            <div className="ro-card-head">
                <h2 className="ro-card-title">Recent Exports & Scheduled Reports</h2>
            </div>
            {!hasAnything ? (
                <p className="ro-empty">
                    Nothing here yet. Export CSV or Export PDF saves a copy of this page's numbers, and Schedule Report emails one on a repeating schedule.
                </p>
            ) : (
                <div className="ro-activity-list">
                    {activity.exports.map((entry) => (
                        <div key={`export-${entry.id}`} className="ro-activity-row">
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
                    {activity.schedules.map((schedule) => (
                        <div key={`schedule-${schedule.id}`} className="ro-activity-row">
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
                                    onClick={() => onToggleSchedule(schedule)}
                                >
                                    {schedule.is_active ? <PauseCircle size={15} /> : <Play size={15} />}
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
