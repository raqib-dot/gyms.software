import React from 'react';
import { Cell, Pie, PieChart, ResponsiveContainer, Tooltip } from 'recharts';
import ChartTooltip from './ChartTooltip';
import { formatNumber } from '../formatters';

export default function ReportsSummary({ summary, palette }) {
    const items = summary?.items ?? [];
    const withData = items.filter((item) => item.count > 0);

    return (
        <section className="asr-card" aria-label="Reports summary">
            <div className="asr-card-head">
                <div>
                    <h2 className="asr-card-title">Reports Summary</h2>
                    <p className="asr-card-sub">Platform events this period, by report area</p>
                </div>
            </div>
            {summary.total === 0 ? (
                <p className="asr-empty">No recorded events in this period.</p>
            ) : (
                <>
                    <div className="asr-donut-wrap">
                        <ResponsiveContainer width="100%" height="100%">
                            <PieChart>
                                <Pie
                                    data={withData}
                                    dataKey="count"
                                    nameKey="label"
                                    innerRadius={52}
                                    outerRadius={76}
                                    paddingAngle={2}
                                    stroke={palette.surface}
                                    strokeWidth={2}
                                    isAnimationActive={false}
                                >
                                    {withData.map((item) => (
                                        <Cell
                                            key={item.key}
                                            fill={palette.donut[items.findIndex((i) => i.key === item.key) % palette.donut.length]}
                                        />
                                    ))}
                                </Pie>
                                <Tooltip content={<ChartTooltip format={(entry) => formatNumber(entry.value)} />} />
                            </PieChart>
                        </ResponsiveContainer>
                        <div className="asr-donut-center">
                            <strong>{formatNumber(summary.total)}</strong>
                            <span>events</span>
                        </div>
                    </div>
                    <ul className="asr-summary-legend">
                        {items.map((item, index) => (
                            <li key={item.key}>
                                <span
                                    className="asr-legend-swatch"
                                    style={{ background: palette.donut[index % palette.donut.length] }}
                                    aria-hidden="true"
                                />
                                {item.label}
                                <strong>
                                    {formatNumber(item.count)} ({item.pct}%)
                                </strong>
                            </li>
                        ))}
                    </ul>
                </>
            )}
        </section>
    );
}
