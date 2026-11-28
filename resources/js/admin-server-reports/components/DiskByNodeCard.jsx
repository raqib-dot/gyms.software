import React from 'react';
import { formatGb, formatPct } from '../formatters';

const tone = (pct) => {
    if (pct == null) {
        return 'none';
    }
    if (pct >= 90) {
        return 'risk';
    }
    if (pct >= 75) {
        return 'warn';
    }
    return 'good';
};

export default function DiskByNodeCard({ nodes, onSelectNode }) {
    const rows = [...nodes].sort((a, b) => (b.diskUsedPct ?? -1) - (a.diskUsedPct ?? -1));

    return (
        <section className="asr-card asr-panel asr-chart-card">
            <div className="asr-panel-head">
                <div>
                    <h2>Disk Usage by Node</h2>
                    <p>Percent of disk used</p>
                </div>
            </div>
            <ul className="asr-bar-list">
                {rows.slice(0, 6).map((node) => (
                    <li key={node.id}>
                        <button type="button" className="asr-bar-row" onClick={() => onSelectNode(node.id)}>
                            <span className="asr-bar-name">{node.name}</span>
                            {node.diskUsedPct != null ? (
                                <>
                                    <span className={`asr-usage-bar tone-${tone(node.diskUsedPct)}`}>
                                        <span style={{ width: `${Math.min(100, node.diskUsedPct)}%` }} />
                                    </span>
                                    <span className="asr-bar-value">{formatPct(node.diskUsedPct, 0)}</span>
                                </>
                            ) : (
                                <span className="asr-bar-value asr-cell-muted">
                                    {node.diskFreeGb != null ? `${formatGb(node.diskFreeGb)} free` : 'no data'}
                                </span>
                            )}
                        </button>
                    </li>
                ))}
                {rows.length === 0 && <li className="asr-empty">No nodes registered.</li>}
            </ul>
        </section>
    );
}
