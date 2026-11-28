import React, { useMemo } from 'react';
import { Area, AreaChart, CartesianGrid, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts';
import { Mail } from 'lucide-react';
import { SectionCard, Spinner } from '../../admin-system-settings/components/ui.jsx';
import { formatNumber } from './shared.jsx';

const RANGES = [
    { key: '7d', label: 'Last 7 Days' },
    { key: '30d', label: 'Last 30 Days' },
    { key: '6m', label: 'Last 6 Months' },
];

function ChartTooltip({ active, payload, label }) {
    if (!active || !payload?.length) return null;
    return (
        <div style={{
            background: 'var(--sys-panel)',
            border: '1px solid var(--sys-border)',
            borderRadius: 9,
            fontSize: 12,
            fontWeight: 700,
            padding: '7px 10px',
        }}
        >
            <div style={{ color: 'var(--sys-muted)' }}>{label}</div>
            <div style={{ color: 'var(--sys-blue)' }}>Emails sent: {formatNumber(payload[0].value)}</div>
        </div>
    );
}

export function UsageOverviewCard({ chart, loading, onRangeChange }) {
    const points = chart?.points || [];
    const hasData = points.some((point) => point.value > 0);

    const summary = useMemo(() => {
        if (!chart) return '';
        return `${formatNumber(chart.total)} emails sent across ${points.length} ${chart.unit === 'day' ? 'days' : 'months'}.`;
    }, [chart, points.length]);

    return (
        <SectionCard
            title="Usage Overview"
            labelId="epk-usage-overview-title"
            action={(
                <select
                    className="epk-range-select"
                    value={chart?.range || '30d'}
                    aria-label="Usage chart date range"
                    onChange={(event) => onRangeChange(event.target.value)}
                >
                    {RANGES.map((range) => <option key={range.key} value={range.key}>{range.label}</option>)}
                </select>
            )}
        >
            <div className="epk-chart-box" role="img" aria-label={`Email usage chart. ${summary}`}>
                {loading ? (
                    <div className="epk-chart-empty"><Spinner size={18} /></div>
                ) : !hasData ? (
                    <div className="epk-chart-empty">
                        No email activity recorded for this period yet.
                    </div>
                ) : (
                    <ResponsiveContainer width="100%" height="100%">
                        <AreaChart data={points} margin={{ top: 6, right: 4, bottom: 0, left: -14 }}>
                            <defs>
                                <linearGradient id="epkUsageFill" x1="0" y1="0" x2="0" y2="1">
                                    <stop offset="0%" stopColor="#0064e0" stopOpacity={0.22} />
                                    <stop offset="100%" stopColor="#0064e0" stopOpacity={0.02} />
                                </linearGradient>
                            </defs>
                            <CartesianGrid strokeDasharray="3 3" stroke="var(--sys-border)" vertical={false} />
                            <XAxis
                                dataKey="label"
                                tick={{ fontSize: 10.5, fill: 'var(--sys-faint)' }}
                                tickLine={false}
                                axisLine={false}
                                interval="preserveStartEnd"
                                minTickGap={26}
                            />
                            <YAxis
                                tick={{ fontSize: 10.5, fill: 'var(--sys-faint)' }}
                                tickLine={false}
                                axisLine={false}
                                allowDecimals={false}
                                tickFormatter={(value) => (value >= 1000 ? `${Math.round(value / 1000)}K` : value)}
                            />
                            <Tooltip content={<ChartTooltip />} />
                            <Area
                                type="monotone"
                                dataKey="value"
                                stroke="#0064e0"
                                strokeWidth={2.5}
                                fill="url(#epkUsageFill)"
                                dot={false}
                                activeDot={{ r: 4 }}
                            />
                        </AreaChart>
                    </ResponsiveContainer>
                )}
            </div>
            {chart?.sourceLabel ? (
                <p className="epk-field-hint" style={{ marginTop: 8 }}>Source: {chart.sourceLabel}</p>
            ) : null}
        </SectionCard>
    );
}

function UtilizationRing({ percent, kind }) {
    const radius = 16;
    const circumference = 2 * Math.PI * radius;
    const clamped = Math.max(0, Math.min(100, percent || 0));
    const tone = kind === 'share' ? '#8b5cf6' : clamped >= 90 ? '#ef4444' : clamped >= 75 ? '#f59e0b' : '#16a66a';

    return (
        <span
            className="epk-ring"
            role="img"
            aria-label={kind === 'share'
                ? `${clamped}% of this month's email volume`
                : `${clamped}% of the monthly allowance used`}
        >
            <svg viewBox="0 0 40 40" aria-hidden="true">
                <circle cx="20" cy="20" r={radius} fill="none" stroke="var(--sys-border)" strokeWidth="4" />
                <circle
                    cx="20"
                    cy="20"
                    r={radius}
                    fill="none"
                    stroke={tone}
                    strokeWidth="4"
                    strokeLinecap="round"
                    strokeDasharray={`${(clamped / 100) * circumference} ${circumference}`}
                />
            </svg>
            <span className="epk-ring-label">{Math.round(clamped)}%</span>
        </span>
    );
}

/**
 * Top packages ranked by this month's send volume. Finite packages show
 * allowance utilization; unlimited packages show their share of the month's
 * total volume — never a fake utilization figure.
 */
export function TopPackagesCard({ topPackages, emailHistoryHref }) {
    return (
        <SectionCard title="Top Performing Packages" labelId="epk-top-packages-title" subtitle="By emails sent this month">
            {(!topPackages || topPackages.length === 0) ? (
                <div className="epk-empty">No package usage recorded this month yet.</div>
            ) : (
                <div className="epk-top-list">
                    {topPackages.map((pkg) => (
                        <div key={pkg.id} className="epk-top-row">
                            <span className="epk-cell-icon"><Mail size={15} aria-hidden="true" /></span>
                            <span className="epk-top-meta">
                                <strong>{pkg.name}</strong>
                                <span>
                                    {formatNumber(pkg.usedThisMonth)} sent · {formatNumber(pkg.assignedGyms)} gym{pkg.assignedGyms === 1 ? '' : 's'}
                                    {pkg.percentKind === 'share' ? ' · share of volume' : ''}
                                </span>
                            </span>
                            <UtilizationRing percent={pkg.percent} kind={pkg.percentKind} />
                        </div>
                    ))}
                </div>
            )}
            <a className="epk-rail-link" href={emailHistoryHref}>
                View Email History →
            </a>
        </SectionCard>
    );
}
