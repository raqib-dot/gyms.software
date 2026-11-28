import React from 'react';
import {
    CartesianGrid,
    Line,
    LineChart,
    Legend,
    ResponsiveContainer,
    Tooltip,
    XAxis,
    YAxis,
} from 'recharts';
import { formatClock } from '../formatters';

function TrendTooltip({ active, payload, label }) {
    if (!active || !payload?.length) {
        return null;
    }
    return (
        <div className="asr-tooltip">
            <p className="asr-tooltip-label">{label}</p>
            {payload.map((entry) => (
                <p key={entry.dataKey}>
                    <span className="asr-tooltip-dot" style={{ background: entry.stroke }} aria-hidden="true" />
                    {entry.name}: {entry.value != null ? `${entry.value}%` : '—'}
                </p>
            ))}
        </div>
    );
}

export default function ClusterTrendCard({ trend, palette }) {
    const points = trend.map((point) => ({ ...point, label: formatClock(point.t) }));
    const hasData = points.filter((point) => point.cpu != null || point.ram != null).length >= 2;

    return (
        <section className="asr-card asr-panel asr-chart-card">
            <div className="asr-panel-head">
                <div>
                    <h2>Performance Trend</h2>
                    <p>Cluster average, 5-minute samples</p>
                </div>
            </div>
            {hasData ? (
                <div className="asr-chart-body">
                    <ResponsiveContainer width="100%" height={190} initialDimension={{ width: 420, height: 190 }}>
                        <LineChart data={points} margin={{ top: 4, right: 8, bottom: 0, left: -14 }}>
                            <CartesianGrid stroke={palette.grid} vertical={false} />
                            <XAxis
                                dataKey="label"
                                stroke={palette.axis}
                                fontSize={11}
                                tickLine={false}
                                axisLine={false}
                                interval="preserveStartEnd"
                                minTickGap={40}
                            />
                            <YAxis
                                stroke={palette.axis}
                                fontSize={11}
                                tickLine={false}
                                axisLine={false}
                                domain={[0, 100]}
                                tickFormatter={(value) => `${value}%`}
                            />
                            <Tooltip content={<TrendTooltip />} cursor={{ stroke: palette.axis, strokeDasharray: '4 4' }} />
                            <Legend iconType="plainline" wrapperStyle={{ fontSize: 11.5 }} />
                            <Line type="monotone" dataKey="cpu" name="CPU" stroke={palette.line} strokeWidth={2} dot={false} connectNulls />
                            <Line type="monotone" dataKey="ram" name="RAM" stroke={palette.secondLine} strokeWidth={2} dot={false} connectNulls />
                        </LineChart>
                    </ResponsiveContainer>
                </div>
            ) : (
                <p className="asr-empty">Trend history builds up as node heartbeats arrive.</p>
            )}
        </section>
    );
}
