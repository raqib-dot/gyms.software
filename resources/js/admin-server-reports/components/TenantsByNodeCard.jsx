import React from 'react';
import { formatNumber } from '../formatters';

export default function TenantsByNodeCard({ nodes, onSelectNode }) {
    const rows = [...nodes].sort((a, b) => b.tenants - a.tenants);
    const max = Math.max(1, ...rows.map((node) => node.tenants));

    return (
        <section className="asr-card asr-panel asr-chart-card">
            <div className="asr-panel-head">
                <div>
                    <h2>Tenants by Node</h2>
                    <p>Gyms hosted per node</p>
                </div>
            </div>
            <ul className="asr-bar-list">
                {rows.slice(0, 6).map((node) => (
                    <li key={node.id}>
                        <button type="button" className="asr-bar-row" onClick={() => onSelectNode(node.id)}>
                            <span className="asr-bar-name">{node.name}</span>
                            <span className="asr-usage-bar tone-plain">
                                <span style={{ width: `${(node.tenants / max) * 100}%` }} />
                            </span>
                            <span className="asr-bar-value">
                                {formatNumber(node.tenants)}
                                {node.maxTenants != null && <span className="asr-cell-muted"> / {formatNumber(node.maxTenants)}</span>}
                            </span>
                        </button>
                    </li>
                ))}
                {rows.length === 0 && <li className="asr-empty">No nodes registered.</li>}
            </ul>
        </section>
    );
}
