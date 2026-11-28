import React from 'react';
import { Fingerprint, Grid3x3, ShieldOff } from 'lucide-react';

const ACCESS_ICONS = {
    fingerprint_pin: Fingerprint,
    fingerprint_only: Fingerprint,
    pin_only: Grid3x3,
    none: ShieldOff,
};

export function MemberAvatar({ member, size = 36 }) {
    if (member.photo_url) {
        return (
            <img
                className="mbr-avatar"
                src={member.photo_url}
                alt=""
                loading="lazy"
                style={{ width: size, height: size }}
            />
        );
    }

    return (
        <span className="mbr-avatar mbr-avatar-initials" style={{ width: size, height: size }} aria-hidden="true">
            {member.initials}
        </span>
    );
}

export function StatusPill({ status }) {
    return <span className="mbr-pill" data-status={status.key}>{status.label}</span>;
}

export function AccessBadge({ access }) {
    const Icon = ACCESS_ICONS[access.key] ?? ShieldOff;

    return (
        <span className="mbr-access" data-access={access.key}>
            <Icon size={15} aria-hidden="true" />
            {access.label}
        </span>
    );
}

export function AttendanceMeter({ attendance }) {
    return (
        <div className="mbr-attendance">
            <div className="mbr-attendance-line">
                <strong>{attendance.visits}</strong>
                <span> visits</span>
                <span className="mbr-attendance-window"> / {attendance.window_days}d</span>
            </div>
            <div
                className="mbr-attendance-track"
                role="img"
                aria-label={`${attendance.visits} of about ${attendance.target} visits`}
            >
                <span
                    className="mbr-attendance-fill"
                    data-level={attendance.percent >= 60 ? 'high' : attendance.percent >= 25 ? 'mid' : 'low'}
                    style={{ width: `${Math.max(attendance.visits > 0 ? 4 : 0, attendance.percent)}%` }}
                />
            </div>
        </div>
    );
}

export function MembershipCell({ membership }) {
    if (!membership.plan) {
        return <span className="mbr-muted">No plan</span>;
    }

    return (
        <div className="mbr-membership">
            <span className="mbr-membership-plan">{membership.plan}</span>
            <span className="mbr-membership-meta">
                {membership.renewal_label && <span>{membership.renewal_label}</span>}
                {membership.chip && <span className="mbr-chip">{membership.chip}</span>}
            </span>
        </div>
    );
}
