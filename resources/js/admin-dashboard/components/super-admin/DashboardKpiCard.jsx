import React from 'react';
import {
    Activity,
    ArrowDownRight,
    ArrowUpRight,
    Building2,
    CircleDollarSign,
    Users,
    WalletCards,
} from 'lucide-react';
import { formatEmptyMetricState, formatMetricValue, formatTrend } from './formatters';
import { Skeleton } from './Panel';

const icons = {
    totalGyms: Building2,
    totalMembers: Users,
    activeMemberships: WalletCards,
    monthlyRevenue: CircleDollarSign,
    churnRate: Activity,
};

const tones = {
    totalGyms: 'purple',
    totalMembers: 'blue',
    activeMemberships: 'green',
    monthlyRevenue: 'orange',
    churnRate: 'red',
};

export default function DashboardKpiCard({ metricKey, kpi, loading }) {
    const Icon = icons[metricKey] ?? Activity;
    const trend = formatTrend(metricKey, kpi);
    const TrendIcon = trend.direction === 'neutral' ? null : trend.direction === 'down' ? ArrowDownRight : ArrowUpRight;
    const route = kpi?.route ?? '#';
    const emptyState = formatEmptyMetricState(metricKey, kpi);
    const subtitle = trend.direction === 'neutral' ? emptyState.subtitle : kpi?.subtitle;

    if (loading && !kpi) {
        return (
            <div className="ad-metric-card">
                <Skeleton rows={4} />
            </div>
        );
    }

    return (
        <a
            className={`ad-metric-card tone-${tones[metricKey] ?? 'blue'}`}
            href={route}
            aria-label={`${kpi?.label ?? 'Dashboard metric'}: ${formatMetricValue(kpi)}`}
        >
            <div className="ad-metric-top">
                <span className="ad-metric-icon">
                    <Icon size={24} aria-hidden="true" />
                </span>
                <p className="ad-metric-label">{kpi?.label}</p>
            </div>
            <div className="ad-metric-main">
                <div>
                    <p className="ad-metric-value">{formatMetricValue(kpi)}</p>
                    <p className="ad-metric-note">{subtitle}</p>
                </div>
            </div>
            <div className="ad-metric-footer">
                <span className={`ad-trend is-${trend.direction}`}>
                    {TrendIcon && <TrendIcon size={14} aria-hidden="true" />}
                    {trend.value ?? trend.label}
                </span>
                {trend.value && <span>{trend.label}</span>}
            </div>
        </a>
    );
}
