import React from 'react';
import { ArrowDownRight, ArrowUpRight, Minus } from 'lucide-react';
import {
    Bar as RechartsBar,
    BarChart as RechartsBarChart,
    ResponsiveContainer,
    Tooltip,
    XAxis,
    YAxis,
} from 'recharts';
import ChartTooltip from './ChartTooltip';
import { formatMoney, formatMoneyCompact, formatTrendPct } from '../formatters';

const categoryColors = ['gyms', 'users', 'memberships', 'revenue'];

export default function RevenueOverview({ revenue, currency, otherCurrencies = [], palette, onMonthChange }) {
    const TrendIcon = revenue.direction === 'up' ? ArrowUpRight : revenue.direction === 'down' ? ArrowDownRight : Minus;

    return (
        <section className="asr-card" aria-label="Revenue overview">
            <div className="asr-card-head">
                <div>
                    <h2 className="asr-card-title">Revenue Overview</h2>
                </div>
                <select
                    className="asr-select"
                    value={revenue.month}
                    onChange={(event) => onMonthChange(event.target.value)}
                    aria-label="Revenue month"
                >
                    <option value="this_month">This Month</option>
                    <option value="last_month">Last Month</option>
                </select>
            </div>
            <div className="asr-revenue-grid">
                <div>
                    <p className="asr-revenue-total">
                        {formatMoney(revenue.total, currency)}
                        <span className={`asr-kpi-trend asr-trend-${revenue.direction}`}>
                            <TrendIcon size={14} aria-hidden="true" />
                            {formatTrendPct(revenue.trendPct)}
                            <span className="asr-trend-note">vs previous month</span>
                        </span>
                    </p>
                    <ul className="asr-revenue-cats">
                        {revenue.categories.map((category, index) => (
                            <li key={category.key} className="asr-revenue-cat">
                                <p>
                                    <span>
                                        {category.label}
                                        <span className="asr-cat-pct">{category.pct}%</span>
                                    </span>
                                    <strong>{formatMoney(category.amount, currency)}</strong>
                                </p>
                                <div className="asr-meter" role="presentation">
                                    <span
                                        style={{
                                            width: `${Math.min(100, category.pct)}%`,
                                            background: palette[categoryColors[index % categoryColors.length]],
                                        }}
                                    />
                                </div>
                            </li>
                        ))}
                    </ul>
                </div>
                <div className="asr-revenue-chart">
                    <p className="asr-revenue-chart-title">Daily revenue</p>
                    <div className="asr-revenue-bars">
                        {revenue.daily.length === 0 ? (
                            <p className="asr-empty">No payments yet this month.</p>
                        ) : (
                            <ResponsiveContainer width="100%" height="100%" initialDimension={{ width: 420, height: 180 }}>
                                <RechartsBarChart data={revenue.daily} margin={{ top: 4, right: 0, bottom: 0, left: 0 }}>
                                    <XAxis
                                        dataKey="label"
                                        tick={{ fill: palette.axis, fontSize: 10.5 }}
                                        tickLine={false}
                                        axisLine={{ stroke: palette.grid }}
                                        minTickGap={28}
                                    />
                                    <YAxis
                                        tick={{ fill: palette.axis, fontSize: 10.5 }}
                                        tickLine={false}
                                        axisLine={false}
                                        width={48}
                                        tickFormatter={(value) => formatMoneyCompact(value, currency)}
                                    />
                                    <Tooltip
                                        cursor={{ fill: palette.grid }}
                                        content={<ChartTooltip format={(entry) => formatMoney(entry.value, currency)} />}
                                    />
                                    <RechartsBar
                                        dataKey="amount"
                                        name="Revenue"
                                        fill={palette.gyms}
                                        radius={[4, 4, 0, 0]}
                                        maxBarSize={14}
                                        isAnimationActive={false}
                                    />
                                </RechartsBarChart>
                            </ResponsiveContainer>
                        )}
                    </div>
                </div>
            </div>
            {otherCurrencies.length > 0 && (
                <p className="asr-card-sub" style={{ margin: '12px 0 0' }}>
                    Revenue on this page is {currency} only. Payments in{' '}
                    {new Intl.ListFormat('en-GB', { type: 'conjunction' }).format(otherCurrencies)} are not counted
                    here. To see them, pick the currency in the full revenue report.
                </p>
            )}
            <p style={{ margin: '12px 0 0' }}>
                <a className="asr-card-link" href={revenue.href}>View full revenue report</a>
            </p>
        </section>
    );
}
