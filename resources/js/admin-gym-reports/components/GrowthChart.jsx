import React, { useMemo, useState } from 'react';
import {
    Area,
    CartesianGrid,
    ComposedChart,
    Line,
    ReferenceDot,
    ResponsiveContainer,
    Tooltip,
    XAxis,
    YAxis,
} from 'recharts';
import { ArrowRight } from 'lucide-react';
import ChartTooltip from './ChartTooltip';
import { formatCompact, formatNumber } from '../formatters';

const TABS = [
    { key: 'gyms', label: 'Gyms', totalLabel: 'Total gyms', newLabel: 'New gyms' },
    { key: 'members', label: 'Members', totalLabel: 'Total members', newLabel: 'New members' },
];

export default function GrowthChart({ growth, palette, reportsHref }) {
    const [tab, setTab] = useState('gyms');
    const active = TABS.find((item) => item.key === tab) ?? TABS[0];

    const data = useMemo(() => growth.labels.map((label, index) => ({
        label,
        total: growth.series[tab].total[index] ?? 0,
        new: growth.series[tab].new[index] ?? 0,
    })), [growth, tab]);

    const peak = tab === 'members' && growth.peak ? growth.peak : null;
    const totalColor = tab === 'gyms' ? palette.gyms : palette.members;

    return (
        <section className="agr-card agr-growth" aria-label="Gym and member growth">
            <div className="agr-card-head">
                <h2 className="agr-card-title">Gym &amp; member growth</h2>
                <a className="agr-card-link" href={reportsHref}>
                    View full report
                    <ArrowRight size={13} aria-hidden="true" />
                </a>
            </div>

            <div className="agr-growth-controls">
                <div className="agr-tabs" role="tablist" aria-label="Growth series">
                    {TABS.map((item) => (
                        <button
                            key={item.key}
                            type="button"
                            role="tab"
                            aria-selected={tab === item.key}
                            className={`agr-tab${tab === item.key ? ' is-active' : ''}`}
                            onClick={() => setTab(item.key)}
                        >
                            {item.label}
                        </button>
                    ))}
                </div>
                <ul className="agr-legend">
                    <li>
                        <span className="agr-swatch" style={{ background: totalColor }} aria-hidden="true" />
                        {active.totalLabel}
                    </li>
                    <li>
                        <span className="agr-swatch" style={{ background: palette.newSeries }} aria-hidden="true" />
                        {active.newLabel}
                    </li>
                </ul>
            </div>

            {data.length === 0 ? (
                <p className="agr-empty">No gyms match these filters, so there is nothing to plot.</p>
            ) : (
                <div className="agr-chart" style={{ height: 240 }}>
                    <ResponsiveContainer width="100%" height="100%" initialDimension={{ width: 640, height: 240 }}>
                        <ComposedChart data={data} margin={{ top: 12, right: 6, bottom: 0, left: -12 }}>
                            <defs>
                                <linearGradient id="agr-growth-total" x1="0" y1="0" x2="0" y2="1">
                                    <stop offset="0%" stopColor={totalColor} stopOpacity={0.2} />
                                    <stop offset="100%" stopColor={totalColor} stopOpacity={0} />
                                </linearGradient>
                            </defs>
                            <CartesianGrid stroke={palette.grid} vertical={false} />
                            <XAxis
                                dataKey="label"
                                tick={{ fill: palette.axis, fontSize: 11 }}
                                tickLine={false}
                                axisLine={{ stroke: palette.grid }}
                                minTickGap={18}
                            />
                            <YAxis
                                yAxisId="total"
                                tick={{ fill: palette.axis, fontSize: 11 }}
                                tickLine={false}
                                axisLine={false}
                                width={48}
                                tickFormatter={formatCompact}
                            />
                            <YAxis
                                yAxisId="new"
                                orientation="right"
                                tick={{ fill: palette.axis, fontSize: 11 }}
                                tickLine={false}
                                axisLine={false}
                                width={44}
                                tickFormatter={formatCompact}
                            />
                            <Tooltip
                                cursor={{ stroke: palette.axis, strokeDasharray: '3 3' }}
                                content={<ChartTooltip format={(entry) => formatNumber(entry.value)} />}
                            />
                            <Area
                                yAxisId="total"
                                type="monotone"
                                dataKey="total"
                                name={active.totalLabel}
                                stroke={totalColor}
                                strokeWidth={2.2}
                                fill="url(#agr-growth-total)"
                                dot={false}
                                isAnimationActive={false}
                            />
                            <Line
                                yAxisId="new"
                                type="monotone"
                                dataKey="new"
                                name={active.newLabel}
                                stroke={palette.newSeries}
                                strokeWidth={2}
                                dot={{ r: 2.5, strokeWidth: 0, fill: palette.newSeries }}
                                activeDot={{ r: 4 }}
                                isAnimationActive={false}
                            />
                            {peak && (
                                <ReferenceDot
                                    yAxisId="new"
                                    x={peak.label}
                                    y={peak.newMembers}
                                    r={5}
                                    fill={palette.newSeries}
                                    stroke={palette.surface}
                                    strokeWidth={2}
                                    label={{
                                        value: `Peak: ${formatNumber(peak.newMembers)} joined`,
                                        position: 'top',
                                        fill: palette.axis,
                                        fontSize: 11,
                                    }}
                                />
                            )}
                        </ComposedChart>
                    </ResponsiveContainer>
                </div>
            )}
        </section>
    );
}
