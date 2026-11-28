import React from 'react';
import { AlertTriangle, Check, Database, HardDrive, Mail, RefreshCw, ShieldCheck, Timer, X } from 'lucide-react';
import { Card, Spinner } from './ui.jsx';

const CHECK_ICONS = {
    database: Database,
    storage: HardDrive,
    queue: Timer,
    email: Mail,
};

const STATUS_LABEL = {
    healthy: 'Healthy',
    attention: 'Check',
    failed: 'Failed',
    checking: 'Checking',
};

const StatusMark = ({ status }) => {
    if (status === 'checking') {
        return <Spinner size={13} />;
    }

    if (status === 'failed') {
        return <X size={13} aria-hidden="true" />;
    }

    if (status === 'attention') {
        return <AlertTriangle size={13} aria-hidden="true" />;
    }

    return <Check size={13} aria-hidden="true" />;
};

const relativeTime = (iso) => {
    if (!iso) {
        return null;
    }

    const then = new Date(iso).getTime();
    if (Number.isNaN(then)) {
        return null;
    }

    const seconds = Math.max(0, Math.round((Date.now() - then) / 1000));
    if (seconds < 60) {
        return 'just now';
    }

    const minutes = Math.round(seconds / 60);
    if (minutes < 60) {
        return minutes === 1 ? '1 minute ago' : `${minutes} minutes ago`;
    }

    const hours = Math.round(minutes / 60);

    return hours === 1 ? '1 hour ago' : `${hours} hours ago`;
};

export default function SystemHealthCard({ health, running, onRun }) {
    const checks = health?.checks ?? [];
    const summary = health?.summary ?? { tone: 'slate', headline: '' };
    const checkedAt = relativeTime(health?.checkedAt);

    return (
        <Card labelId="sov-health-heading" title="System health" className="sov-health-card">
            <div className="sov-health-body">
                <ul className="sov-check-list">
                    {checks.map((check) => {
                        const Icon = CHECK_ICONS[check.key] ?? Database;
                        const status = running ? 'checking' : check.status;

                        return (
                            <li key={check.key} className="sov-check">
                                <span className="sov-check-icon" aria-hidden="true">
                                    <Icon size={16} />
                                </span>
                                <span className="sov-check-text">
                                    <strong>{check.label}</strong>
                                    <small>{running ? 'Checking…' : check.message}</small>
                                </span>
                                <span className={`sov-check-status is-${status}`}>
                                    <StatusMark status={status} />
                                    {STATUS_LABEL[status] ?? status}
                                </span>
                            </li>
                        );
                    })}
                </ul>

                <div className="sov-health-summary">
                    <span className={`sov-health-shield is-${summary.tone}`} aria-hidden="true">
                        {summary.tone === 'green' ? <ShieldCheck size={30} /> : <AlertTriangle size={30} />}
                    </span>
                    <div className="sov-health-summary-text">
                        <p className="sov-health-headline">{summary.headline}</p>
                        {checkedAt ? <p className="sov-health-time">Checked {checkedAt}</p> : null}
                    </div>
                    <button type="button" className="sov-btn sov-btn-secondary" onClick={onRun} disabled={running}>
                        {running ? <Spinner size={14} /> : <RefreshCw size={14} aria-hidden="true" />}
                        Check again
                    </button>
                </div>
            </div>
        </Card>
    );
}
