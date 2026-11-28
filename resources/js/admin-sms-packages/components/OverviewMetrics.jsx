import React from 'react';
import { CircleDollarSign, Gauge, MessageSquare, Send, Wallet } from 'lucide-react';
import { formatNumber, formatPence } from './shared.jsx';

function MetricShell({ icon: Icon, iconTone = '', label, title, children }) {
    return (
        <div className="spk-metric" title={title} role="listitem">
            <div className="spk-metric-top">
                <span className={`spk-metric-icon ${iconTone}`}><Icon size={17} aria-hidden="true" /></span>
                <span className="spk-metric-label">{label}</span>
            </div>
            {children}
        </div>
    );
}

function Unavailable({ reason }) {
    return (
        <>
            <span className="spk-metric-value is-muted">Not available</span>
            <span className="spk-metric-sub">{reason}</span>
        </>
    );
}

/**
 * The five overview cards. Every value is computed server-side from real
 * records. Usage figures come from tables on the tenant storage connection;
 * when one cannot be read the card says so rather than showing a zero.
 */
export default function OverviewMetrics({ metrics }) {
    if (!metrics) return null;

    const { packages, credit, sent, delivery, topups } = metrics;
    const change = sent?.changePercent;
    const deliveryPct = delivery?.percent;

    return (
        <div className="spk-metrics" role="list" aria-label="SMS package overview">
            <MetricShell
                icon={MessageSquare}
                label="Top-up Packages"
                title="Every SMS top-up package, whether or not gyms can currently buy it."
            >
                <span className="spk-metric-value">{formatNumber(packages.total)}</span>
                <span className="spk-metric-sub">
                    Active: {formatNumber(packages.active)} • Inactive: {formatNumber(packages.inactive)}
                </span>
            </MetricShell>

            <MetricShell
                icon={Wallet}
                iconTone="is-green"
                label="Credit Held by Gyms"
                title="Sum of every gym's unspent SMS credit balance. This is money gyms have already paid for and not yet used."
            >
                {credit ? (
                    <>
                        <span className="spk-metric-value">{formatPence(credit.balancePence)}</span>
                        <span className="spk-metric-sub">
                            Across {formatNumber(credit.gyms)} gym{credit.gyms === 1 ? '' : 's'} with a balance
                        </span>
                    </>
                ) : (
                    <Unavailable reason="Gym credit balances could not be read" />
                )}
            </MetricShell>

            <MetricShell
                icon={Send}
                iconTone="is-purple"
                label="SMS Sent (30 days)"
                title="Outbound messages created in the last 30 days. A multi-segment message counts once."
            >
                {sent ? (
                    <>
                        <span className="spk-metric-value">{formatNumber(sent.last30d)}</span>
                        <span className="spk-metric-sub">
                            {change === null || change === undefined ? (
                                `${formatNumber(sent.previous30d)} in the previous 30 days`
                            ) : (
                                <>
                                    <span className={change >= 0 ? 'is-up' : 'is-down'}>
                                        {change >= 0 ? '↑' : '↓'} {Math.abs(change)}%
                                    </span>
                                    {' '}vs previous 30 days
                                </>
                            )}
                        </span>
                    </>
                ) : (
                    <Unavailable reason="Message history could not be read" />
                )}
            </MetricShell>

            <MetricShell
                icon={Gauge}
                iconTone="is-amber"
                label="Delivery Rate"
                title="Delivered ÷ (delivered + failed) for the last 30 days, from Twilio status callbacks. Messages still in flight are excluded."
            >
                {delivery && deliveryPct !== null && deliveryPct !== undefined ? (
                    <>
                        <span className="spk-metric-value">{deliveryPct}%</span>
                        <span className="spk-metric-sub">
                            {formatNumber(delivery.delivered)} delivered · {formatNumber(delivery.failed)} failed
                        </span>
                    </>
                ) : (
                    <Unavailable reason={delivery ? 'No messages have a final status yet' : 'Message history could not be read'} />
                )}
            </MetricShell>

            <MetricShell
                icon={CircleDollarSign}
                label="Credit Bought (30 days)"
                title="Credit added by paid top-ups in the last 30 days, from the credit ledger. Number rental charges are billed separately and are not included."
            >
                {topups ? (
                    <>
                        <span className="spk-metric-value">{formatPence(topups.pence)}</span>
                        <span className="spk-metric-sub">
                            From {formatNumber(topups.count)} top-up{topups.count === 1 ? '' : 's'}
                        </span>
                    </>
                ) : (
                    <Unavailable reason="The credit ledger could not be read" />
                )}
            </MetricShell>
        </div>
    );
}
