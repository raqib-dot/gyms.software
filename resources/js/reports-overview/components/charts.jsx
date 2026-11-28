import React, { useMemo, useState } from 'react';
import {
    Area, AreaChart, Bar, BarChart, CartesianGrid, LabelList,
    ResponsiveContainer, Tooltip, XAxis, YAxis,
} from 'recharts';
import { ChevronDown } from 'lucide-react';
import { formatMoney, formatMoneyCompact, formatNumber, groupWeekly } from '../helpers';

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

function ChartTip({ active, payload, label, format }) {
    if (!active || !payload?.length) {
        return null;
    }

    return (
        <div className="ro-chart-tip">
            <p className="ro-chart-tip-label">{label}</p>
            <p className="ro-chart-tip-value">{format(payload[0].value)}</p>
        </div>
    );
}

const tickInterval = (count) => Math.max(0, Math.ceil(count / 7) - 1);

/**
 * The blue revenue line with a soft fill, as in the mockup's Revenue Trend
 * card. Daily by default; the select switches to weekly sums.
 */
export function RevenueTrendCard({ trend, symbol, palette }) {
    const [granularity, setGranularity] = useState('daily');

    const points = useMemo(() => (granularity === 'weekly'
        ? groupWeekly(trend.points, 'amount')
        : trend.points.map((point) => ({ label: point.label, value: point.amount }))), [trend.points, granularity]);

    return (
        <section className="ro-card">
            <div className="ro-card-head">
                <div>
                    <h2 className="ro-card-title">Revenue Trend</h2>
                    <p className="ro-card-sub">Revenue ({symbol.trim() === '' ? 'local currency' : symbol.trim()})</p>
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
                            interval={tickInterval(points.length)}
                        />
                        <YAxis
                            tick={{ fill: palette.axis, fontSize: 11 }}
                            tickLine={false}
                            axisLine={false}
                            width={52}
                            tickFormatter={(value) => formatMoneyCompact(symbol, value)}
                        />
                        <Tooltip
                            content={<ChartTip format={(value) => formatMoney(symbol, value)} />}
                            cursor={{ stroke: palette.axis, strokeDasharray: '3 3' }}
                        />
                        <Area
                            type="monotone"
                            dataKey="value"
                            stroke={palette.blue}
                            strokeWidth={2}
                            fill={palette.blueSoftFill}
                            dot={points.length <= 32 ? { r: 2.5, fill: palette.blue, strokeWidth: 0 } : false}
                            activeDot={{ r: 4 }}
                        />
                    </AreaChart>
                </ResponsiveContainer>
            </div>
        </section>
    );
}

/**
 * Check-ins as rounded bars. Weekly grouping is the default on long ranges,
 * matching the mockup's five weekly bars; value labels appear only when the
 * bar count stays readable.
 */
export function CheckinsCard({ checkins, palette }) {
    const longRange = checkins.points.length > 14;
    const [granularity, setGranularity] = useState(longRange ? 'weekly' : 'daily');

    const points = useMemo(() => (granularity === 'weekly'
        ? groupWeekly(checkins.points, 'count')
        : checkins.points.map((point) => ({ label: point.label, value: point.count }))), [checkins.points, granularity]);

    const showLabels = points.length <= 8;

    return (
        <section className="ro-card">
            <div className="ro-card-head">
                <div>
                    <h2 className="ro-card-title">Check-ins by Day</h2>
                    <p className="ro-card-sub">Check-ins</p>
                </div>
                <GranularitySelect value={granularity} onChange={setGranularity} />
            </div>
            <div className="ro-chart-body">
                <ResponsiveContainer width="100%" height="100%">
                    <BarChart data={points} margin={{ top: 18, right: 8, bottom: 0, left: 0 }}>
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
                            width={40}
                            tickFormatter={(value) => formatNumber(value)}
                        />
                        <Tooltip
                            content={<ChartTip format={(value) => `${formatNumber(value)} check-ins`} />}
                            cursor={{ fill: palette.track }}
                        />
                        <Bar dataKey="value" fill={palette.blue} radius={[5, 5, 0, 0]} maxBarSize={46}>
                            {showLabels && (
                                <LabelList
                                    dataKey="value"
                                    position="top"
                                    formatter={(value) => formatNumber(value)}
                                    style={{ fill: palette.axis, fontSize: 11, fontWeight: 600 }}
                                />
                            )}
                        </Bar>
                    </BarChart>
                </ResponsiveContainer>
            </div>
        </section>
    );
}

/** Tiny sparkline used inside the highlight cards. */
export function Sparkline({ points, color, fill, id }) {
    const data = points.map((value, index) => ({ index, value }));

    return (
        <div className="ro-spark" aria-hidden="true">
            <ResponsiveContainer width="100%" height="100%">
                <AreaChart data={data} margin={{ top: 4, right: 0, bottom: 0, left: 0 }}>
                    <defs>
                        <linearGradient id={`ro-spark-${id}`} x1="0" y1="0" x2="0" y2="1">
                            <stop offset="0%" stopColor={color} stopOpacity={0.28} />
                            <stop offset="100%" stopColor={color} stopOpacity={0.02} />
                        </linearGradient>
                    </defs>
                    <Area
                        type="monotone"
                        dataKey="value"
                        stroke={color}
                        strokeWidth={1.8}
                        fill={fill ? `url(#ro-spark-${id})` : 'none'}
                        dot={false}
                        isAnimationActive={false}
                    />
                </AreaChart>
            </ResponsiveContainer>
        </div>
    );
}

/** Semi-circle gauge (class capacity utilization). */
export function SemiGauge({ value, color, track, size = 92 }) {
    const radius = size / 2 - 7;
    const circumference = Math.PI * radius;
    const share = Math.max(0, Math.min(100, value ?? 0)) / 100;

    return (
        <span className="ro-gauge" style={{ width: size, height: size / 2 + 10 }}>
            <svg width={size} height={size / 2 + 10} viewBox={`0 0 ${size} ${size / 2 + 10}`}>
                <path
                    d={`M 7 ${size / 2 + 3} A ${radius} ${radius} 0 0 1 ${size - 7} ${size / 2 + 3}`}
                    fill="none"
                    stroke={track}
                    strokeWidth={9}
                    strokeLinecap="round"
                />
                <path
                    d={`M 7 ${size / 2 + 3} A ${radius} ${radius} 0 0 1 ${size - 7} ${size / 2 + 3}`}
                    fill="none"
                    stroke={color}
                    strokeWidth={9}
                    strokeLinecap="round"
                    strokeDasharray={`${circumference * share} ${circumference}`}
                />
            </svg>
        </span>
    );
}

/** Full ring gauge (retention rate). */
export function RingGauge({ value, color, track, size = 76 }) {
    const radius = size / 2 - 6;
    const circumference = 2 * Math.PI * radius;
    const share = Math.max(0, Math.min(100, value ?? 0)) / 100;

    return (
        <span className="ro-gauge" style={{ width: size, height: size }}>
            <svg width={size} height={size} viewBox={`0 0 ${size} ${size}`}>
                <circle cx={size / 2} cy={size / 2} r={radius} fill="none" stroke={track} strokeWidth={8} />
                <circle
                    cx={size / 2}
                    cy={size / 2}
                    r={radius}
                    fill="none"
                    stroke={color}
                    strokeWidth={8}
                    strokeLinecap="round"
                    strokeDasharray={`${circumference * share} ${circumference}`}
                    transform={`rotate(-90 ${size / 2} ${size / 2})`}
                />
            </svg>
        </span>
    );
}
