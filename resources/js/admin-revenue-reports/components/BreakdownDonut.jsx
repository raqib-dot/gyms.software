import React, { useState } from 'react';
import { Cell, Pie, PieChart, ResponsiveContainer, Tooltip } from 'recharts';
import ChartTooltip from './ChartTooltip';
import Modal from './Modal';
import { formatMoney, formatMoneyCompact, formatTrendPct } from '../formatters';

export default function BreakdownDonut({ breakdown, palette, currency }) {
    const [expanded, setExpanded] = useState(false);
    const withValues = breakdown.categories.filter((category) => category.amount > 0);
    const chartData = withValues.length > 0 ? withValues : [];

    return (
        <section className="arr-card arr-panel arr-breakdown-panel">
            <div className="arr-panel-head">
                <div>
                    <h2>Revenue Breakdown</h2>
                    <p>Revenue by source</p>
                </div>
                <div className="arr-panel-actions">
                    <button type="button" className="arr-ghost-btn" onClick={() => setExpanded(true)}>
                        View Full Breakdown
                    </button>
                </div>
            </div>
            {breakdown.total <= 0 ? (
                <p className="arr-empty">No revenue in this period.</p>
            ) : (
                <div className="arr-breakdown-body">
                    <div className="arr-donut">
                        <ResponsiveContainer width="100%" height={190} initialDimension={{ width: 190, height: 190 }}>
                            <PieChart>
                                <Tooltip
                                    content={(
                                        <ChartTooltip format={(entry) => formatMoney(entry.value, currency)} />
                                    )}
                                />
                                <Pie
                                    data={chartData}
                                    dataKey="amount"
                                    nameKey="label"
                                    innerRadius="68%"
                                    outerRadius="100%"
                                    paddingAngle={2}
                                    strokeWidth={0}
                                    isAnimationActive={false}
                                >
                                    {chartData.map((category) => (
                                        <Cell
                                            key={category.key}
                                            fill={palette.donut[breakdown.categories.indexOf(category) % palette.donut.length]}
                                        />
                                    ))}
                                </Pie>
                            </PieChart>
                        </ResponsiveContainer>
                        <div className="arr-donut-center" aria-hidden="true">
                            <strong>{formatMoneyCompact(breakdown.total, currency)}</strong>
                            <span>Total</span>
                        </div>
                    </div>
                    <ul className="arr-breakdown-legend">
                        {breakdown.categories.map((category, i) => (
                            <li key={category.key}>
                                <span
                                    className="arr-legend-swatch"
                                    style={{ background: palette.donut[i % palette.donut.length] }}
                                    aria-hidden="true"
                                />
                                <span className="arr-legend-label">{category.label}</span>
                                <span className="arr-legend-amount">{formatMoney(category.amount, currency)}</span>
                                <span className="arr-legend-pct">{formatTrendPct(category.pct)}</span>
                            </li>
                        ))}
                    </ul>
                </div>
            )}
            {expanded && (
                <Modal title="Revenue Breakdown" subtitle="Revenue by source for the selected period" onClose={() => setExpanded(false)}>
                    <table className="arr-breakdown-table">
                        <thead>
                            <tr>
                                <th>Source</th>
                                <th>Amount</th>
                                <th>Share</th>
                            </tr>
                        </thead>
                        <tbody>
                            {breakdown.categories.map((category, i) => (
                                <tr key={category.key}>
                                    <td>
                                        <span
                                            className="arr-legend-swatch"
                                            style={{ background: palette.donut[i % palette.donut.length] }}
                                            aria-hidden="true"
                                        />
                                        {category.label}
                                    </td>
                                    <td>{formatMoney(category.amount, currency)}</td>
                                    <td>
                                        <span className="arr-share-track">
                                            <span
                                                className="arr-share-bar"
                                                style={{
                                                    width: `${Math.min(100, category.pct)}%`,
                                                    background: palette.donut[i % palette.donut.length],
                                                }}
                                            />
                                        </span>
                                        {formatTrendPct(category.pct)}
                                    </td>
                                </tr>
                            ))}
                            <tr className="arr-breakdown-total">
                                <td>Total</td>
                                <td>{formatMoney(breakdown.total, currency)}</td>
                                <td />
                            </tr>
                        </tbody>
                    </table>
                </Modal>
            )}
        </section>
    );
}
