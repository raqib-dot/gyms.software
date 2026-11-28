import React from 'react';
import { AlertTriangle, CheckCircle2, Clock3, XCircle } from 'lucide-react';
import { relativeTime } from '../security/securityPrimitives.jsx';
import { HealthGauge } from '../email/EmailRail.jsx';
import { formatPence } from './SmsCards.jsx';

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

export function SmsHealthCard({ health, onViewReport }) {
    const hasScore = health && health.score !== null && health.score !== undefined;

    return (
        <section className="sys-panel" aria-labelledby="sys-sms-health-title">
            <header className="sys-panel-head">
                <div className="sys-panel-title">
                    <h2 id="sys-sms-health-title">SMS Health</h2>
                </div>
            </header>

            {hasScore ? (
                <>
                    <HealthGauge score={Number(health.score) || 0} level={health.level || ''} label="SMS health" />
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
                        View full report &rarr;
                    </button>
                </>
            ) : (
                <div className="sys-sec-health-empty">
                    <p><strong>Not yet assessed</strong></p>
                    <p>Run Test Connection to build the health score from live checks.</p>
                </div>
            )}
        </section>
    );
}

const ACTIVITY_ICONS = {
    ok: CheckCircle2,
    warning: Clock3,
    danger: XCircle,
};

export function RecentSmsActivityCard({ activity, viewAllUrl }) {
    return (
        <section className="sys-panel" aria-labelledby="sys-sms-activity-title">
            <header className="sys-panel-head">
                <div className="sys-panel-title">
                    <h2 id="sys-sms-activity-title">Recent SMS Activity</h2>
                </div>
            </header>

            {activity.length === 0 ? (
                <p className="sys-sec-empty">No SMS has been logged on this node yet.</p>
            ) : (
                <ul className="sys-sec-event-list sys-eml-activity-list">
                    {activity.map((entry) => {
                        const Icon = ACTIVITY_ICONS[entry.severity] || AlertTriangle;
                        const fullTimestamp = entry.createdAt ? new Date(entry.createdAt).toLocaleString() : '';

                        return (
                            <li key={entry.id} className={`is-${entry.severity}`} title={fullTimestamp}>
                                <Icon size={14} aria-hidden="true" />
                                <div className="sys-sec-event-copy">
                                    <strong>{entry.title}</strong>
                                    {entry.detail ? <span>{entry.detail}</span> : null}
                                </div>
                                <time dateTime={entry.createdAt || undefined} aria-label={fullTimestamp || undefined}>
                                    {relativeTime(entry.createdAt)}
                                </time>
                            </li>
                        );
                    })}
                </ul>
            )}

            <a className="sys-sec-link" href={viewAllUrl}>View all &rarr;</a>
        </section>
    );
}

export function SmsUsageCard({ usage, smsPackagesUrl }) {
    const used = Number(usage.usedPence || 0);
    const remaining = Number(usage.remainingPence || 0);
    const total = used + remaining;
    const usedShare = total > 0 ? Math.round((used / total) * 1000) / 10 : 0;

    return (
        <section className="sys-panel" aria-labelledby="sys-sms-usage-title">
            <header className="sys-panel-head">
                <div className="sys-panel-title">
                    <h2 id="sys-sms-usage-title">SMS Usage</h2>
                </div>
                <a className="sys-view-all" href={smsPackagesUrl}>View SMS Packages</a>
            </header>

            <p className="sys-sms-usage-headline">
                <strong>{Number(usage.messages || 0).toLocaleString()}</strong> messages
                &middot; {Number(usage.segments || 0).toLocaleString()} segments
            </p>
            <p className="sys-sms-usage-sub">Sent in the last {usage.windowDays} days</p>

            {total > 0 ? (
                <>
                    <div
                        className="sys-sms-usage-bar"
                        role="img"
                        aria-label={`Credit spent ${formatPence(used)}, remaining ${formatPence(remaining)}`}
                    >
                        <span style={{ width: `${usedShare}%` }} />
                    </div>
                    <ul className="sys-eml-delivery-legend">
                        <li>
                            <span className="sys-eml-queue-dot is-blue" aria-hidden="true" />
                            Spent ({usage.windowDays}d)
                            <strong>{formatPence(used)}</strong>
                        </li>
                        <li>
                            <span className="sys-eml-queue-dot is-green" aria-hidden="true" />
                            Remaining credit
                            <strong>{formatPence(remaining)}</strong>
                        </li>
                    </ul>
                </>
            ) : (
                <p className="sys-sec-empty">No gym has SMS credit on this node yet.</p>
            )}
        </section>
    );
}
