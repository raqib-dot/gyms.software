import React from 'react';

/**
 * Tiny inline trend line for the metrics table. Points with null values are
 * skipped; needs at least two real values to draw anything.
 */
export default function Sparkline({ values, color, width = 110, height = 28 }) {
    const points = (values ?? [])
        .map((value, index) => ({ value, index }))
        .filter((point) => point.value != null && !Number.isNaN(Number(point.value)));

    if (points.length < 2) {
        return <span className="asr-spark-empty">collecting…</span>;
    }

    const min = Math.min(...points.map((p) => p.value));
    const max = Math.max(...points.map((p) => p.value));
    const range = max - min || 1;
    const lastIndex = (values.length - 1) || 1;
    const pad = 3;

    const path = points
        .map((point, i) => {
            const x = pad + (point.index / lastIndex) * (width - pad * 2);
            const y = pad + (1 - (point.value - min) / range) * (height - pad * 2);
            return `${i === 0 ? 'M' : 'L'}${x.toFixed(1)},${y.toFixed(1)}`;
        })
        .join(' ');

    return (
        <svg
            className="asr-spark"
            width={width}
            height={height}
            viewBox={`0 0 ${width} ${height}`}
            role="img"
            aria-label="Trend over the last 24 hours"
        >
            <path d={path} fill="none" stroke={color} strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round" />
        </svg>
    );
}
