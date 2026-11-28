import React from 'react';
import { AlertTriangle, CheckCircle2, Info, XCircle } from 'lucide-react';
import { formatRelativeTime } from '../formatters';

const icons = {
    warning: AlertTriangle,
    error: XCircle,
    info: Info,
    success: CheckCircle2,
};

export default function AlertsPanel({ alerts, serversHref }) {
    return (
        <section className="asr-card" aria-label="Recent system alerts">
            <div className="asr-card-head">
                <div>
                    <h2 className="asr-card-title">Recent System Alerts</h2>
                </div>
                <a className="asr-card-link" href={serversHref}>View all</a>
            </div>
            {alerts.length === 0 ? (
                <p className="asr-empty">No recent alerts.</p>
            ) : (
                <div className="asr-alerts">
                    {alerts.map((alert) => {
                        const Icon = icons[alert.severity] ?? Info;
                        return (
                            <a key={alert.id} className="asr-alert" href={alert.href}>
                                <span className={`asr-alert-icon is-${alert.severity}`}>
                                    <Icon size={17} aria-hidden="true" />
                                </span>
                                <span className="asr-alert-body">
                                    <p className="asr-alert-title">{alert.title}</p>
                                    <p className="asr-alert-time">{formatRelativeTime(alert.time)}</p>
                                </span>
                                <span className={`asr-badge is-${alert.severity}`}>{alert.severity}</span>
                            </a>
                        );
                    })}
                </div>
            )}
        </section>
    );
}
