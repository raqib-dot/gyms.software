import React from 'react';
import {
    Building2,
    Check,
    Copy,
    Download,
    History,
    Mail,
    Minus,
    Pencil,
    Plus,
    Send,
    Server,
} from 'lucide-react';
import { SectionCard } from '../../admin-system-settings/components/ui.jsx';
import { formatDateTime, formatMoney, formatNumber, relativeTime } from './shared.jsx';

/**
 * Configured mail providers. Every package sends through the platform
 * mailer chosen on the Email settings tab — packages never carry their own
 * provider credentials, so management links there.
 */
export function ProvidersCard({ providers, emailSettingsHref }) {
    const rows = providers?.rows || [];

    return (
        <SectionCard
            title="Providers"
            subtitle="Configured platform mail providers"
            labelId="epk-providers-title"
        >
            {rows.length === 0 ? (
                <div className="epk-empty">
                    <span>No email provider has been configured.</span>
                </div>
            ) : (
                <div>
                    {rows.map((provider) => (
                        <div key={provider.id} className="epk-provider-row">
                            <span className="epk-cell-icon"><Server size={14} aria-hidden="true" /></span>
                            <span className="epk-provider-name">{provider.label}</span>
                            <span
                                className={`epk-status-dot ${provider.active ? 'is-active' : ''} ${provider.status === 'test' ? 'is-test' : ''}`}
                                aria-hidden="true"
                            />
                            <span className="epk-provider-status">{provider.statusLabel}</span>
                        </div>
                    ))}
                </div>
            )}
            <a className="epk-rail-link" href={emailSettingsHref}>Manage Providers →</a>
        </SectionCard>
    );
}

/**
 * Real entitlements of the selected package — quota, price, billing and
 * trial terms as enforced by the email limit service. No invented feature
 * flags.
 */
export function PackageFeaturesCard({ selected, onEdit }) {
    const rows = [];

    if (selected) {
        rows.push({
            key: 'quota',
            included: true,
            label: selected.unlimited
                ? 'Unlimited emails per month'
                : `Up to ${formatNumber(selected.monthlyEmailLimit)} emails per month`,
        });
        rows.push({
            key: 'enforced',
            included: true,
            label: 'Allowance enforced at send time, one count per recipient',
        });
        rows.push({
            key: 'price',
            included: true,
            label: Number(selected.price) > 0
                ? `${formatMoney(selected.price, selected.currency)} per ${selected.billingPeriod === 'yearly' ? 'year' : 'month'}`
                : 'Free of charge',
        });
        if (selected.status === 'trial' && selected.trialDays) {
            rows.push({ key: 'trial', included: true, label: `${selected.trialDays}-day trial, expires automatically` });
        }
        rows.push({
            key: 'default',
            included: Boolean(selected.isDefault),
            label: selected.isDefault ? 'Default package for new assignments' : 'Not the default package',
        });
        if (!selected.unlimited) {
            rows.push({ key: 'unlimited', included: false, label: 'Unlimited emails' });
        }
    }

    return (
        <SectionCard
            title="Package Features"
            subtitle={selected ? selected.name : 'Select a package in the table'}
            labelId="epk-features-title"
        >
            {!selected ? (
                <div className="epk-empty">Select a package row to see its entitlements.</div>
            ) : (
                <>
                    <div>
                        {rows.map((row) => (
                            <div key={row.key} className={`epk-feature-row ${row.included ? 'is-included' : 'is-excluded'}`}>
                                {row.included
                                    ? <Check size={14} aria-hidden="true" />
                                    : <Minus size={14} aria-hidden="true" />}
                                <span>
                                    {row.label}
                                    <span className="sr-only">{row.included ? ' (included)' : ' (not included)'}</span>
                                </span>
                            </div>
                        ))}
                    </div>
                    <button type="button" className="epk-rail-link" onClick={() => onEdit(selected)}>
                        Edit Package
                    </button>
                </>
            )}
        </SectionCard>
    );
}

const ACTIVITY_ICONS = {
    green: Check,
    amber: History,
    red: Minus,
    blue: Mail,
};

export function RecentActivityCard({ activity, viewAllHref }) {
    return (
        <SectionCard
            title="Recent Activity"
            labelId="epk-activity-title"
            action={<a className="sys-button" href={viewAllHref}>View All</a>}
        >
            {(!activity || activity.length === 0) ? (
                <div className="epk-empty">No recent package activity.</div>
            ) : (
                <div>
                    {activity.map((event) => {
                        const Icon = ACTIVITY_ICONS[event.tone] || Mail;
                        return (
                            <div key={event.id} className="epk-activity-row">
                                <span className={`epk-activity-icon is-${event.tone}`}><Icon size={14} aria-hidden="true" /></span>
                                <span className="epk-activity-meta">
                                    <strong>{event.title}</strong>
                                    {event.context ? <span>{event.context}</span> : null}
                                    {event.actor ? <span>by {event.actor}</span> : null}
                                </span>
                                <span className="epk-activity-time" title={formatDateTime(event.at)}>
                                    {relativeTime(event.at)}
                                </span>
                            </div>
                        );
                    })}
                </div>
            )}
        </SectionCard>
    );
}

export function QuickActionsCard({ onCreate, onTestEmail, onDuplicatePicker, exportHref, emailHistoryHref }) {
    return (
        <SectionCard title="Quick Actions" labelId="epk-quick-actions-title">
            <div className="epk-quick-list">
                <button type="button" className="epk-quick-action" onClick={onCreate}>
                    <Plus size={15} aria-hidden="true" />
                    <div>Create New Package</div>
                </button>
                <button type="button" className="epk-quick-action" onClick={onTestEmail}>
                    <Send size={15} aria-hidden="true" />
                    <div>
                        Send Test Email
                        <em>Delivered to your own admin address only</em>
                    </div>
                </button>
                <a className="epk-quick-action" href={exportHref}>
                    <Download size={15} aria-hidden="true" />
                    <div>
                        Export Packages
                        <em>CSV of every package and its usage</em>
                    </div>
                </a>
                <button type="button" className="epk-quick-action" onClick={onDuplicatePicker}>
                    <Copy size={15} aria-hidden="true" />
                    <div>Duplicate Package</div>
                </button>
                <a className="epk-quick-action" href={emailHistoryHref}>
                    <Building2 size={15} aria-hidden="true" />
                    <div>
                        View Email History
                        <em>Per-recipient delivery log, last 30 days</em>
                    </div>
                </a>
            </div>
        </SectionCard>
    );
}
