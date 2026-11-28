import React from 'react';
import {
    ArrowRight, CalendarClock, CheckCircle2, FileText, Trash2,
} from 'lucide-react';
import { Cell, Pie, PieChart, ResponsiveContainer, Tooltip } from 'recharts';
import { formatMoney, formatNumber, initials } from '../../reports-overview/helpers';
import { Sparkline } from '../../reports-overview/components/charts';

/**
 * Plan performance table: one row per plan, active/new/cancelled counts,
 * monthly revenue, average length and a weekly new-membership sparkline.
 */
export function PlanTableCard({ plans, symbol, palette, reportUrl }) {
    return (
        <section className="ro-card mr-plan-table">
            <div className="ro-card-head">
                <h2 className="ro-card-title">Plan Performance</h2>
                <a className="ro-card-link mr-head-link" href={reportUrl}>
                    View full report
                    <ArrowRight size={13} />
                </a>
            </div>
            {plans.items.length === 0 ? (
                <p className="ro-empty">No memberships match these filters.</p>
            ) : (
                <div style={{ overflowX: 'auto' }}>
                    <table className="ro-classes-table">
                        <thead>
                            <tr>
                                <th>Plan Name</th>
                                <th className="num">Active Members</th>
                                <th className="num">New This Period</th>
                                <th className="num">Cancelled</th>
                                <th className="num">Monthly Revenue</th>
                                <th className="num">Avg. Length</th>
                                <th>Trend</th>
                            </tr>
                        </thead>
                        <tbody>
                            {plans.items.map((plan, index) => (
                                <tr key={plan.id}>
                                    <td>
                                        <span className="ro-class-name">
                                            <span
                                                className="mr-dot"
                                                style={{ background: palette.donut[index % palette.donut.length] }}
                                                aria-hidden="true"
                                            />
                                            {plan.name}
                                        </span>
                                    </td>
                                    <td className="num">{formatNumber(plan.active)}</td>
                                    <td className="num is-up">{plan.new > 0 ? `+${formatNumber(plan.new)}` : formatNumber(plan.new)}</td>
                                    <td className="num">{formatNumber(plan.cancelled)}</td>
                                    <td className="num">{formatMoney(symbol, plan.mrr)}</td>
                                    <td className="num">{plan.avg_length_months === null ? '—' : `${plan.avg_length_months} mo`}</td>
                                    <td className="mr-spark-cell">
                                        {plan.spark.some((value) => value > 0) ? (
                                            <Sparkline
                                                points={plan.spark}
                                                color={palette.donut[index % palette.donut.length]}
                                                id={`plan-${plan.id}`}
                                            />
                                        ) : '—'}
                                    </td>
                                </tr>
                            ))}
                            <tr className="mr-table-total">
                                <td>Total</td>
                                <td className="num">{formatNumber(plans.active_total)}</td>
                                <td className="num" />
                                <td className="num" />
                                <td className="num">{formatMoney(symbol, plans.mrr_total)}</td>
                                <td className="num" />
                                <td />
                            </tr>
                        </tbody>
                    </table>
                </div>
            )}
        </section>
    );
}

function PersonRow({ name, sub, right, rightSub, url }) {
    return (
        <a className="mr-person" href={url}>
            <span className="ro-avatar" aria-hidden="true">{initials(name)}</span>
            <span className="mr-person-copy">
                <h4>{name}</h4>
                <p>{sub}</p>
            </span>
            <span className="mr-person-right">
                {right && <strong>{right}</strong>}
                {rightSub && <em>{rightSub}</em>}
            </span>
        </a>
    );
}

/**
 * Active memberships billing inside the next 30 days, soonest first.
 */
export function RenewalsCard({ renewals, symbol, indexUrl }) {
    return (
        <section className="ro-card">
            <div className="ro-card-head">
                <h2 className="ro-card-title">Upcoming Renewals</h2>
                {renewals.total > renewals.items.length && (
                    <a className="ro-card-link mr-head-link" href={indexUrl}>View all</a>
                )}
            </div>
            {renewals.items.length === 0 ? (
                <p className="ro-empty">No renewals due in the next 30 days.</p>
            ) : (
                <div className="mr-people">
                    {renewals.items.map((item) => (
                        <PersonRow
                            key={item.id}
                            name={item.name}
                            sub={`${item.plan} · ${item.cadence}`}
                            right={formatMoney(symbol, item.amount)}
                            rightSub={item.date_label}
                            url={item.url}
                        />
                    ))}
                </div>
            )}
        </section>
    );
}

/**
 * Memberships whose end date lands inside the next 7 days.
 */
export function ExpiringCard({ expiring, indexUrl }) {
    return (
        <section className="ro-card">
            <div className="ro-card-head">
                <h2 className="ro-card-title">Expiring This Week</h2>
                {expiring.total > expiring.items.length && (
                    <a className="ro-card-link mr-head-link" href={indexUrl}>View all</a>
                )}
            </div>
            {expiring.items.length === 0 ? (
                <p className="ro-empty">Nothing expires in the next 7 days.</p>
            ) : (
                <div className="mr-people">
                    {expiring.items.map((item) => (
                        <PersonRow
                            key={item.id}
                            name={item.name}
                            sub={item.plan}
                            rightSub={item.date_label}
                            url={item.url}
                        />
                    ))}
                </div>
            )}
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

/**
 * Active memberships by billing cadence.
 */
export function MixCard({ mix, palette }) {
    return (
        <section className="ro-card">
            <div className="ro-card-head">
                <h2 className="ro-card-title">Membership Mix</h2>
                <p className="ro-card-sub">Active memberships by billing cadence</p>
            </div>
            {mix.items.length === 0 ? (
                <p className="ro-empty">No active memberships yet.</p>
            ) : (
                <div className="ro-donut-wrap mr-donut-wrap">
                    <div className="ro-donut">
                        <ResponsiveContainer width="100%" height="100%">
                            <PieChart>
                                <Tooltip content={<DonutTip />} />
                                <Pie
                                    data={mix.items}
                                    dataKey="count"
                                    nameKey="label"
                                    innerRadius="68%"
                                    outerRadius="100%"
                                    paddingAngle={2}
                                    strokeWidth={0}
                                >
                                    {mix.items.map((item, index) => (
                                        <Cell key={item.key} fill={palette.donut[index % palette.donut.length]} />
                                    ))}
                                </Pie>
                            </PieChart>
                        </ResponsiveContainer>
                        <span className="ro-donut-center">
                            <strong>{formatNumber(mix.total)}</strong>
                            <span>Total</span>
                        </span>
                    </div>
                    <div className="ro-donut-legend">
                        {mix.items.map((item, index) => (
                            <span key={item.key} className="ro-donut-row">
                                <span
                                    className="ro-donut-dot"
                                    style={{ background: palette.donut[index % palette.donut.length] }}
                                    aria-hidden="true"
                                />
                                <span className="ro-donut-name">{item.label}</span>
                                <span className="ro-donut-count">{formatNumber(item.count)} ({item.pct}%)</span>
                            </span>
                        ))}
                    </div>
                </div>
            )}
        </section>
    );
}

/**
 * Recent membership exports plus this gym's scheduled membership reports,
 * with the mockup's on/off switches.
 */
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
