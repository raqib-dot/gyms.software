import React from 'react';
import {
    ChartColumn,
    CreditCard,
    Globe,
    Inbox,
    Mail,
    Megaphone,
    MessageSquare,
    Plug,
    Server,
    ShieldCheck,
} from 'lucide-react';
import { Badge } from '../ui.jsx';

const ICONS = {
    'message-square': MessageSquare,
    'credit-card': CreditCard,
    mail: Mail,
    inbox: Inbox,
    megaphone: Megaphone,
    'shield-check': ShieldCheck,
    globe: Globe,
    server: Server,
    'chart-column': ChartColumn,
};

export function IntegrationIcon({ icon, accent, size = 18 }) {
    const Icon = ICONS[icon] || Plug;
    return (
        <span className={`sys-int-icon is-${accent || 'slate'}`} aria-hidden="true">
            <Icon size={size} />
        </span>
    );
}

export const STATUS_META = {
    active: { label: 'Active', tone: 'green' },
    inactive: { label: 'Inactive', tone: 'neutral' },
    not_configured: { label: 'Not configured', tone: 'amber' },
};

export function StatusBadge({ status }) {
    const meta = STATUS_META[status] || STATUS_META.inactive;
    return <Badge tone={meta.tone}>{meta.label}</Badge>;
}

export const HEALTH_META = {
    excellent: { label: 'Excellent', tone: 'green' },
    good: { label: 'Good', tone: 'green' },
    warning: { label: 'Not tested', tone: 'amber' },
    critical: { label: 'Failing', tone: 'red' },
    inactive: { label: '—', tone: 'neutral' },
};

export function HealthBadge({ health, lastTest }) {
    const meta = HEALTH_META[health] || HEALTH_META.inactive;
    const title = lastTest?.message || undefined;
    if (health === 'inactive') {
        return <span className="sys-int-health-none" title={title}>—</span>;
    }
    return (
        <span className={`sys-int-health is-${meta.tone}`} title={title}>
            <span className="sys-int-health-dot" aria-hidden="true" />
            {meta.label}
        </span>
    );
}
