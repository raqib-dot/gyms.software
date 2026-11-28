import React, { useMemo } from 'react';

/**
 * Small area chart for live monitoring trends. Points are { t: epochSeconds,
 * v: number }; renders nothing meaningful below two points.
 */
export default function TrendChart({ points, unit = '', ariaLabel }) {
    const chart = useMemo(() => {
        const usable = (points ?? []).filter((point) => point.v != null && Number.isFinite(point.v));
        if (usable.length < 2) {
            return null;
        }

        const width = 560;
        const height = 150;
        const padX = 6;
        const padY = 12;
        const minT = usable[0].t;
        const maxT = usable[usable.length - 1].t;
        const maxV = Math.max(...usable.map((point) => point.v));
        const scaleMax = maxV <= 0 ? 1 : maxV * 1.15;
        const spanT = Math.max(1, maxT - minT);

        const coords = usable.map((point) => ({
            x: padX + ((point.t - minT) / spanT) * (width - padX * 2),
            y: height - padY - (point.v / scaleMax) * (height - padY * 2),
        }));

        const line = coords.map((coord, index) => `${index === 0 ? 'M' : 'L'}${coord.x.toFixed(1)},${coord.y.toFixed(1)}`).join(' ');
        const area = `${line} L${coords[coords.length - 1].x.toFixed(1)},${height - 2} L${coords[0].x.toFixed(1)},${height - 2} Z`;

        const timeLabel = (epoch) => new Date(epoch * 1000).toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit' });

        return {
            width,
            height,
            line,
            area,
            yTicks: [scaleMax, scaleMax / 2, 0],
            startLabel: timeLabel(minT),
            midLabel: timeLabel(Math.round((minT + maxT) / 2)),
            endLabel: timeLabel(maxT),
        };
    }, [points]);

    if (!chart) {
        return <p className="snv-chart-empty">Not enough samples yet — data appears as heartbeats arrive.</p>;
    }

    return (
        <div className="snv-chart">
            <div className="snv-chart-yaxis" aria-hidden="true">
                {chart.yTicks.map((tick) => (
                    <span key={tick}>{Math.round(tick)}{unit}</span>
                ))}
            </div>
            <div className="snv-chart-plot">
                <svg viewBox={`0 0 ${chart.width} ${chart.height}`} preserveAspectRatio="none" role="img" aria-label={ariaLabel}>
                    <defs>
                        <linearGradient id="snv-chart-fill" x1="0" y1="0" x2="0" y2="1">
                            <stop offset="0%" stopColor="currentColor" stopOpacity="0.28" />
                            <stop offset="100%" stopColor="currentColor" stopOpacity="0.02" />
                        </linearGradient>
                    </defs>
                    <path d={chart.area} fill="url(#snv-chart-fill)" stroke="none" />
                    <path d={chart.line} fill="none" stroke="currentColor" strokeWidth="2" strokeLinejoin="round" strokeLinecap="round" />
                </svg>
                <div className="snv-chart-xaxis" aria-hidden="true">
                    <span>{chart.startLabel}</span>
                    <span>{chart.midLabel}</span>
                    <span>{chart.endLabel}</span>
                </div>
            </div>
        </div>
    );
}
