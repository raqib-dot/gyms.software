import React from 'react';

/**
 * Shared recharts tooltip. `format` maps a series dataKey to a display value.
 */
export default function ChartTooltip({ active, payload, label, format }) {
    if (!active || !payload?.length) {
        return null;
    }

    return (
        <div className="asr-tooltip">
            {label != null && <p className="asr-tooltip-title">{label}</p>}
            <ul>
                {payload.map((entry) => (
                    <li key={entry.dataKey ?? entry.name}>
                        <span
                            className="asr-legend-swatch"
                            style={{ background: entry.color ?? entry.payload?.fill }}
                            aria-hidden="true"
                        />
                        {entry.name}
                        <strong>{format ? format(entry) : entry.value}</strong>
                    </li>
                ))}
            </ul>
        </div>
    );
}
