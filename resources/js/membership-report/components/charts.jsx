import React, { useMemo, useState } from 'react';
import {
    Area, AreaChart, CartesianGrid, Cell, Pie, PieChart,
    ResponsiveContainer, Tooltip, XAxis, YAxis,
} from 'recharts';
import {
    ArrowRight, BarChart3, CalendarClock, ChevronDown, ShieldCheck,
    TrendingDown, TrendingUp, Users,
} from 'lucide-react';
import { formatMoney, formatNumber, groupWeekly } from '../../reports-overview/helpers';

const STATUS_COLORS = {
    active: 'blue',
    awaiting_reception_payment: 'amber',
    pending: 'purple',
    paused: 'teal',
    cancelled: 'red',
    expired: 'slate',
};

function GranularitySelect({ value, onChange }) {
    return (
        <span className="ro-select">
            <select value={value} onChange={(event) => onChange(event.target.value)} aria-label="Chart granularity">
                <option value="daily">Daily</option>
                <option value="weekly">Weekly</option>
            </select>
            <span className="ro-select-chevron" aria-hidden="true">
                <ChevronDown size={14} />
            </span>
        </span>
    );
}

function GrowthTip({ active, payload, label }) {
    if (!active || !payload?.length) {
        return null;
    }

    return (
        <div className="ro-chart-tip">
            <p className="ro-chart-tip-label">{label}</p>
            {payload.map((entry) => (
                <p key={entry.dataKey} className="ro-chart-tip-value" style={{ color: entry.stroke }}>
                    {formatNumber(entry.value)} {entry.dataKey === 'new' ? 'new' : 'cancelled'}
                </p>
            ))}
        </div>
    );
}

const tickInterval = (count) => Math.max(0, Math.ceil(count / 7) - 1);

/**
 * New memberships vs cancellations, as in the mockup's Membership Growth
 * card. Daily by default; the select switches to weekly sums.
 */
export function GrowthCard({ growth, palette }) {
    const [granularity, setGranularity] = useState('daily');
    const cancelColor = palette.donut[4];

    const points = useMemo(() => {
        if (granularity !== 'weekly') {
            return growth.points.map((point) => ({ label: point.label, new: point.new, cancelled: point.cancelled }));
        }
        const weeklyNew = groupWeekly(growth.points, 'new');
        const weeklyCancelled = groupWeekly(growth.points, 'cancelled');

        return weeklyNew.map((week, index) => ({
            label: week.label,
            new: week.value,
            cancelled: weeklyCancelled[index]?.value ?? 0,
        }));
    }, [growth.points, granularity]);

    return (
        <section className="ro-card mr-growth">
            <div className="ro-card-head">
                <div>
                    <h2 className="ro-card-title">Membership Growth</h2>
                    <p className="ro-card-sub">
                        <span className="mr-legend"><i style={{ background: palette.blue }} /> New Memberships</span>
                        <span className="mr-legend"><i style={{ background: cancelColor }} /> Cancellations</span>
                    </p>
                </div>
                <GranularitySelect value={granularity} onChange={setGranularity} />
            </div>
            <div className="ro-chart-body">
                <ResponsiveContainer width="100%" height="100%">
                    <AreaChart data={points} margin={{ top: 6, right: 8, bottom: 0, left: 0 }}>
                        <CartesianGrid stroke={palette.grid} strokeDasharray="4 4" vertical={false} />
                        <XAxis
                            dataKey="label"
                            tick={{ fill: palette.axis, fontSize: 11 }}
                            tickLine={false}
                            axisLine={{ stroke: palette.grid }}
                            interval={granularity === 'weekly' ? 0 : tickInterval(points.length)}
                        />
                        <YAxis
                            tick={{ fill: palette.axis, fontSize: 11 }}
                            tickLine={false}
                            axisLine={false}
                            width={36}
                            allowDecimals={false}
                        />
                        <Tooltip
                            content={<GrowthTip />}
                            cursor={{ stroke: palette.axis, strokeDasharray: '3 3' }}
                        />
                        <Area
                            type="monotone"
                            dataKey="new"
                            stroke={palette.blue}
                            strokeWidth={2}
                            fill={palette.blueSoftFill}
                            dot={points.length <= 32 ? { r: 2.5, fill: palette.blue, strokeWidth: 0 } : false}
                            activeDot={{ r: 4 }}
                        />
                        <Area
                            type="monotone"
                            dataKey="cancelled"
                            stroke={cancelColor}
                            strokeWidth={2}
                            fill="none"
                            dot={points.length <= 32 ? { r: 2.5, fill: cancelColor, strokeWidth: 0 } : false}
                            activeDot={{ r: 4 }}
                        />
                    </AreaChart>
                </ResponsiveContainer>
            </div>
        </section>
    );
}

/**
 * Current counts by membership status, with share bars.
 */
export function StatusCard({ breakdown, palette, reportUrl }) {
    return (
        <section className="ro-card">
            <div className="ro-card-head">
                <h2 className="ro-card-title">Membership Status</h2>
            </div>
            {breakdown.total === 0 ? (
                <p className="ro-empty">No memberships match these filters.</p>
            ) : (
                <div className="mr-status-list">
                    {breakdown.items.map((item) => (
                        <div key={item.key} className="mr-status-row">
                            <span className={`mr-dot is-${STATUS_COLORS[item.key] ?? 'slate'}`} aria-hidden="true" />
                            <span className="mr-status-name">{item.label}</span>
                            <span className="mr-status-count">
                                {formatNumber(item.count)} <em>({item.pct}%)</em>
                            </span>
                            <span className="mr-track" aria-hidden="true">
                                <i className={`is-${STATUS_COLORS[item.key] ?? 'slate'}`} style={{ width: `${Math.min(100, item.pct)}%` }} />
                            </span>
                        </div>
                    ))}
                </div>
            )}
            <a className="ro-card-link" href={reportUrl}>
                View full report
                <ArrowRight size={13} />
            </a>
        </section>
    );
}

function DonutTip({ active, payload, unit }) {
    if (!active || !payload?.length) {
        return null;
    }
    const item = payload[0];

    return (
        <div className="ro-chart-tip">
            <p className="ro-chart-tip-label">{item.name}</p>
            <p className="ro-chart-tip-value">{formatNumber(item.value)} {unit}</p>
        </div>
    );
}

/**
 * Active memberships by plan (donut + legend).
 */
export function PlanDonutCard({ plans, palette, reportUrl }) {
    const items = plans.items.filter((plan) => plan.active > 0);

    return (
        <section className="ro-card">
            <div className="ro-card-head">
                <h2 className="ro-card-title">Memberships by Plan</h2>
            </div>
            {items.length === 0 ? (
                <p className="ro-empty">No active memberships yet.</p>
            ) : (
                <div className="ro-donut-wrap mr-donut-wrap">
                    <div className="ro-donut">
                        <ResponsiveContainer width="100%" height="100%">
                            <PieChart>
                                <Tooltip content={<DonutTip unit="members" />} />
                                <Pie
                                    data={items}
                                    dataKey="active"
                                    nameKey="name"
                                    innerRadius="68%"
                                    outerRadius="100%"
                                    paddingAngle={2}
                                    strokeWidth={0}
                                >
                                    {items.map((item, index) => (
                                        <Cell key={item.id} fill={palette.donut[index % palette.donut.length]} />
                                    ))}
                                </Pie>
                            </PieChart>
                        </ResponsiveContainer>
                        <span className="ro-donut-center">
                            <strong>{formatNumber(plans.active_total)}</strong>
                            <span>Total</span>
                        </span>
                    </div>
                    <div className="ro-donut-legend">
                        {items.map((item, index) => (
                            <span key={item.id} className="ro-donut-row">
                                <span
                                    className="ro-donut-dot"
                                    style={{ background: palette.donut[index % palette.donut.length] }}
                                    aria-hidden="true"
                                />
                                <span className="ro-donut-name">{item.name}</span>
                                <span className="ro-donut-count">{formatNumber(item.active)} ({item.members_pct}%)</span>
                            </span>
                        ))}
                    </div>
                </div>
            )}
            <a className="ro-card-link" href={reportUrl}>
                View full report
                <ArrowRight size={13} />
            </a>
        </section>
    );
}

/**
 * Monthly-normalized revenue per plan as labelled share bars.
 */
export function PlanRevenueCard({ plans, symbol, palette }) {
    const items = plans.items.filter((plan) => plan.mrr > 0);

    return (
        <section className="ro-card">
            <div className="ro-card-head">
                <h2 className="ro-card-title">Memberships Revenue by Plan</h2>
            </div>
            {items.length === 0 ? (
                <p className="ro-empty">No recurring revenue on active memberships yet.</p>
            ) : (
                <div className="mr-bars">
                    {items.map((item) => {
                        const index = plans.items.indexOf(item);

                        return (
                            <div key={item.id} className="mr-bar-row">
                                <span className="mr-bar-name">{item.name}</span>
                                <span className="mr-bar-value">{formatMoney(symbol, item.mrr)}</span>
                                <span className="mr-bar-pct">{item.mrr_pct}%</span>
                                <span className="mr-track" aria-hidden="true">
                                    <i style={{ width: `${Math.min(100, item.mrr_pct)}%`, background: palette.donut[index % palette.donut.length] }} />
                                </span>
                            </div>
                        );
                    })}
                    <div className="mr-bar-total">
                        <span>Total Revenue</span>
                        <strong>{formatMoney(symbol, plans.mrr_total)}</strong>
                    </div>
                </div>
            )}
        </section>
    );
}

const INSIGHT_ICONS = {
    'trend-up': TrendingUp,
    'trend-down': TrendingDown,
    members: Users,
    retention: ShieldCheck,
    plan: BarChart3,
    renewals: CalendarClock,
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
                <p className="ro-empty">Not enough activity in this period to point at anything yet.</p>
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
