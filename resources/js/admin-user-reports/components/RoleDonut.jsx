import React from 'react';
import { Cell, Pie, PieChart, ResponsiveContainer, Tooltip } from 'recharts';
import ChartTooltip from './ChartTooltip';
import { formatNumber, formatPct } from '../formatters';

export default function RoleDonut({ roles, palette }) {
    const data = roles.segments.filter((segment) => segment.count > 0);

    return (
        <section className="aur-card aur-roles" aria-label="Users by role">
            <div className="aur-card-head">
                <h2 className="aur-card-title">Users by role</h2>
            </div>

            <div className="aur-roles-body">
                <div className="aur-donut">
                    {data.length === 0 ? (
                        <p className="aur-empty">No users in range.</p>
                    ) : (
                        <ResponsiveContainer width="100%" height="100%" initialDimension={{ width: 170, height: 170 }}>
                            <PieChart>
                                <Pie
                                    data={data}
                                    dataKey="count"
                                    nameKey="label"
                                    innerRadius="68%"
                                    outerRadius="96%"
                                    paddingAngle={2}
                                    stroke="none"
                                    isAnimationActive={false}
                                >
                                    {data.map((segment) => (
                                        <Cell key={segment.key} fill={palette[segment.key]} />
                                    ))}
                                </Pie>
                                <Tooltip content={<ChartTooltip format={(entry) => formatNumber(entry.value)} />} />
                            </PieChart>
                        </ResponsiveContainer>
                    )}
                    <div className="aur-donut-centre">
                        <strong>{formatNumber(roles.total)}</strong>
                        <span>Total users</span>
                    </div>
                </div>

                <ul className="aur-roles-legend">
                    {roles.segments.map((segment) => (
                        <li key={segment.key}>
                            <span className="aur-swatch" style={{ background: palette[segment.key] }} aria-hidden="true" />
                            <span className="aur-roles-name">{segment.label}</span>
                            <span className="aur-roles-count">{formatNumber(segment.count)}</span>
                            <span className="aur-roles-pct">{formatPct(segment.pct, 0)}</span>
                        </li>
                    ))}
                </ul>
            </div>
        </section>
    );
}
