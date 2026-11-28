import React from 'react';

const WIDTH = 160;
const HEIGHT = 34;

/**
 * A plain line of the per-day figures behind the number above it. Fewer than
 * three days is not a shape worth drawing, so nothing renders.
 */
export default function Sparkline({ points = [], tone = 'blue' }) {
    if (points.length < 3) {
        return null;
    }

    const values = points.map((point) => Number(point.value) || 0);
    const highest = Math.max(...values);
    const lowest = Math.min(...values);
    const span = highest - lowest || 1;
    const step = WIDTH / (points.length - 1);

    const coordinates = values.map((value, index) => {
        const x = index * step;
        const y = HEIGHT - ((value - lowest) / span) * (HEIGHT - 6) - 3;

        return `${x.toFixed(1)},${y.toFixed(1)}`;
    });

    const area = `0,${HEIGHT} ${coordinates.join(' ')} ${WIDTH},${HEIGHT}`;

    return (
        <svg
            className="sch-spark"
            data-tone={tone}
            viewBox={`0 0 ${WIDTH} ${HEIGHT}`}
            preserveAspectRatio="none"
            role="img"
            aria-label={points.map((point) => `${point.label}: ${point.value}`).join(', ')}
        >
            <polygon className="sch-spark-area" points={area} />
            <polyline className="sch-spark-line" points={coordinates.join(' ')} />
        </svg>
    );
}
