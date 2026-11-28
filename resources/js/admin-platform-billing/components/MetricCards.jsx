import React from 'react';
import { Area, AreaChart, ResponsiveContainer } from 'recharts';
import { Clock, TrendingDown, TrendingUp } from 'lucide-react';
import { formatMoney } from '../shared.js';

function Sparkline({ points, color, id }) {
    if (!Array.isArray(points) || points.length < 2) {
        return null;
    }
    const data = points.map((point) => ({ v: point.value }));
    return (
        <div className="pbx-metric-spark" aria-hidden="true">
            <ResponsiveContainer width="100%" height={44}>
                <AreaChart data={data} margin={{ top: 4, right: 0, bottom: 0, left: 0 }}>
                    <defs>
                        <linearGradient id={`pbx-spark-${id}`} x1="0" y1="0" x2="0" y2="1">
                            <stop offset="0%" stopColor={color} stopOpacity={0.28} />
                            <stop offset="100%" stopColor={color} stopOpacity={0.02} />
                        </linearGradient>
                    </defs>
                    <Area
                        type="monotone"
                        dataKey="v"
                        stroke={color}
                        strokeWidth={2}
                        fill={`url(#pbx-spark-${id})`}
                        isAnimationActive={false}
                    />
                </AreaChart>
            </ResponsiveContainer>
        </div>
    );
}

function DeltaPill({ deltaPct, label }) {
    if (typeof deltaPct !== 'number') {
        return null;
    }
    const up = deltaPct >= 0;
    const Icon = up ? TrendingUp : TrendingDown;
    return (
        <span className={`pbx-delta ${up ? 'is-up' : 'is-down'}`}>
            <Icon size={12} aria-hidden="true" />
            {up ? '+' : ''}{deltaPct}%
            {label ? <span className="pbx-delta-note"> {label}</span> : null}
        </span>
    );
}

// Totals in other billing currencies. Price lists differ per currency, so
// these are listed next to the headline figure instead of being added to it.
function OtherCurrencyNote({ buckets, currency }) {
    const others = (buckets || []).filter((bucket) => bucket.currency !== currency && bucket.amountMinor > 0);
    if (others.length === 0) {
        return null;
    }
    return (
        <p className="pbx-metric-sub">
            <span>
                plus {others.map((bucket) => `${formatMoney(bucket.amountMinor, bucket.currency)} in ${bucket.currency}`).join(', ')}
            </span>
        </p>
    );
}

// Gyms an admin put live without billing them. They pay nothing until Stripe
// starts charging for the package, so they are not in the figure above.
function SkippedBillingNote({ count }) {
    if (!Number.isFinite(count) || count < 1) {
        return null;
    }
    return (
        <p className="pbx-metric-sub">
            <span>{count} {count === 1 ? 'gym' : 'gyms'} on skipped billing, not counted</span>
        </p>
    );
}

function FailureBars({ bars }) {
    if (!Array.isArray(bars) || bars.length === 0) {
        return null;
    }
    const max = Math.max(1, ...bars.map((bar) => bar.count));
    return (
        <div className="pbx-failure-bars" aria-hidden="true">
            {bars.map((bar) => (
                <span
                    key={bar.date}
                    className={`pbx-failure-bar${bar.count > 0 ? ' has-value' : ''}`}
                    style={{ height: `${Math.max(12, (bar.count / max) * 100)}%` }}
                    title={`${bar.date}: ${bar.count}`}
                />
            ))}
        </div>
    );
}

export default function MetricCards({ metrics, currency }) {
    const mrr = metrics?.mrr || {};
    const active = metrics?.activeSubscriptions || {};
    const due = metrics?.amountDue14d || {};
    const pastDue = metrics?.pastDue || {};
    const failures = metrics?.failures7d || {};

    return (
        <div className="pbx-metric-grid">
            <article className="pbx-metric">
                <p className="pbx-metric-label">MRR <span className="pbx-metric-flag">estimated</span></p>
                <p className="pbx-metric-value">{formatMoney(mrr.amountMinor, mrr.currency || currency)}</p>
                <p className="pbx-metric-sub">
                    <DeltaPill deltaPct={mrr.deltaPct} />
                    <span>{typeof mrr.deltaPct === 'number' ? 'added in the last 30 days' : `${mrr.gyms ?? 0} gyms on plan prices`}</span>
                </p>
                <OtherCurrencyNote buckets={mrr.byCurrency} currency={mrr.currency || currency} />
                <SkippedBillingNote count={mrr.skippedGyms} />
                <Sparkline points={mrr.spark} color="var(--pbx-blue)" id="mrr" />
            </article>

            <article className="pbx-metric">
                <p className="pbx-metric-label">Active Subscriptions</p>
                <p className="pbx-metric-value">{active.count ?? 0}</p>
                <p className="pbx-metric-sub">
                    <DeltaPill deltaPct={active.deltaPct} />
                    <span>{typeof active.deltaPct === 'number' ? 'vs last 30 days' : 'active and trialing gyms'}</span>
                </p>
                <Sparkline points={active.spark} color="var(--pbx-purple)" id="subs" />
            </article>

            <article className="pbx-metric">
                <div className="pbx-metric-head">
                    <p className="pbx-metric-label">Amount Due (14 days)</p>
                    <span className="pbx-metric-icon is-amber"><Clock size={15} aria-hidden="true" /></span>
                </div>
                <p className="pbx-metric-value">{formatMoney(due.amountMinor, due.currency || currency)}</p>
                <p className="pbx-metric-sub">{due.count ?? 0} {due.count === 1 ? 'subscription' : 'subscriptions'}</p>
                <OtherCurrencyNote buckets={due.byCurrency} currency={due.currency || currency} />
            </article>

            <article className="pbx-metric">
                <div className="pbx-metric-head">
                    <p className="pbx-metric-label">Past Due</p>
                    <span className="pbx-metric-icon is-red"><Clock size={15} aria-hidden="true" /></span>
                </div>
                <p className="pbx-metric-value">{formatMoney(pastDue.amountMinor, pastDue.currency || currency)}</p>
                <p className="pbx-metric-sub">{pastDue.count ?? 0} {pastDue.count === 1 ? 'subscription' : 'subscriptions'}</p>
                <OtherCurrencyNote buckets={pastDue.byCurrency} currency={pastDue.currency || currency} />
            </article>

            <article className="pbx-metric">
                <div className="pbx-metric-head">
                    <p className="pbx-metric-label">Recent Failures</p>
                    <FailureBars bars={failures.bars} />
                </div>
                <p className="pbx-metric-value">{failures.count ?? 0}</p>
                <p className="pbx-metric-sub">Last 7 days</p>
            </article>
        </div>
    );
}
