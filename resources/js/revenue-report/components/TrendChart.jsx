import React, { useMemo, useState } from 'react';
import {
    Area, AreaChart, CartesianGrid, ResponsiveContainer, Tooltip, XAxis, YAxis,
} from 'recharts';
import { ChevronDown } from 'lucide-react';
import {
    formatMoney, formatMoneyCompact, formatNumber, groupWeekly,
} from '../../reports-overview/helpers';

/** Group daily points into calendar months. */
const groupMonthly = (points, key) => {
    const months = [];
    let current = null;

    points.forEach((point) => {
        const monthKey = point.date.slice(0, 7);
        if (!current || current.month !== monthKey) {
            const date = new Date(`${point.date}T00:00:00`);
            current = {
                month: monthKey,
                label: date.toLocaleDateString('en-GB', { month: 'short', year: 'numeric' }),
                value: 0,
            };
            months.push(current);
        }
        current.value += Number(point[key] ?? 0);
    });

    return months.map((month) => ({ label: month.label, value: Math.round(month.value * 100) / 100 }));
};

function ChartTip({ active, payload, label, symbol }) {
    if (!active || !payload?.length) {
        return null;
    }
    const point = payload[0].payload;

    return (
        <div className="ro-chart-tip">
            <p className="ro-chart-tip-label">{label}</p>
            <p className="ro-chart-tip-value">{formatMoney(symbol, payload[0].value)}</p>
            {point.count !== undefined && (
                <p className="ro-chart-tip-sub">{formatNumber(point.count)} transactions</p>
            )}
        </div>
    );
}

const tickInterval = (count) => Math.max(0, Math.ceil(count / 8) - 1);

/**
 * Net revenue over the selected window. Daily points come from the server;
 * weekly and monthly groupings are folded client-side.
 */
export default function TrendChart({ trend, symbol, palette }) {
    const [granularity, setGranularity] = useState(trend.points.length > 45 ? 'weekly' : 'daily');

    const points = useMemo(() => {
        if (granularity === 'weekly') {
            return groupWeekly(trend.points, 'net');
        }
        if (granularity === 'monthly') {
            return groupMonthly(trend.points, 'net');
        }

        return trend.points.map((point) => ({ label: point.label, value: point.net, count: point.count }));
    }, [trend.points, granularity]);

    return (
        <section className="ro-card">
            <div className="ro-card-head">
                <h2 className="ro-card-title">Revenue Over Time</h2>
                <span className="ro-select">
                    <select
                        value={granularity}
                        onChange={(event) => setGranularity(event.target.value)}
                        aria-label="Chart granularity"
                    >
                        <option value="daily">Daily</option>
                        <option value="weekly">Weekly</option>
                        <option value="monthly">Monthly</option>
                    </select>
                    <span className="ro-select-chevron" aria-hidden="true">
                        <ChevronDown size={14} />
                    </span>
                </span>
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
                            width={54}
                            tickFormatter={(value) => formatMoneyCompact(symbol, value)}
                        />
                        <Tooltip
                            content={<ChartTip symbol={symbol} />}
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
