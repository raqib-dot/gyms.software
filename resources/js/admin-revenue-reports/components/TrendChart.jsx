import React, { useState } from 'react';
import {
    Area,
    AreaChart,
    CartesianGrid,
    Line,
    LineChart,
    ResponsiveContainer,
    Tooltip,
    XAxis,
    YAxis,
} from 'recharts';
import { Maximize2 } from 'lucide-react';
import ChartTooltip from './ChartTooltip';
import Modal from './Modal';
import { formatDate, formatMoney, formatMoneyCompact } from '../formatters';

const groupNouns = { day: 'Daily', week: 'Weekly', month: 'Monthly' };

function Chart({ points, variant, palette, currency, height }) {
    const common = {
        data: points,
        margin: { top: 8, right: 12, bottom: 0, left: 0 },
    };
    const axisProps = {
        stroke: palette.axis,
        fontSize: 11,
        tickLine: false,
        axisLine: false,
    };
    const tooltip = (
        <Tooltip
            content={(
                <ChartTooltip
                    format={(entry) => formatMoney(entry.value, currency)}
                />
            )}
            labelFormatter={(label) => label}
            cursor={{ stroke: palette.axis, strokeDasharray: '4 4' }}
        />
    );
    const xAxis = <XAxis dataKey="label" {...axisProps} interval="preserveStartEnd" minTickGap={28} />;
    const yAxis = (
        <YAxis
            {...axisProps}
            width={52}
            tickFormatter={(value) => formatMoneyCompact(value, currency)}
        />
    );
    const grid = <CartesianGrid stroke={palette.grid} vertical={false} />;

    return (
        <ResponsiveContainer width="100%" height={height} initialDimension={{ width: 640, height }}>
            {variant === 'area' ? (
                <AreaChart {...common}>
                    {grid}
                    {xAxis}
                    {yAxis}
                    {tooltip}
                    <Area
                        type="monotone"
                        dataKey="amount"
                        name="Revenue"
                        stroke={palette.line}
                        strokeWidth={2}
                        fill={palette.lineFill}
                        dot={false}
                        activeDot={{ r: 4 }}
                    />
                </AreaChart>
            ) : (
                <LineChart {...common}>
                    {grid}
                    {xAxis}
                    {yAxis}
                    {tooltip}
                    <Line
                        type="monotone"
                        dataKey="amount"
                        name="Revenue"
                        stroke={palette.line}
                        strokeWidth={2}
                        dot={{ r: 2.5, strokeWidth: 0, fill: palette.line }}
                        activeDot={{ r: 4 }}
                    />
                </LineChart>
            )}
        </ResponsiveContainer>
    );
}

export default function TrendChart({ trend, filters, palette, currency }) {
    const [variant, setVariant] = useState('line');
    const [expanded, setExpanded] = useState(false);
    const noun = groupNouns[trend.group] ?? 'Daily';
    const hasData = trend.points.some((point) => point.amount > 0);

    return (
        <section className="arr-card arr-panel arr-trend-panel">
            <div className="arr-panel-head">
                <div>
                    <h2>Revenue Trend</h2>
                    <p>{noun} revenue for the selected period</p>
                </div>
                <div className="arr-panel-actions">
                    <div className="arr-segmented" role="group" aria-label="Chart style">
                        <button
                            type="button"
                            className={variant === 'line' ? 'is-active' : ''}
                            onClick={() => setVariant('line')}
                        >
                            Line
                        </button>
                        <button
                            type="button"
                            className={variant === 'area' ? 'is-active' : ''}
                            onClick={() => setVariant('area')}
                        >
                            Area
                        </button>
                    </div>
                    <button type="button" className="arr-ghost-btn" onClick={() => setExpanded(true)}>
                        <Maximize2 size={13} aria-hidden="true" />
                        View Full
                    </button>
                </div>
            </div>
            <div className="arr-trend-chart">
                {hasData ? (
                    <Chart points={trend.points} variant={variant} palette={palette} currency={currency} height={280} />
                ) : (
                    <p className="arr-empty">No revenue recorded between {formatDate(filters.from)} and {formatDate(filters.to)}.</p>
                )}
            </div>
            {expanded && (
                <Modal
                    title="Revenue Trend"
                    subtitle={`${formatDate(filters.from)} – ${formatDate(filters.to)}`}
                    wide
                    onClose={() => setExpanded(false)}
                >
                    <Chart points={trend.points} variant={variant} palette={palette} currency={currency} height={420} />
                </Modal>
            )}
        </section>
    );
}
