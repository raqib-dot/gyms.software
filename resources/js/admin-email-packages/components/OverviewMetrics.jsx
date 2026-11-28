import React from 'react';
import { BadgePercent, Building2, CircleDollarSign, Mail, Send } from 'lucide-react';
import { formatMoney, formatNumber } from './shared.jsx';

function MetricShell({ as: Tag = 'div', icon: Icon, iconTone = '', label, title, children, onClick }) {
    return (
        <Tag
            className="epk-metric"
            title={title}
            {...(Tag === 'button' ? { type: 'button', onClick } : {})}
        >
            <div className="epk-metric-top">
                <span className={`epk-metric-icon ${iconTone}`}><Icon size={17} aria-hidden="true" /></span>
                <span className="epk-metric-label">{label}</span>
            </div>
            {children}
        </Tag>
    );
}

/**
 * The five overview cards. Every value is computed server-side from real
 * records; unavailable figures render as "Not available" instead of a
 * made-up number.
 */
export default function OverviewMetrics({ metrics }) {
    if (!metrics) return null;

    const { packages, emails, assignedGyms, utilization, revenue } = metrics;
    const utilizationPct = utilization?.percent;
    const utilizationLabel = utilizationPct === null || utilizationPct === undefined
        ? null
        : utilizationPct >= 90 ? 'Critical' : utilizationPct >= 75 ? 'High' : 'Good';

    return (
        <div className="epk-metrics" role="list" aria-label="Email package overview metrics">
            <MetricShell
                icon={Mail}
                label="Total Packages"
                title="All email packages, by status"
            >
                <span className="epk-metric-value">{formatNumber(packages.total)}</span>
                <span className="epk-metric-sub">
                    Active: {formatNumber(packages.active)} • Inactive: {formatNumber(packages.inactive)}
                    {packages.draft > 0 ? ` • Draft: ${formatNumber(packages.draft)}` : ''}
                </span>
            </MetricShell>

            <MetricShell
                icon={Send}
                label="Total Emails Sent (30d)"
                title="One outbound recipient email accepted for delivery counts once. Counted from the 30-day email history; retries and duplicate provider callbacks are not re-counted."
            >
                <span className="epk-metric-value">{formatNumber(emails.sent30d)}</span>
                <span className="epk-metric-sub">
                    {formatNumber(emails.thisMonth)} this month · {formatNumber(emails.lastMonth)} last month
                </span>
            </MetricShell>

            <MetricShell
                icon={Building2}
                iconTone="is-purple"
                label="Assigned Gyms"
                title="Gyms with a current email-package assignment. Cancelled and expired assignments are not counted."
            >
                <span className="epk-metric-value">{formatNumber(assignedGyms.current)}</span>
                <span className="epk-metric-sub">
                    {assignedGyms.newLast30d > 0
                        ? <span className="is-up">↑ {formatNumber(assignedGyms.newLast30d)} new in last 30 days</span>
                        : 'No new assignments in 30 days'}
                </span>
            </MetricShell>

            <MetricShell
                icon={BadgePercent}
                iconTone="is-green"
                label="Utilization Rate"
                title="This month's sends by gyms on finite packages ÷ the allowance those packages grant × 100. Unlimited packages are excluded."
            >
                {utilizationPct === null || utilizationPct === undefined ? (
                    <>
                        <span className="epk-metric-value">Not available</span>
                        <span className="epk-metric-sub">No finite package assignments yet</span>
                    </>
                ) : (
                    <>
                        <span className="epk-metric-value">{utilizationPct}%</span>
                        <span className="epk-metric-sub">
                            <span className={utilizationLabel === 'Good' ? 'is-up' : 'is-down'}>{utilizationLabel}</span>
                            <span className={`epk-metric-bar ${utilizationPct >= 90 ? 'is-red' : utilizationPct >= 75 ? 'is-amber' : ''}`}>
                                <span style={{ width: `${Math.min(100, utilizationPct)}%` }} />
                            </span>
                        </span>
                    </>
                )}
            </MetricShell>

            <MetricShell
                icon={CircleDollarSign}
                iconTone="is-amber"
                label="Monthly Package Revenue"
                title="Estimated recurring revenue from current paid assignments (yearly prices spread over 12 months). This is not settled billing data."
            >
                <span className="epk-metric-value">
                    {formatMoney(revenue.monthlyEstimate, revenue.currency)}
                </span>
                <span className="epk-metric-sub">
                    Estimated from {formatNumber(revenue.payingAssignments)} paid assignment{revenue.payingAssignments === 1 ? '' : 's'}
                    {revenue.otherCurrencies > 0 ? ` (+${revenue.otherCurrencies} other currenc${revenue.otherCurrencies === 1 ? 'y' : 'ies'})` : ''}
                </span>
            </MetricShell>
        </div>
    );
}
