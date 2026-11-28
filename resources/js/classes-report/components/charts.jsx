import React, { useMemo, useState } from 'react';
import {
    Area, AreaChart, CartesianGrid, Cell, Pie, PieChart,
    ResponsiveContainer, Tooltip, XAxis, YAxis,
} from 'recharts';
import { formatNumber, groupWeekly } from '../../reports-overview/helpers';

/**
 * Group daily points into calendar months. Labels read "Aug 2026".
 */
const groupMonthly = (points, keys) => {
    const months = [];
    let current = null;

    points.forEach((point) => {
        const monthKey = point.date.slice(0, 7);

        if (!current || current.month !== monthKey) {
            const date = new Date(`${point.date}T00:00:00`);
            current = {
                month: monthKey,
                label: date.toLocaleDateString('en-GB', { month: 'short', year: 'numeric' }),
            };
            keys.forEach((key) => { current[key] = 0; });
            months.push(current);
        }

        keys.forEach((key) => { current[key] += Number(point[key] ?? 0); });
    });

    return months;
};

function OverTimeTip({ active, payload, label }) {
    if (!active || !payload?.length) {
        return null;
    }

    return (
        <div className="ro-chart-tip">
            <p className="ro-chart-tip-label">{label}</p>
            {payload.map((entry) => (
                <p key={entry.dataKey} className="ro-chart-tip-value" style={{ color: entry.stroke }}>
                    {formatNumber(entry.value)} {entry.dataKey === 'bookings' ? 'bookings' : 'attended'}
                </p>
            ))}
        </div>
    );
}

const tickInterval = (count) => Math.max(0, Math.ceil(count / 7) - 1);

/**
 * Daily bookings with the attended line, as in the mockup's Bookings Over
 * Time card. The Day | Week | Month pills regroup the same points.
 */
export function OverTimeCard({ overTime, palette }) {
    const [granularity, setGranularity] = useState('day');

    const points = useMemo(() => {
        if (granularity === 'week') {
            const weeklyBookings = groupWeekly(overTime.points, 'bookings');
            const weeklyAttended = groupWeekly(overTime.points, 'attended');

            return weeklyBookings.map((week, index) => ({
                label: week.label,
                bookings: week.value,
                attended: weeklyAttended[index]?.value ?? 0,
            }));
        }
        if (granularity === 'month') {
            return groupMonthly(overTime.points, ['bookings', 'attended']);
        }

        return overTime.points.map((point) => ({
            label: point.label,
            bookings: point.bookings,
            attended: point.attended,
        }));
    }, [overTime.points, granularity]);

    return (
        <section className="ro-card cr-overtime">
            <div className="ro-card-head">
                <div>
                    <h2 className="ro-card-title">Bookings Over Time</h2>
                    <p className="ro-card-sub">
                        <span className="mr-legend"><i style={{ background: palette.blue }} /> Bookings</span>
                        <span className="mr-legend"><i style={{ background: palette.green }} /> Attended</span>
                    </p>
                </div>
                <div className="cr-seg" role="group" aria-label="Chart granularity">
                    {['day', 'week', 'month'].map((option) => (
                        <button
                            key={option}
                            type="button"
                            className={`cr-seg-btn${granularity === option ? ' is-active' : ''}`}
                            onClick={() => setGranularity(option)}
                        >
                            {option.charAt(0).toUpperCase() + option.slice(1)}
                        </button>
                    ))}
                </div>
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
                            interval={granularity === 'day' ? tickInterval(points.length) : 0}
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
                            dataKey="bookings"
                            stroke={palette.blue}
                            strokeWidth={2}
                            fill={palette.blueSoftFill}
                            dot={points.length <= 32 ? { r: 2.5, fill: palette.blue, strokeWidth: 0 } : false}
                            activeDot={{ r: 4 }}
                        />
                        <Area
                            type="monotone"
                            dataKey="attended"
                            stroke={palette.green}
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
 * Hour × day-of-week grid of average session fill, as in the mockup's Class
 * Capacity Heatmap. Blank cells mean no sessions run in that slot.
 */
export function CapacityHeatmapCard({ heatmap, palette }) {
    const hasData = heatmap.max > 0 && heatmap.hours.length > 0;

    return (
        <section className="ro-card cr-heatmap-card">
            <div className="ro-card-head">
                <h2 className="ro-card-title">Class Capacity Heatmap</h2>
            </div>
            {!hasData ? (
                <p className="ro-empty">No sessions in this period yet.</p>
            ) : (
                <div className="cr-heatmap">
                    <div
                        className="cr-heatmap-grid"
                        style={{ gridTemplateColumns: `44px repeat(${heatmap.days.length}, minmax(0, 1fr))` }}
                    >
                        <span className="cr-heatmap-label" />
                        {heatmap.days.map((day) => (
                            <span key={day} className="cr-heatmap-day">{day}</span>
                        ))}
                        {heatmap.hours.map((hour, hourIndex) => (
                            <React.Fragment key={hour}>
                                <span className="cr-heatmap-label">{hour}</span>
                                {heatmap.days.map((day, dayIndex) => {
                                    const cell = heatmap.cells[hourIndex][dayIndex];

                                    return (
                                        <span
                                            key={`${hour}-${day}`}
                                            className="cr-heatmap-cell"
                                            style={{
                                                background: palette.blue,
                                                opacity: cell ? 0.15 + (cell.fill / Math.max(heatmap.max, 1)) * 0.85 : 0.04,
                                            }}
                                            title={cell
                                                ? `${day} ${hour}: ${cell.fill}% full · ${formatNumber(cell.sessions)} ${cell.sessions === 1 ? 'session' : 'sessions'}`
                                                : `${day} ${hour}: no sessions`}
                                        />
                                    );
                                })}
                            </React.Fragment>
                        ))}
                    </div>
                    <div className="cr-heatmap-scale">
                        <span>Low</span>
                        <span
                            className="cr-heatmap-gradient"
                            style={{ background: `linear-gradient(to right, ${palette.track}, ${palette.blue})` }}
                        />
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
            <p className="ro-chart-tip-value">{formatNumber(item.value)} bookings</p>
        </div>
    );
}

const STATUS_COLOR_INDEX = {
    confirmed: 0,
    attended: 1,
    waitlisted: 3,
    cancelled: 2,
    no_show: 4,
    other: 5,
};

/**
 * Bookings by final status, total in the center.
 */
export function StatusDonutCard({ donut, palette }) {
    const colorFor = (item, index) => palette.donut[STATUS_COLOR_INDEX[item.key] ?? (index % palette.donut.length)];

    return (
        <section className="ro-card">
            <div className="ro-card-head">
                <h2 className="ro-card-title">Booking Status</h2>
            </div>
            {donut.items.length === 0 ? (
                <p className="ro-empty">No bookings in this period yet.</p>
            ) : (
                <div className="ro-donut-wrap mr-donut-wrap">
                    <div className="ro-donut">
                        <ResponsiveContainer width="100%" height="100%">
                            <PieChart>
                                <Tooltip content={<DonutTip />} />
                                <Pie
                                    data={donut.items}
                                    dataKey="count"
                                    nameKey="label"
                                    innerRadius="68%"
                                    outerRadius="100%"
                                    paddingAngle={2}
                                    strokeWidth={0}
                                >
                                    {donut.items.map((item, index) => (
                                        <Cell key={item.key} fill={colorFor(item, index)} />
                                    ))}
                                </Pie>
                            </PieChart>
                        </ResponsiveContainer>
                        <span className="ro-donut-center">
                            <strong>{formatNumber(donut.total)}</strong>
                            <span>Total</span>
                        </span>
                    </div>
                    <div className="ro-donut-legend">
                        {donut.items.map((item, index) => (
                            <span key={item.key} className="ro-donut-row">
                                <span
                                    className="ro-donut-dot"
                                    style={{ background: colorFor(item, index) }}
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
