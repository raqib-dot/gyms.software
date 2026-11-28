import React, { useMemo, useState } from 'react';
import { formatNumber } from '../../admin-server-nodes/formatters';

const formatSeconds = (value) => {
    if (value == null || Number.isNaN(Number(value))) {
        return '—';
    }
    const seconds = Number(value);
    if (seconds < 60) {
        return `${seconds.toFixed(2).replace(/\.?0+$/, '')}s`;
    }
    const minutes = Math.floor(seconds / 60);
    return `${minutes}m ${Math.round(seconds % 60)}s`;
};

function Delta({ value, suffix, goodWhenDown = false }) {
    if (value == null || value === 0) {
        return <span className="csq-delta is-flat">–</span>;
    }
    const isUp = value > 0;
    const isGood = goodWhenDown ? !isUp : isUp;
    return (
        <span className={`csq-delta ${isGood ? 'is-good' : 'is-bad'}`}>
            <svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="3" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
                {isUp
                    ? <polyline points="4 16 12 8 20 16" />
                    : <polyline points="4 8 12 16 20 8" />}
            </svg>
            {Math.abs(value)}{suffix}
        </span>
    );
}

export default function PerformanceCard({ performance }) {
    const windows = Array.isArray(performance) ? performance : [];
    const [windowKey, setWindowKey] = useState('24h');
    const active = useMemo(
        () => windows.find((window) => window.key === windowKey) ?? windows[0] ?? null,
        [windows, windowKey],
    );

    return (
        <section className="csq-card csq-panel">
            <header className="csq-card-head">
                <h2>Sync Performance</h2>
                <div className="csq-seg-toggle" role="tablist" aria-label="Performance window">
                    {windows.map((window) => (
                        <button
                            key={window.key}
                            type="button"
                            role="tab"
                            aria-selected={active?.key === window.key}
                            className={active?.key === window.key ? 'is-active' : undefined}
                            onClick={() => setWindowKey(window.key)}
                        >
                            {window.label}
                        </button>
                    ))}
                </div>
            </header>

            {active ? (
                <div className="csq-perf-grid">
                    <div className="csq-perf-tile">
                        <p className="csq-perf-label">Success Rate</p>
                        <p className="csq-perf-value">{active.successRate != null ? `${active.successRate}%` : '—'}</p>
                        <Delta value={active.deltas?.successRate} suffix="%" />
                    </div>
                    <div className="csq-perf-tile">
                        <p className="csq-perf-label">Avg. Processing Time</p>
                        <p className="csq-perf-value">{formatSeconds(active.avgSeconds)}</p>
                        <Delta value={active.deltas?.avgSeconds} suffix="s" goodWhenDown />
                    </div>
                    <div className="csq-perf-tile">
                        <p className="csq-perf-label">Total Processed</p>
                        <p className="csq-perf-value">{formatNumber(active.processed)}</p>
                        <Delta value={active.deltas?.processed} suffix="" />
                    </div>
                </div>
            ) : (
                <p className="csq-empty">No delivery activity recorded yet.</p>
            )}

            {active && active.processed === 0 ? (
                <p className="csq-footnote">No jobs finished in this window.</p>
            ) : null}
        </section>
    );
}
