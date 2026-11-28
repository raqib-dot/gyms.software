import React from 'react';
import { AlertTriangle, CheckCircle2, Flag, ShieldCheck } from 'lucide-react';

export function ApprovalAvatar({ user }) {
    return (
        <span className={`aap-avatar tone-${user?.avatar_tone || 'blue'}`} aria-hidden="true">
            {user?.initials || String(user?.name || 'U').slice(0, 2).toUpperCase()}
        </span>
    );
}

export function RoleBadge({ approval }) {
    return (
        <span className={`aap-role-pill tone-${approval?.role_tone || 'member'}`}>
            {approval?.role_label || 'User'}
        </span>
    );
}

export function StatusBadge({ approval }) {
    return (
        <span className={`aap-status-pill tone-${approval?.status_tone || 'pending'}`}>
            {approval?.status_label || 'Pending Review'}
        </span>
    );
}

export function RiskBadge({ approval }) {
    const Icon = approval?.risk_level === 'high'
        ? AlertTriangle
        : approval?.risk_level === 'medium'
            ? Flag
            : ShieldCheck;
    const flags = Array.isArray(approval?.flags) ? approval.flags : [];
    const priorityFlags = [
        ...flags.filter((flag) => ['No package selected', 'Incomplete onboarding'].includes(flag)),
        ...flags.filter((flag) => !['No package selected', 'Incomplete onboarding'].includes(flag)),
    ];
    const visibleFlags = priorityFlags.slice(0, 2);
    const hiddenFlagCount = Math.max(flags.length - visibleFlags.length, 0);

    return (
        <div className={`aap-risk-flag tone-${approval?.risk_tone || 'low'}`}>
            <span>
                <Icon size={16} aria-hidden="true" />
            </span>
            <div>
                <strong>{approval?.risk_label || 'Low Risk'}</strong>
                {visibleFlags.length ? (
                    <div className="aap-risk-flags">
                        {visibleFlags.map((flag) => <span key={flag}>{flag}</span>)}
                        {hiddenFlagCount > 0 ? <span title={flags.join(', ')}>{`+${hiddenFlagCount} more`}</span> : null}
                    </div>
                ) : null}
            </div>
        </div>
    );
}

export function ChecklistBadge({ passed }) {
    return (
        <span className={`aap-checklist-state ${passed ? 'is-passed' : 'is-open'}`}>
            <CheckCircle2 size={14} aria-hidden="true" />
            {passed ? 'Passed' : 'Needs review'}
        </span>
    );
}
