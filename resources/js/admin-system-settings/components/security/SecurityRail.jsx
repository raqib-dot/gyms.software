import React from 'react';
import { AlertTriangle, CheckCircle2, XCircle } from 'lucide-react';
import { Badge } from '../ui.jsx';
import { relativeTime } from './securityPrimitives.jsx';

export function SecurityHealthCard({ health, onViewReport }) {
    return (
        <section className="sys-panel" aria-labelledby="sys-sec-health-title">
            <header className="sys-panel-head">
                <div className="sys-panel-title">
                    <h2 id="sys-sec-health-title">Security Health</h2>
                </div>
            </header>

            {health ? (
                <>
                    <HealthGauge score={Number(health.score) || 0} level={health.level || ''} />
                    <ol className="sys-sec-health-list">
                        {summariseChecks(health).map((item) => (
                            <li key={item.key} className={`is-${item.tone}`}>
                                <span className="sys-sec-health-dot" aria-hidden="true" />
                                {item.label}
                            </li>
                        ))}
                    </ol>
                    <p className="sys-sec-health-ran">Scanned {relativeTime(health.ranAt)}</p>
                    <button type="button" className="sys-sec-link" onClick={onViewReport}>
                        View full report →
                    </button>
                </>
            ) : (
                <div className="sys-sec-health-empty">
                    <p><strong>Not yet assessed</strong></p>
                    <p>Run a security scan to calculate the score from live checks.</p>
                </div>
            )}
        </section>
    );
}

function HealthGauge({ score, level }) {
    const radius = 44;
    const circumference = 2 * Math.PI * radius;
    const clamped = Math.max(0, Math.min(100, score));
    const dash = (clamped / 100) * circumference;
    const tone = clamped >= 90 ? 'green' : (clamped >= 75 ? 'blue' : (clamped >= 50 ? 'amber' : 'red'));

    return (
        <div className={`sys-sec-gauge is-${tone}`} role="img" aria-label={`Security score ${clamped}% — ${level}`}>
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

const summariseChecks = (health) => {
    const checks = Array.isArray(health.checks) ? health.checks : [];
    const failed = checks.filter((c) => c.status === 'fail');
    const recommendations = checks.filter((c) => c.status === 'recommendation');
    const passed = checks.filter((c) => c.status === 'pass');

    const items = [];

    if (failed.length === 0) {
        items.push({ key: 'pass-all', tone: 'green', label: `${passed.length} checks passed` });
    } else {
        failed.slice(0, 3).forEach((check) => {
            items.push({ key: check.key, tone: 'red', label: `Failed: ${check.label}` });
        });
        items.push({ key: 'pass-count', tone: 'green', label: `${passed.length} checks passed` });
    }

    if (recommendations.length > 0) {
        items.push({
            key: 'recommendations',
            tone: 'amber',
            label: `${recommendations.length} recommendation${recommendations.length === 1 ? '' : 's'}`,
        });
    }

    return items;
};

const EVENT_ICONS = {
    ok: CheckCircle2,
    warning: AlertTriangle,
    danger: XCircle,
};

export function RecentSecurityEventsCard({ events, viewAllUrl }) {
    return (
        <section className="sys-panel" aria-labelledby="sys-sec-events-title">
            <header className="sys-panel-head">
                <div className="sys-panel-title">
                    <h2 id="sys-sec-events-title">Recent Security Events</h2>
                </div>
            </header>

            {events.length === 0 ? (
                <p className="sys-sec-empty">No security events recorded yet.</p>
            ) : (
                <ul className="sys-sec-event-list">
                    {events.map((event) => {
                        const Icon = EVENT_ICONS[event.severity] || AlertTriangle;
                        const fullTimestamp = event.createdAt ? new Date(event.createdAt).toLocaleString() : '';

                        return (
                            <li key={event.id} className={`is-${event.severity}`} title={fullTimestamp}>
                                <Icon size={14} aria-hidden="true" />
                                <div className="sys-sec-event-copy">
                                    <strong>{event.title}</strong>
                                    {event.detail ? <span>{event.detail}</span> : null}
                                </div>
                                <time
                                    dateTime={event.createdAt || undefined}
                                    aria-label={fullTimestamp || undefined}
                                >
                                    {relativeTime(event.createdAt)}
                                </time>
                            </li>
                        );
                    })}
                </ul>
            )}

            <a className="sys-sec-link" href={viewAllUrl}>View all events →</a>
        </section>
    );
}

const COMPLIANCE_BADGES = {
    compliant: { tone: 'green', label: 'Compliant' },
    in_progress: { tone: 'amber', label: 'In Progress' },
    not_assessed: { tone: 'neutral', label: 'Not assessed' },
};

export function ComplianceStatusCard({ compliance, onManage }) {
    return (
        <section className="sys-panel" aria-labelledby="sys-sec-compliance-title">
            <header className="sys-panel-head">
                <div className="sys-panel-title">
                    <h2 id="sys-sec-compliance-title">Compliance Status</h2>
                </div>
            </header>

            <ul className="sys-sec-compliance-list">
                {compliance.items.map((item) => {
                    const badge = COMPLIANCE_BADGES[item.status] || COMPLIANCE_BADGES.not_assessed;
                    const detail = item.updatedAt
                        ? `Recorded by ${item.updatedBy || 'an administrator'} on ${new Date(item.updatedAt).toLocaleDateString()}`
                        : 'No administrator assessment recorded yet.';

                    return (
                        <li key={item.key} title={item.note ? `${detail} — ${item.note}` : detail}>
                            <span>{item.label}</span>
                            <Badge tone={badge.tone}>{badge.label}</Badge>
                        </li>
                    );
                })}
            </ul>

            <p className="sys-helper">
                Statuses are administrator-recorded assessments, not automated legal claims.
            </p>

            <button type="button" className="sys-sec-link" onClick={onManage}>
                View compliance center →
            </button>
        </section>
    );
}
