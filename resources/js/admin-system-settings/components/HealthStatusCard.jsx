import React from 'react';
import { AlertTriangle, CheckCircle2, CircleDashed, XCircle } from 'lucide-react';
import { Badge, SectionCard, Spinner } from './ui.jsx';

export const HEALTH_CHECKS = [
    { key: 'app_url', label: 'APP URL Reachable' },
    { key: 'database', label: 'Database Connection' },
    { key: 'cache', label: 'Cache Connection' },
    { key: 'queue', label: 'Queue Connection' },
    { key: 'storage', label: 'Storage Connection' },
];

const STATUS_META = {
    healthy: { tone: 'green', label: 'Healthy', icon: CheckCircle2 },
    warning: { tone: 'amber', label: 'Warning', icon: AlertTriangle },
    failed: { tone: 'red', label: 'Failed', icon: XCircle },
    checking: { tone: 'neutral', label: 'Checking', icon: null },
    unknown: { tone: 'neutral', label: 'Not checked', icon: CircleDashed },
};

export function HealthCheckRow({ label, check }) {
    const status = check?.status || 'unknown';
    const meta = STATUS_META[status] || STATUS_META.unknown;
    const Icon = meta.icon;

    return (
        <li className={`sys-health-row is-${status}`}>
            <span className="sys-health-icon" aria-hidden="true">
                {status === 'checking' ? <Spinner size={15} /> : (Icon ? <Icon size={15} /> : null)}
            </span>
            <span className="sys-health-copy">
                <span className="sys-health-label">{label}</span>
                {status === 'failed' && check?.message ? (
                    <span className="sys-health-message">{check.message}</span>
                ) : null}
            </span>
            <Badge tone={meta.tone}>{meta.label}</Badge>
        </li>
    );
}

export default function HealthStatusCard({ health, running, onRun }) {
    return (
        <SectionCard labelId="sys-health-title" title="Health Status">
            <div aria-live="polite">
                <ul className="sys-health-rows">
                    {HEALTH_CHECKS.map(({ key, label }) => (
                        <HealthCheckRow key={key} label={label} check={health.checks[key]} />
                    ))}
                </ul>
                {health.checkedAt ? (
                    <p className="sys-health-checked-at">
                        Last checked {new Date(health.checkedAt).toLocaleString()}
                    </p>
                ) : null}
                {health.error ? (
                    <p className="sys-health-error" role="alert">{health.error}</p>
                ) : null}
            </div>
            <button
                type="button"
                className="sys-button sys-button-primary sys-health-run"
                onClick={onRun}
                disabled={running}
            >
                {running ? <Spinner size={14} /> : null}
                Run Health Check
            </button>
        </SectionCard>
    );
}
