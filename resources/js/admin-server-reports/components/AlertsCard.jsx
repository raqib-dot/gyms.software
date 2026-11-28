import React from 'react';
import { CircleAlert, TriangleAlert } from 'lucide-react';

export default function AlertsCard({ alerts, onSelectNode }) {
    return (
        <section className="asr-card asr-panel asr-list-card">
            <div className="asr-panel-head">
                <h2>
                    Active Alerts
                    {alerts.length > 0 && <span className="asr-count-badge">{alerts.length}</span>}
                </h2>
            </div>
            {alerts.length === 0 ? (
                <p className="asr-empty">No active alerts.</p>
            ) : (
                <ul className="asr-list">
                    {alerts.slice(0, 6).map((alert) => (
                        <li key={alert.id}>
                            <button type="button" className="asr-list-row" onClick={() => onSelectNode(alert.nodeId)}>
                                <span className={`asr-list-icon sev-${alert.severity}`} aria-hidden="true">
                                    {alert.severity === 'critical' ? <CircleAlert size={15} /> : <TriangleAlert size={15} />}
                                </span>
                                <span className="asr-list-body">
                                    <span className="asr-list-title">{alert.title}</span>
                                    <span className="asr-list-sub">{alert.node} — {alert.detail}</span>
                                </span>
                            </button>
                        </li>
                    ))}
                </ul>
            )}
            {alerts.length > 6 && (
                <p className="asr-list-more">And {alerts.length - 6} more in the CSV export.</p>
            )}
        </section>
    );
}
