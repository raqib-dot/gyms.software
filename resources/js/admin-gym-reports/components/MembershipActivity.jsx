import React, { useMemo } from 'react';
import { Bar, BarChart, CartesianGrid, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts';
import { ArrowRight } from 'lucide-react';
import ChartTooltip from './ChartTooltip';
import { formatCompact, formatNumber } from '../formatters';

const SERIES = [
    { key: 'active', label: 'Active', color: 'active' },
    { key: 'expiring', label: 'Expiring', color: 'expiring' },
    { key: 'overdue', label: 'Overdue', color: 'overdue' },
];

export default function MembershipActivity({ activity, palette, reportsHref }) {
    const data = useMemo(() => activity.labels.map((label, index) => ({
        label,
        active: activity.series.active[index] ?? 0,
        expiring: activity.series.expiring[index] ?? 0,
        overdue: activity.series.overdue[index] ?? 0,
    })), [activity]);

    return (
        <section className="agr-card agr-activity" aria-label="Membership activity">
            <div className="agr-card-head">
                <h2 className="agr-card-title">Membership activity</h2>
                <a className="agr-card-link" href={reportsHref}>
                    View full report
                    <ArrowRight size={13} aria-hidden="true" />
                </a>
            </div>

            <ul className="agr-legend">
                {SERIES.map((series) => (
                    <li key={series.key}>
                        <span className="agr-swatch" style={{ background: palette[series.color] }} aria-hidden="true" />
                        {series.label}
                    </li>
                ))}
            </ul>

            {data.length === 0 ? (
                <p className="agr-empty">No memberships match these filters.</p>
            ) : (
                <div className="agr-chart" style={{ height: 200 }}>
                    <ResponsiveContainer width="100%" height="100%" initialDimension={{ width: 640, height: 200 }}>
                        <BarChart data={data} margin={{ top: 6, right: 6, bottom: 0, left: -14 }} barCategoryGap="28%">
                            <CartesianGrid stroke={palette.grid} vertical={false} />
                            <XAxis
                                dataKey="label"
                                tick={{ fill: palette.axis, fontSize: 10.5 }}
                                tickLine={false}
                                axisLine={{ stroke: palette.grid }}
                                interval={0}
                            />
                            <YAxis
                                tick={{ fill: palette.axis, fontSize: 11 }}
                                tickLine={false}
                                axisLine={false}
                                width={46}
                                tickFormatter={formatCompact}
                            />
                            <Tooltip
                                cursor={{ fill: palette.grid }}
                                content={<ChartTooltip format={(entry) => formatNumber(entry.value)} />}
                            />
                            {SERIES.map((series, index) => (
                                <Bar
                                    key={series.key}
                                    dataKey={series.key}
                                    name={series.label}
                                    stackId="memberships"
                                    fill={palette[series.color]}
                                    radius={index === SERIES.length - 1 ? [4, 4, 0, 0] : 0}
                                    isAnimationActive={false}
                                />
                            ))}
                        </BarChart>
                    </ResponsiveContainer>
                </div>
            )}

            <p className="agr-card-foot">
                Each membership is counted once per period, in its most serious state.
            </p>
        </section>
    );
}
