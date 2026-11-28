import React from 'react';
import { Cell, Pie, PieChart, ResponsiveContainer, Tooltip } from 'recharts';
import { Info } from 'lucide-react';
import ChartTooltip from './ChartTooltip';
import { formatNumber, formatPct } from '../formatters';

const SCORE_HINT = 'A weighted average of the gym states above: active counts 100, trial 75, paused 40, suspended 10.';

export default function HealthDonut({ health, palette }) {
    const data = health.segments.filter((segment) => segment.count > 0);
    const scoreTone = health.score >= 80 ? 'good' : health.score >= 55 ? 'warn' : 'risk';

    return (
        <section className="agr-card agr-health" aria-label="Gym health">
            <div className="agr-card-head">
                <h2 className="agr-card-title">Gym health</h2>
            </div>

            <div className="agr-health-body">
                <div className="agr-donut">
                    {data.length === 0 ? (
                        <p className="agr-empty">No gyms in range.</p>
                    ) : (
                        <ResponsiveContainer width="100%" height="100%" initialDimension={{ width: 150, height: 150 }}>
                            <PieChart>
                                <Pie
                                    data={data}
                                    dataKey="count"
                                    nameKey="label"
                                    innerRadius="66%"
                                    outerRadius="94%"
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
                    <div className="agr-donut-centre">
                        <strong>{formatNumber(health.total)}</strong>
                        <span>gyms</span>
                    </div>
                </div>

                <ul className="agr-health-legend">
                    {health.segments.map((segment) => (
                        <li key={segment.key}>
                            <span className="agr-swatch" style={{ background: palette[segment.key] }} aria-hidden="true" />
                            <span className="agr-health-name">{segment.label}</span>
                            <span className="agr-health-count">{formatNumber(segment.count)}</span>
                            <span className="agr-health-pct">{formatPct(segment.pct)}</span>
                        </li>
                    ))}
                </ul>
            </div>

            <div className="agr-score">
                <p className="agr-score-head">
                    <span>
                        Health score
                        <span className="agr-hint" tabIndex={0} role="note" aria-label={SCORE_HINT} data-tip={SCORE_HINT}>
                            <Info size={12} aria-hidden="true" />
                        </span>
                    </span>
                    <strong className={`tone-${scoreTone}`}>{health.score}/100</strong>
                </p>
                <div className="agr-score-track">
                    <div className={`agr-score-fill tone-${scoreTone}`} style={{ width: `${health.score}%` }} />
                </div>
            </div>
        </section>
    );
}
