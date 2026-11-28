import React, { useId } from 'react';

/**
 * A six-point line of monthly member counts. Flat runs still draw a line
 * through the middle rather than collapsing onto the floor of the box.
 */
export function Sparkline({ points = [], color = 'currentColor', width = 92, height = 30 }) {
    const gradientId = useId();
    const values = points.map((point) => Number(point.value) || 0);

    if (values.length < 2) {
        return <span className="pln-spark-empty" aria-hidden="true">—</span>;
    }

    const top = Math.max(...values);
    const bottom = Math.min(...values);
    const span = top - bottom;
    const stepX = width / (values.length - 1);

    const y = (value) => {
        if (span === 0) {
            return height / 2;
        }

        return height - 3 - ((value - bottom) / span) * (height - 6);
    };

    const line = values.map((value, index) => `${index === 0 ? 'M' : 'L'}${(index * stepX).toFixed(1)},${y(value).toFixed(1)}`).join(' ');
    const area = `${line} L${width},${height} L0,${height} Z`;
    const label = points.map((point) => `${point.label}: ${point.value}`).join(', ');

    return (
        <svg
            className="pln-spark"
            viewBox={`0 0 ${width} ${height}`}
            preserveAspectRatio="none"
            role="img"
            aria-label={`Members by month — ${label}`}
        >
            <defs>
                <linearGradient id={gradientId} x1="0" y1="0" x2="0" y2="1">
                    <stop offset="0%" stopColor={color} stopOpacity="0.22" />
                    <stop offset="100%" stopColor={color} stopOpacity="0" />
                </linearGradient>
            </defs>
            <path d={area} fill={`url(#${gradientId})`} />
            <path d={line} fill="none" stroke={color} strokeWidth="1.6" strokeLinecap="round" strokeLinejoin="round" />
        </svg>
    );
}

/** A ring showing one plan's share of the gym's monthly income. */
export function Donut({ value = 0, color = '#006bff', size = 34 }) {
    const radius = (size - 5) / 2;
    const circumference = 2 * Math.PI * radius;
    const filled = Math.max(0, Math.min(100, Number(value) || 0));

    return (
        <svg
            className="pln-donut"
            width={size}
            height={size}
            viewBox={`0 0 ${size} ${size}`}
            role="img"
            aria-label={`${filled}% of monthly income`}
        >
            <circle
                cx={size / 2}
                cy={size / 2}
                r={radius}
                fill="none"
                stroke="currentColor"
                strokeWidth="4"
                className="pln-donut-track"
            />
            <circle
                cx={size / 2}
                cy={size / 2}
                r={radius}
                fill="none"
                stroke={color}
                strokeWidth="4"
                strokeLinecap="round"
                strokeDasharray={`${(circumference * filled) / 100} ${circumference}`}
                transform={`rotate(-90 ${size / 2} ${size / 2})`}
            />
        </svg>
    );
}
