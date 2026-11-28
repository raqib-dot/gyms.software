import React, { useMemo, useState } from 'react';
import {
    Area, AreaChart, Bar, BarChart, CartesianGrid, Cell, Pie, PieChart,
    ResponsiveContainer, Tooltip, XAxis, YAxis,
} from 'recharts';
import { ChevronDown } from 'lucide-react';
import { formatNumber, groupWeekly } from '../../reports-overview/helpers';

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

function OverTimeTip({ active, payload, label }) {
    if (!active || !payload?.length) {
        return null;
    }

    return (
        <div className="ro-chart-tip">
            <p className="ro-chart-tip-label">{label}</p>
            {payload.map((entry) => (
                <p key={entry.dataKey} className="ro-chart-tip-value" style={{ color: entry.stroke }}>
                    {formatNumber(entry.value)} {entry.dataKey === 'checkins' ? 'check-ins' : 'unique members'}
                </p>
            ))}
        </div>
    );
}

function CountTip({ active, payload, label }) {
    if (!active || !payload?.length) {
        return null;
    }

    return (
        <div className="ro-chart-tip">
            <p className="ro-chart-tip-label">{label}</p>
            <p className="ro-chart-tip-value">{formatNumber(payload[0].value)} check-ins</p>
        </div>
    );
}

const tickInterval = (count) => Math.max(0, Math.ceil(count / 7) - 1);

/**
 * Daily check-ins with the unique-member line, as in the mockup's
 * Check-ins Over Time card. Daily by default; the select switches to
 * weekly check-in sums. Weekly unique members come counted from the
 * server (overTime.weeks, one entry per week in the same order), since
 * adding up the daily figures counts a member once per day visited.
 */
export function OverTimeCard({ overTime, palette }) {
    const [granularity, setGranularity] = useState('daily');
    const uniqueColor = palette.teal;

    const points = useMemo(() => {
        if (granularity !== 'weekly') {
            return overTime.points.map((point) => ({ label: point.label, checkins: point.checkins, unique: point.unique }));
        }

        return groupWeekly(overTime.points, 'checkins').map((week, index) => ({
            label: week.label,
            checkins: week.value,
            unique: overTime.weeks?.[index]?.unique ?? 0,
        }));
    }, [overTime.points, overTime.weeks, granularity]);

    return (
        <section className="ro-card ar-overtime">
            <div className="ro-card-head">
                <div>
                    <h2 className="ro-card-title">Check-ins Over Time</h2>
                    <p className="ro-card-sub">
                        <span className="mr-legend"><i style={{ background: palette.blue }} /> Check-ins</span>
                        <span className="mr-legend"><i style={{ background: uniqueColor }} /> Unique Members</span>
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
                            content={<OverTimeTip />}
                            cursor={{ stroke: palette.axis, strokeDasharray: '3 3' }}
                        />
                        <Area
                            type="monotone"
                            dataKey="checkins"
                            stroke={palette.blue}
                            strokeWidth={2}
                            fill={palette.blueSoftFill}
                            dot={points.length <= 32 ? { r: 2.5, fill: palette.blue, strokeWidth: 0 } : false}
                            activeDot={{ r: 4 }}
                        />
                        <Area
                            type="monotone"
                            dataKey="unique"
                            stroke={uniqueColor}
                            strokeWidth={2}
                            strokeDasharray="5 4"
                            fill="none"
                            dot={false}
                            activeDot={{ r: 4 }}
                        />
                    </AreaChart>
                </ResponsiveContainer>
            </div>
        </section>
    );
}

/**
 * Check-ins per hour of day.
 */
export function HourCard({ byHour, palette }) {
    const items = byHour.items.map((item) => ({ ...item, tick: item.hour % 3 === 0 ? item.label : '' }));

    return (
        <section className="ro-card">
            <div className="ro-card-head">
                <h2 className="ro-card-title">Check-ins by Hour</h2>
            </div>
            <div className="ro-chart-body">
                <ResponsiveContainer width="100%" height="100%">
                    <BarChart data={items} margin={{ top: 6, right: 4, bottom: 0, left: 0 }}>
                        <CartesianGrid stroke={palette.grid} strokeDasharray="4 4" vertical={false} />
                        <XAxis
                            dataKey="tick"
                            tick={{ fill: palette.axis, fontSize: 10 }}
                            tickLine={false}
                            axisLine={{ stroke: palette.grid }}
                            interval={0}
                        />
                        <YAxis
                            tick={{ fill: palette.axis, fontSize: 11 }}
                            tickLine={false}
                            axisLine={false}
                            width={32}
                            allowDecimals={false}
                        />
                        <Tooltip
                            content={<CountTip />}
                            labelFormatter={(value, entries) => entries?.[0]?.payload?.label}
                            cursor={{ fill: palette.track }}
                        />
                        <Bar dataKey="count" fill={palette.blue} radius={[3, 3, 0, 0]} name="Check-ins" />
                    </BarChart>
                </ResponsiveContainer>
            </div>
        </section>
    );
}

/**
 * Check-ins per day of week, Monday first.
 */
export function WeekdayCard({ byWeekday, palette }) {
    return (
        <section className="ro-card">
            <div className="ro-card-head">
                <h2 className="ro-card-title">Check-ins by Day of Week</h2>
            </div>
            <div className="ro-chart-body">
                <ResponsiveContainer width="100%" height="100%">
                    <BarChart data={byWeekday.items} margin={{ top: 6, right: 4, bottom: 0, left: 0 }}>
                        <CartesianGrid stroke={palette.grid} strokeDasharray="4 4" vertical={false} />
                        <XAxis
                            dataKey="label"
                            tick={{ fill: palette.axis, fontSize: 11 }}
                            tickLine={false}
                            axisLine={{ stroke: palette.grid }}
                            interval={0}
                        />
                        <YAxis
                            tick={{ fill: palette.axis, fontSize: 11 }}
                            tickLine={false}
                            axisLine={false}
                            width={32}
                            allowDecimals={false}
                        />
                        <Tooltip
                            content={<CountTip />}
                            labelFormatter={(value, entries) => entries?.[0]?.payload?.full_label}
                            cursor={{ fill: palette.track }}
                        />
                        <Bar dataKey="count" fill={palette.blue} radius={[3, 3, 0, 0]} name="Check-ins" />
                    </BarChart>
                </ResponsiveContainer>
            </div>
        </section>
    );
}

/**
 * Day-of-week × two-hour-slot heatmap, intensity scaled to the busiest cell.
 */
export function HeatmapCard({ heatmap, palette }) {
    const hasData = heatmap.max > 0;

    return (
        <section className="ro-card ar-heatmap-card">
            <div className="ro-card-head">
                <h2 className="ro-card-title">Attendance Heatmap</h2>
            </div>
            {!hasData ? (
                <p className="ro-empty">No check-ins in this period yet.</p>
            ) : (
                <div className="ar-heatmap">
                    <div className="ar-heatmap-grid" style={{ gridTemplateColumns: `34px repeat(${heatmap.cols.length}, minmax(0, 1fr))` }}>
                        {heatmap.rows.map((row, rowIndex) => (
                            <React.Fragment key={row}>
                                <span className="ar-heatmap-label">{row}</span>
                                {heatmap.cells[rowIndex].map((count, colIndex) => (
                                    <span
                                        key={`${row}-${heatmap.cols[colIndex]}`}
                                        className="ar-heatmap-cell"
                                        style={{ background: palette.blue, opacity: count > 0 ? 0.15 + (count / heatmap.max) * 0.85 : 0.04 }}
                                        title={`${row} ${heatmap.cols[colIndex]}: ${formatNumber(count)} check-ins`}
                                    />
                                ))}
                            </React.Fragment>
                        ))}
                        <span className="ar-heatmap-label" />
                        {heatmap.cols.map((col, index) => (
                            <span key={col} className="ar-heatmap-hour">{index % 2 === 0 ? col : ''}</span>
                        ))}
                    </div>
                    <div className="ar-heatmap-scale">
                        <span>Low</span>
                        <span className="ar-heatmap-gradient" style={{ background: `linear-gradient(to right, ${palette.track}, ${palette.blue})` }} />
                        <span>High</span>
                    </div>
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
            <p className="ro-chart-tip-value">{formatNumber(item.value)} check-ins</p>
        </div>
    );
}

function DonutCard({ title, total, items, palette, legendCounts = true }) {
    return (
        <section className="ro-card">
            <div className="ro-card-head">
                <h2 className="ro-card-title">{title}</h2>
            </div>
            {items.length === 0 ? (
                <p className="ro-empty">No check-ins in this period yet.</p>
            ) : (
                <div className="ro-donut-wrap mr-donut-wrap">
                    <div className="ro-donut">
                        <ResponsiveContainer width="100%" height="100%">
                            <PieChart>
                                <Tooltip content={<DonutTip />} />
                                <Pie
                                    data={items}
                                    dataKey="count"
                                    nameKey="label"
                                    innerRadius="68%"
                                    outerRadius="100%"
                                    paddingAngle={2}
                                    strokeWidth={0}
                                >
                                    {items.map((item, index) => (
                                        <Cell key={item.key} fill={palette.donut[index % palette.donut.length]} />
                                    ))}
                                </Pie>
                            </PieChart>
                        </ResponsiveContainer>
                        <span className="ro-donut-center">
                            <strong>{formatNumber(total)}</strong>
                            <span>Total</span>
                        </span>
                    </div>
                    <div className="ro-donut-legend">
                        {items.map((item, index) => (
                            <span key={item.key} className="ro-donut-row">
                                <span
                                    className="ro-donut-dot"
                                    style={{ background: palette.donut[index % palette.donut.length] }}
                                    aria-hidden="true"
                                />
                                <span className="ro-donut-name">{item.label}</span>
                                <span className="ro-donut-count">
                                    {legendCounts ? `${formatNumber(item.count)} (${item.pct}%)` : `${item.pct}%`}
                                </span>
                            </span>
                        ))}
                    </div>
                </div>
            )}
        </section>
    );
}

/**
 * Check-ins grouped by method.
 */
export function MethodsCard({ methods, palette }) {
    return <DonutCard title="Check-in Methods" total={methods.total} items={methods.items} palette={palette} />;
}

/**
 * Who the visits came from: members, members with no membership linked,
 * and guests.
 */
export function SourcesCard({ sources, palette }) {
    return <DonutCard title="Visit Source" total={sources.total} items={sources.items} palette={palette} />;
}
