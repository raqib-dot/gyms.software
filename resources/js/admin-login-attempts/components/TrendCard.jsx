import React, { useMemo, useRef, useState } from 'react';
import { formatNumber } from '../formatters';

const SERIES = [
    { key: 'success', label: 'Successful' },
    { key: 'failed', label: 'Failed' },
    { key: 'blocked', label: 'Blocked' },
];

const WIDTH = 640;
const HEIGHT = 240;
const PAD = { top: 14, right: 14, bottom: 30, left: 46 };

const niceCeil = (value) => {
    if (value <= 10) return 10;
    const magnitude = 10 ** Math.floor(Math.log10(value));
    const normalized = value / magnitude;
    const step = normalized <= 1 ? 1 : normalized <= 2 ? 2 : normalized <= 5 ? 5 : 10;
    return step * magnitude;
};

const shortNumber = (value) => {
    if (value >= 1000000) return `${(value / 1000000).toFixed(1).replace(/\.0$/, '')}M`;
    if (value >= 1000) return `${(value / 1000).toFixed(1).replace(/\.0$/, '')}K`;
    return String(value);
};

export default function TrendCard({ trend, dayOptions, onDaysChange }) {
    const svgRef = useRef(null);
    const [hoverIndex, setHoverIndex] = useState(null);

    const labels = trend?.labels ?? [];
    const pointCount = labels.length;

    const geometry = useMemo(() => {
        if (!pointCount) {
            return null;
        }
        const plotWidth = WIDTH - PAD.left - PAD.right;
        const plotHeight = HEIGHT - PAD.top - PAD.bottom;
        const rawMax = Math.max(1, ...SERIES.flatMap((series) => trend?.series?.[series.key] ?? []));
        const max = niceCeil(rawMax);
        const x = (index) => PAD.left + (pointCount === 1 ? plotWidth / 2 : (index / (pointCount - 1)) * plotWidth);
        const y = (value) => PAD.top + plotHeight - (value / max) * plotHeight;

        const paths = {};
        SERIES.forEach((series) => {
            const values = trend?.series?.[series.key] ?? [];
            paths[series.key] = values
                .map((value, index) => `${index === 0 ? 'M' : 'L'}${x(index).toFixed(1)},${y(value).toFixed(1)}`)
                .join(' ');
        });

        const successValues = trend?.series?.success ?? [];
        const areaPath = successValues.length
            ? `${successValues.map((value, index) => `${index === 0 ? 'M' : 'L'}${x(index).toFixed(1)},${y(value).toFixed(1)}`).join(' ')} L${x(successValues.length - 1).toFixed(1)},${(PAD.top + plotHeight).toFixed(1)} L${x(0).toFixed(1)},${(PAD.top + plotHeight).toFixed(1)} Z`
            : null;

        const gridValues = [0, 0.25, 0.5, 0.75, 1].map((fraction) => Math.round(max * fraction));
        // Label roughly every ~1/7th of the axis so 30-day views don't collide.
        const labelStep = Math.max(1, Math.ceil(pointCount / 7));

        return { x, y, max, paths, areaPath, gridValues, labelStep, plotHeight };
    }, [trend, pointCount]);

    const handleMove = (event) => {
        if (!svgRef.current || !pointCount) {
            return;
        }
        const rect = svgRef.current.getBoundingClientRect();
        const relativeX = ((event.clientX - rect.left) / rect.width) * WIDTH;
        const plotWidth = WIDTH - PAD.left - PAD.right;
        const fraction = (relativeX - PAD.left) / plotWidth;
        const index = Math.round(fraction * (pointCount - 1));
        setHoverIndex(Math.max(0, Math.min(pointCount - 1, index)));
    };

    if (!geometry) {
        return (
            <section className="la-card la-panel la-trend">
                <div className="la-card-head">
                    <h2>Login attempts over time</h2>
                </div>
                <p className="la-empty">No attempts recorded in this window.</p>
            </section>
        );
    }

    const hoverX = hoverIndex !== null ? geometry.x(hoverIndex) : null;
    const tooltipOnRight = hoverIndex !== null && hoverIndex < pointCount / 2;

    return (
        <section className="la-card la-panel la-trend">
            <div className="la-card-head">
                <h2>Login attempts over time</h2>
                <label className="la-select-wrap">
                    <span className="la-visually-hidden">Chart window</span>
                    <select
                        className="la-select"
                        value={trend?.days ?? 7}
                        onChange={(event) => onDaysChange(Number(event.target.value))}
                    >
                        {dayOptions.map((days) => (
                            <option key={days} value={days}>Last {days} days</option>
                        ))}
                    </select>
                </label>
            </div>

            <div className="la-legend">
                {SERIES.map((series) => (
                    <span key={series.key} className="la-legend-item">
                        <span className={`la-swatch is-${series.key}`} aria-hidden="true" />
                        {series.label}
                        <strong>{formatNumber(trend?.totals?.[series.key])}</strong>
                    </span>
                ))}
            </div>

            <div className="la-chart-wrap">
                <svg
                    ref={svgRef}
                    className="la-trend-svg"
                    viewBox={`0 0 ${WIDTH} ${HEIGHT}`}
                    role="img"
                    aria-label={`Daily login attempts for the last ${trend?.days} days, split by outcome`}
                    onMouseMove={handleMove}
                    onMouseLeave={() => setHoverIndex(null)}
                >
                    {geometry.gridValues.map((value) => (
                        <g key={value}>
                            <line
                                className="la-gridline"
                                x1={PAD.left}
                                x2={WIDTH - PAD.right}
                                y1={geometry.y(value)}
                                y2={geometry.y(value)}
                            />
                            <text className="la-axis-text" x={PAD.left - 8} y={geometry.y(value) + 4} textAnchor="end">
                                {shortNumber(value)}
                            </text>
                        </g>
                    ))}

                    {labels.map((label, index) => (
                        index % geometry.labelStep === 0 ? (
                            <text
                                key={label + index}
                                className="la-axis-text"
                                x={geometry.x(index)}
                                y={HEIGHT - 8}
                                textAnchor="middle"
                            >
                                {label}
                            </text>
                        ) : null
                    ))}

                    {geometry.areaPath ? <path className="la-area is-success" d={geometry.areaPath} /> : null}
                    {SERIES.map((series) => (
                        <path key={series.key} className={`la-line is-${series.key}`} d={geometry.paths[series.key]} />
                    ))}

                    {hoverX !== null ? (
                        <g>
                            <line className="la-crosshair" x1={hoverX} x2={hoverX} y1={PAD.top} y2={PAD.top + geometry.plotHeight} />
                            {SERIES.map((series) => (
                                <circle
                                    key={series.key}
                                    className={`la-hover-dot is-${series.key}`}
                                    cx={hoverX}
                                    cy={geometry.y(trend?.series?.[series.key]?.[hoverIndex] ?? 0)}
                                    r="4"
                                />
                            ))}
                        </g>
                    ) : null}
                </svg>

                {hoverIndex !== null ? (
                    <div
                        className="la-tooltip"
                        style={{
                            left: `${(hoverX / WIDTH) * 100}%`,
                            transform: tooltipOnRight ? 'translate(12px, 0)' : 'translate(calc(-100% - 12px), 0)',
                        }}
                    >
                        <p className="la-tooltip-title">{labels[hoverIndex]}</p>
                        {SERIES.map((series) => (
                            <p key={series.key} className="la-tooltip-row">
                                <span className={`la-swatch is-${series.key}`} aria-hidden="true" />
                                {series.label}
                                <strong>{formatNumber(trend?.series?.[series.key]?.[hoverIndex])}</strong>
                            </p>
                        ))}
                    </div>
                ) : null}
            </div>
        </section>
    );
}
