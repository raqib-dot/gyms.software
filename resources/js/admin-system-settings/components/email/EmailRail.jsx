import React from 'react';
import { AlertTriangle, CheckCircle2, Clock3, XCircle } from 'lucide-react';
import { relativeTime } from '../security/securityPrimitives.jsx';

export function EmailHealthCard({ health, onViewReport }) {
    const hasScore = health && health.score !== null && health.score !== undefined;

    return (
        <section className="sys-panel" aria-labelledby="sys-eml-health-title">
            <header className="sys-panel-head">
                <div className="sys-panel-title">
                    <h2 id="sys-eml-health-title">Email Health</h2>
                </div>
            </header>

            {hasScore ? (
                <>
                    <HealthGauge score={Number(health.score) || 0} level={health.level || ''} />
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
                        View full report →
                    </button>
                </>
            ) : (
                <div className="sys-sec-health-empty">
                    <p><strong>Not yet assessed</strong></p>
                    <p>Run Test Connection and Check Authentication to build the health score from live checks.</p>
                </div>
            )}
        </section>
    );
}

export function HealthGauge({ score, level, label = 'Email health' }) {
    const radius = 44;
    const circumference = 2 * Math.PI * radius;
    const clamped = Math.max(0, Math.min(100, score));
    const dash = (clamped / 100) * circumference;
    const tone = clamped >= 90 ? 'green' : (clamped >= 75 ? 'blue' : (clamped >= 50 ? 'amber' : 'red'));

    return (
        <div className={`sys-sec-gauge is-${tone}`} role="img" aria-label={`${label} ${clamped}% — ${level}`}>
            <svg viewBox="0 0 110 110" width="112" height="112">
                <circle className="sys-sec-gauge-track" cx="55" cy="55" r={radius} fill="none" strokeWidth="9" />
                <circle
                    className="sys-sec-gauge-value"
                    cx="55"
                    cy="55"
                    r={radius}
                    fill="none"
                    strokeWidth="9"
                    strokeLinecap="round"
                    strokeDasharray={`${dash} ${circumference - dash}`}
                    transform="rotate(-90 55 55)"
                />
            </svg>
            <div className="sys-sec-gauge-text">
                <strong>{clamped}%</strong>
                <span>{level}</span>
            </div>
        </div>
    );
}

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

const ACTIVITY_ICONS = {
    ok: CheckCircle2,
    warning: Clock3,
    danger: XCircle,
};

export function RecentEmailActivityCard({ activity, viewAllUrl }) {
    return (
        <section className="sys-panel" aria-labelledby="sys-eml-activity-title">
            <header className="sys-panel-head">
                <div className="sys-panel-title">
                    <h2 id="sys-eml-activity-title">Recent Email Activity</h2>
                </div>
            </header>

            {activity.length === 0 ? (
                <p className="sys-sec-empty">No emails have been logged yet.</p>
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

            <a className="sys-sec-link" href={viewAllUrl}>View all →</a>
        </section>
    );
}

export function EmailQueueSummaryCard({ queue, viewQueueUrl }) {
    const rows = [
        { key: 'queued', label: 'Queued', value: queue.queued, tone: 'blue' },
        { key: 'sending', label: 'Sending', value: queue.sending, tone: 'amber' },
        { key: 'sent', label: 'Sent (Last 1h)', value: queue.sentLastHour, tone: 'green' },
        { key: 'failed', label: 'Failed (Last 1h)', value: queue.failedLastHour, tone: 'red' },
    ];

    const delivery = queue.delivery || null;

    return (
        <section className="sys-panel" aria-labelledby="sys-eml-queue-title">
            <header className="sys-panel-head">
                <div className="sys-panel-title">
                    <h2 id="sys-eml-queue-title">Email Queue Summary</h2>
                </div>
                <a className="sys-view-all" href={viewQueueUrl}>View Queue</a>
            </header>

            <ul className="sys-eml-queue-rows">
                {rows.map((row) => (
                    <li key={row.key}>
                        <span className={`sys-eml-queue-dot is-${row.tone}`} aria-hidden="true" />
                        <span className="sys-eml-queue-label">{row.label}</span>
                        <strong className="sys-eml-queue-value">{Number(row.value || 0).toLocaleString()}</strong>
                    </li>
                ))}
            </ul>

            <h3 className="sys-eml-queue-subhead">Delivery Performance (30 days)</h3>
            {delivery ? (
                <>
                    <div
                        className="sys-eml-delivery-bar"
                        role="img"
                        aria-label={`Delivered ${delivery.delivered}%, bounced ${delivery.bounced}%, failed ${delivery.failed}%`}
                    >
                        <span className="is-delivered" style={{ width: `${delivery.delivered}%` }} />
                        <span className="is-bounced" style={{ width: `${delivery.bounced}%` }} />
                        <span className="is-failed" style={{ width: `${delivery.failed}%` }} />
                    </div>
                    <ul className="sys-eml-delivery-legend">
                        <li><span className="sys-eml-queue-dot is-green" aria-hidden="true" />Delivered<strong>{delivery.delivered}%</strong></li>
                        <li><span className="sys-eml-queue-dot is-amber" aria-hidden="true" />Bounced<strong>{delivery.bounced}%</strong></li>
                        <li><span className="sys-eml-queue-dot is-red" aria-hidden="true" />Failed<strong>{delivery.failed}%</strong></li>
                    </ul>
                </>
            ) : (
                <p className="sys-sec-empty">No sends in the last 30 days.</p>
            )}
        </section>
    );
}
