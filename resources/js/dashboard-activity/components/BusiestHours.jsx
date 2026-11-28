import React from 'react';

const HOUR_MARKS = [0, 4, 8, 12, 16, 20, 24];

const hourLabel = (hour) => {
    const h = hour % 24;
    if (h === 0) {
        return '12 AM';
    }
    if (h < 12) {
        return `${h} AM`;
    }
    if (h === 12) {
        return '12 PM';
    }
    return `${h - 12} PM`;
};

export default function BusiestHours({ data }) {
    const days = data?.days ?? [];
    const max = data?.max ?? 0;

    return (
        <div className="act-card act-widget">
            <div className="act-widget-head">
                <h2 className="act-widget-title">Busiest Hours (Last 7 Days)</h2>
                <span className="act-heat-legend" aria-hidden="true">
                    Low
                    {[1, 2, 3, 4, 5].map((level) => (
                        <span key={level} className={`act-heat-swatch is-l${level}`} />
                    ))}
                    High
                </span>
            </div>
            {max === 0 ? (
                <p className="act-widget-empty">No check-ins in the last 7 days.</p>
            ) : (
                <div className="act-heatmap" role="img" aria-label="Check-ins per hour over the last 7 days">
                    {days.map((day) => (
                        <div key={day.date} className="act-heat-row">
                            <span className="act-heat-day">{day.label}</span>
                            <div className="act-heat-cells">
                                {day.hours.map((count, hour) => {
                                    const level = count === 0 ? 0 : Math.min(5, Math.max(1, Math.ceil((count / max) * 5)));
                                    return (
                                        <span
                                            key={hour}
                                            className={`act-heat-cell is-l${level}`}
                                            title={`${day.label} ${hourLabel(hour)}: ${count} check-in${count === 1 ? '' : 's'}`}
                                        />
                                    );
                                })}
                            </div>
                        </div>
                    ))}
                    <div className="act-heat-row act-heat-axis">
                        <span className="act-heat-day" />
                        <div className="act-heat-cells act-heat-axis-labels">
                            {HOUR_MARKS.map((hour) => (
                                <span key={hour} style={{ left: `${(hour / 24) * 100}%` }}>{hourLabel(hour)}</span>
                            ))}
                        </div>
                    </div>
                </div>
            )}
        </div>
    );
}
