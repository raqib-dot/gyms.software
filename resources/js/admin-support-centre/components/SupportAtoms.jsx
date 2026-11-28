import React from 'react';
import { AlertTriangle, CheckCircle2, Clock3, UserRound } from 'lucide-react';

export function Sparkline({ values = [], tone = 'blue', compact = false }) {
    const points = values.length > 0 ? values : [8, 12, 10, 16, 14, 18, 17, 22];
    const width = 112;
    const height = compact ? 44 : 54;
    const max = Math.max(...points);
    const min = Math.min(...points);
    const range = Math.max(max - min, 1);
    const path = points
        .map((point, index) => {
            const x = (index / Math.max(points.length - 1, 1)) * width;
            const y = height - ((point - min) / range) * (height - 10) - 5;
            return `${x.toFixed(1)},${y.toFixed(1)}`;
        })
        .join(' ');

    return (
        <svg className={`asc-sparkline tone-${tone}`} viewBox={`0 0 ${width} ${height}`} aria-hidden="true">
            <polyline points={path} />
        </svg>
    );
}

export function StatusBadge({ status, label, tone }) {
    return <span className={`asc-badge tone-${tone || 'slate'}`}>{label ?? status ?? 'Unknown'}</span>;
}

export function PriorityBadge({ priority, label, tone }) {
    return <span className={`asc-badge tone-${tone || 'slate'}`}>{label ?? priority ?? 'Unknown'}</span>;
}

export function SlaBadge({ status, label }) {
    const Icon = status === 'breached' ? AlertTriangle : status === 'warning' ? Clock3 : CheckCircle2;

    return (
        <span className={`asc-sla is-${status || 'healthy'}`}>
            <Icon size={13} aria-hidden="true" />
            {label || '-'}
        </span>
    );
}

export function AssigneeAvatar({ name, initials, assigned = true }) {
    return (
        <span className={`asc-avatar ${assigned ? '' : 'is-empty'}`} aria-label={name || 'Unassigned'}>
            {assigned ? (initials || String(name || '').slice(0, 2).toUpperCase()) : <UserRound size={13} aria-hidden="true" />}
        </span>
    );
}
