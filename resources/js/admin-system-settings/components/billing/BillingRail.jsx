import React from 'react';
import { AlertTriangle, CheckCircle2, Clock3, XCircle } from 'lucide-react';
import { relativeTime } from '../security/securityPrimitives.jsx';
import { HealthGauge } from '../email/EmailRail.jsx';
import { formatMinor } from './BillingCards.jsx';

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

export function BillingHealthCard({ health, onViewReport }) {
    const hasScore = health && health.score !== null && health.score !== undefined;

    return (
        <section className="sys-panel" aria-labelledby="sys-bil-health-title">
            <header className="sys-panel-head">
                <div className="sys-panel-title">
                    <h2 id="sys-bil-health-title">Billing Health</h2>
                </div>
            </header>

            {hasScore ? (
                <>
                    <HealthGauge score={Number(health.score) || 0} level={health.level || ''} label="Billing health" />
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

export function RecentBillingActivityCard({ activity, viewAllUrl }) {
    return (
        <section className="sys-panel" aria-labelledby="sys-bil-activity-title">
            <header className="sys-panel-head">
                <div className="sys-panel-title">
                    <h2 id="sys-bil-activity-title">Recent Billing Activity</h2>
                </div>
            </header>

            {activity.length === 0 ? (
                <p className="sys-sec-empty">No billing activity has been recorded on this node yet.</p>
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

export function RevenueSummaryCard({ revenue, paymentsUrl }) {
    const monthly = Array.isArray(revenue.monthlyRevenue) ? revenue.monthlyRevenue : [];
    const active = Number(revenue.active || 0);
    const trial = Number(revenue.trial || 0);
    const pastDue = Number(revenue.pastDue || 0);
    const cancelled = Number(revenue.cancelled || 0);
    const total = active + trial + pastDue + cancelled;

    const share = (value) => (total > 0 ? Math.round((value / total) * 1000) / 10 : 0);

    return (
        <section className="sys-panel" aria-labelledby="sys-bil-revenue-title">
            <header className="sys-panel-head">
                <div className="sys-panel-title">
                    <h2 id="sys-bil-revenue-title">Revenue Summary</h2>
                </div>
                <a className="sys-view-all" href={paymentsUrl}>View Payments</a>
            </header>

            {monthly.length === 0 ? (
                <p className="sys-sms-usage-headline"><strong>—</strong></p>
            ) : (
                monthly.map((entry) => (
                    <p className="sys-sms-usage-headline" key={entry.currency}>
                        <strong>{formatMinor(entry.monthlyMinor, entry.currency, { decimals: 0 })}</strong>
                        {' '}per month &middot; {Number(entry.gyms).toLocaleString()} {entry.gyms === 1 ? 'gym' : 'gyms'}
                    </p>
                ))
            )}
            <p className="sys-sms-usage-sub">Estimated from active subscriptions and package prices</p>

            {total > 0 ? (
                <>
                    <div
                        className="sys-bil-status-bar"
                        role="img"
                        aria-label={`Subscriptions: ${active} active, ${trial} on trial, ${pastDue} past due, ${cancelled} cancelled`}
                    >
                        {active > 0 ? <span className="is-green" style={{ width: `${share(active)}%` }} /> : null}
                        {trial > 0 ? <span className="is-blue" style={{ width: `${share(trial)}%` }} /> : null}
                        {pastDue > 0 ? <span className="is-amber" style={{ width: `${share(pastDue)}%` }} /> : null}
                        {cancelled > 0 ? <span className="is-red" style={{ width: `${share(cancelled)}%` }} /> : null}
                    </div>
                    <ul className="sys-eml-delivery-legend">
                        <li>
                            <span className="sys-eml-queue-dot is-green" aria-hidden="true" />
                            Active
                            <strong>{active.toLocaleString()}</strong>
                        </li>
                        <li>
                            <span className="sys-eml-queue-dot is-blue" aria-hidden="true" />
                            Trial
                            <strong>{trial.toLocaleString()}</strong>
                        </li>
                        <li>
                            <span className="sys-eml-queue-dot is-amber" aria-hidden="true" />
                            Past due
                            <strong>{pastDue.toLocaleString()}</strong>
                        </li>
                        <li>
                            <span className="sys-eml-queue-dot is-red" aria-hidden="true" />
                            Cancelled
                            <strong>{cancelled.toLocaleString()}</strong>
                        </li>
                    </ul>
                </>
            ) : (
                <p className="sys-sec-empty">No gym has a subscription on this node yet.</p>
            )}
        </section>
    );
}
