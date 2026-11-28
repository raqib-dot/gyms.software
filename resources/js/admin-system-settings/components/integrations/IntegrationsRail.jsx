import React from 'react';
import { Badge } from '../ui.jsx';
import { relativeTime } from '../security/securityPrimitives.jsx';
import { HealthGauge } from '../email/EmailRail.jsx';
import { IntegrationIcon } from './integrationsShared.jsx';

const toneForCheck = (status) => {
    switch (status) {
        case 'pass':
            return 'green';
        case 'warn':
            return 'amber';
        case 'fail':
            return 'red';
        default:
            return 'neutral';
    }
};

const stateLabel = (status) => {
    switch (status) {
        case 'pass':
            return 'Pass';
        case 'warn':
            return 'Check';
        case 'fail':
            return 'Fail';
        default:
            return 'Not run';
    }
};

export function IntegrationHealthCard({ health, onViewReport }) {
    const hasScore = health && health.score !== null && health.score !== undefined;
    const breakdown = health?.breakdown || {};

    return (
        <section className="sys-panel" aria-labelledby="sys-int-health-title">
            <header className="sys-panel-head">
                <div className="sys-panel-title">
                    <h2 id="sys-int-health-title">Integration Health</h2>
                </div>
            </header>

            {hasScore ? (
                <>
                    <HealthGauge score={Number(health.score) || 0} level={health.level || ''} label="Integration health" />
                    <ul className="sys-int-breakdown">
                        <li className="is-green"><span className="sys-sec-health-dot" aria-hidden="true" />Healthy<em>{breakdown.healthy ?? 0}</em></li>
                        <li className="is-amber"><span className="sys-sec-health-dot" aria-hidden="true" />Warning<em>{breakdown.warning ?? 0}</em></li>
                        <li className="is-red"><span className="sys-sec-health-dot" aria-hidden="true" />Critical<em>{breakdown.critical ?? 0}</em></li>
                        <li className="is-neutral"><span className="sys-sec-health-dot" aria-hidden="true" />Inactive / Not configured<em>{breakdown.inactive ?? 0}</em></li>
                    </ul>
                    <ul className="sys-sec-health-list sys-eml-health-list">
                        {(health.checks || []).map((check) => (
                            <li key={check.key} className={`is-${toneForCheck(check.status)}`} title={check.detail}>
                                <span className="sys-sec-health-dot" aria-hidden="true" />
                                <span className="sys-eml-health-label">{check.label}</span>
                                <span className="sys-eml-health-state">{stateLabel(check.status)}</span>
                            </li>
                        ))}
                    </ul>
                    <button type="button" className="sys-sec-link" onClick={onViewReport}>
                        View health report &rarr;
                    </button>
                </>
            ) : (
                <p className="sys-int-card-note">Health has not been computed yet.</p>
            )}
        </section>
    );
}

export function RecentIntegrationActivityCard({ activity, integrations, viewAllUrl }) {
    const iconFor = (entry) => {
        const integration = integrations.find((row) => row.key === entry.integration);
        if (!integration) {
            return null;
        }
        return <IntegrationIcon icon={integration.icon} accent={integration.accent} size={13} />;
    };

    return (
        <section className="sys-panel" aria-labelledby="sys-int-activity-title">
            <header className="sys-panel-head">
                <div className="sys-panel-title">
                    <h2 id="sys-int-activity-title">Recent Integration Activity</h2>
                </div>
                {viewAllUrl ? <a className="sys-sec-link" href={viewAllUrl}>View All</a> : null}
            </header>

            {(activity || []).length === 0 ? (
                <p className="sys-int-card-note">No integration activity has been recorded yet.</p>
            ) : (
                <ul className="sys-int-activity">
                    {activity.map((entry) => (
                        <li key={entry.id}>
                            {iconFor(entry)}
                            <div>
                                <strong>
                                    {entry.title}
                                    {entry.severity === 'danger' ? <Badge tone="red">Failed</Badge> : null}
                                    {entry.severity === 'warning' ? <Badge tone="amber">Warning</Badge> : null}
                                </strong>
                                {entry.detail ? <p>{entry.detail}</p> : null}
                            </div>
                            <time>{entry.createdAt ? relativeTime(entry.createdAt) : ''}</time>
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}
