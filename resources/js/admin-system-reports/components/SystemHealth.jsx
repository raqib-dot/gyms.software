import React from 'react';
import { AlertTriangle, CheckCircle2 } from 'lucide-react';

export default function SystemHealth({ health }) {
    return (
        <section className="asr-card" aria-label="System health">
            <div className="asr-card-head">
                <div>
                    <h2 className="asr-card-title">System Health</h2>
                </div>
                <span className={`asr-health-overall is-${health.overall}`}>
                    {health.overall === 'operational'
                        ? 'All Systems Operational'
                        : `${health.issueCount} issue${health.issueCount === 1 ? '' : 's'} detected`}
                </span>
            </div>
            <div className="asr-health-list">
                {health.items.map((item) => {
                    const Icon = item.status === 'operational' ? CheckCircle2 : AlertTriangle;
                    return (
                        <div key={item.label} className={`asr-health-item is-${item.status}`} title={item.message}>
                            <Icon size={17} aria-hidden="true" />
                            {item.label}
                            <span className="asr-health-status">
                                {item.status === 'operational' ? 'Operational' : 'Needs attention'}
                            </span>
                        </div>
                    );
                })}
            </div>
            <p style={{ margin: '12px 0 0' }}>
                <a className="asr-card-link" href={health.href}>View detailed status</a>
            </p>
        </section>
    );
}
