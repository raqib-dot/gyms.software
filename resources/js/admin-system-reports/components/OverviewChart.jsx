import React, { useMemo } from 'react';
import {
    CartesianGrid,
    Line,
    LineChart,
    ResponsiveContainer,
    Tooltip,
    XAxis,
    YAxis,
} from 'recharts';
import ChartTooltip from './ChartTooltip';
import { formatMoney, formatMoneyCompact, formatNumber } from '../formatters';

const seriesDefs = [
    { key: 'gyms', name: 'Gyms', axis: 'count' },
    { key: 'users', name: 'Users', axis: 'count' },
    { key: 'memberships', name: 'Memberships', axis: 'count' },
    { key: 'revenue', name: 'Revenue', axis: 'money' },
];

export default function OverviewChart({ overview, granularity, onGranularityChange, currency, palette }) {
    const rows = useMemo(() => (overview?.labels ?? []).map((label, i) => ({
        label,
        gyms: overview.series.gyms[i] ?? 0,
        users: overview.series.users[i] ?? 0,
        memberships: overview.series.memberships[i] ?? 0,
        revenue: overview.series.revenue[i] ?? 0,
    })), [overview]);

    return (
        <section className="asr-card" aria-label="Platform overview">
            <div className="asr-card-head">
                <div>
                    <h2 className="asr-card-title">Platform Overview</h2>
                    <p className="asr-card-sub">Key metrics over time</p>
                </div>
                <select
                    className="asr-select"
                    value={granularity}
                    onChange={(event) => onGranularityChange(event.target.value)}
                    aria-label="Chart granularity"
                >
                    <option value="daily">Daily</option>
                    <option value="weekly">Weekly</option>
                    <option value="monthly">Monthly</option>
                </select>
            </div>
            {rows.length === 0 ? (
                <p className="asr-empty">No data in this period.</p>
            ) : (
                <>
                    <div className="asr-chart-wrap">
                        <ResponsiveContainer width="100%" height="100%" initialDimension={{ width: 640, height: 280 }}>
                            <LineChart data={rows} margin={{ top: 8, right: 8, bottom: 0, left: 0 }}>
                                <CartesianGrid stroke={palette.grid} vertical={false} />
                                <XAxis
                                    dataKey="label"
                                    tick={{ fill: palette.axis, fontSize: 11 }}
                                    tickLine={false}
                                    axisLine={{ stroke: palette.grid }}
                                    minTickGap={24}
                                />
                                <YAxis
                                    yAxisId="count"
                                    tick={{ fill: palette.axis, fontSize: 11 }}
                                    tickLine={false}
                                    axisLine={false}
                                    width={44}
                                    allowDecimals={false}
                                />
                                <YAxis
                                    yAxisId="money"
                                    orientation="right"
                                    tick={{ fill: palette.axis, fontSize: 11 }}
                                    tickLine={false}
                                    axisLine={false}
                                    width={54}
                                    tickFormatter={(value) => formatMoneyCompact(value, currency)}
                                />
                                <Tooltip
                                    cursor={{ stroke: palette.axis, strokeDasharray: '3 3' }}
                                    content={(
                                        <ChartTooltip
                                            format={(entry) => (entry.dataKey === 'revenue'
                                                ? formatMoney(entry.value, currency)
                                                : formatNumber(entry.value))}
                                        />
                                    )}
                                />
                                {seriesDefs.map((series) => (
                                    <Line
                                        key={series.key}
                                        yAxisId={series.axis}
                                        type="monotone"
                                        dataKey={series.key}
                                        name={series.name}
                                        stroke={palette[series.key]}
                                        strokeWidth={2}
                                        dot={false}
                                        activeDot={{ r: 4 }}
                                        isAnimationActive={false}
                                    />
                                ))}
                            </LineChart>
                        </ResponsiveContainer>
                    </div>
                    <ul className="asr-chart-legend">
                        {seriesDefs.map((series) => (
                            <li key={series.key}>
                                <span className="asr-legend-swatch" style={{ background: palette[series.key] }} aria-hidden="true" />
                                {series.name}
                                {series.axis === 'money' ? ` (${currency === 'GBP' ? '£' : currency})` : ''}
                            </li>
                        ))}
                    </ul>
                </>
            )}
        </section>
    );
}
