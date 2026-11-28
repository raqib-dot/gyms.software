import React, { useMemo } from 'react';
import { ArrowRight, BarChart3, LineChart, UserRoundPlus, Users } from 'lucide-react';
import {
    Area,
    AreaChart,
    CartesianGrid,
    ResponsiveContainer,
    Tooltip,
    XAxis,
    YAxis,
} from 'recharts';
import { EmptyChartState, Panel, Skeleton } from './Panel';
import { formatCompact, formatCurrency, formatNumber } from './formatters';

const presetOptions = [
    ['last_7_days', 'Last 7 days'],
    ['last_30_days', 'Last 30 days'],
    ['last_90_days', 'Last 90 days'],
    ['this_month', 'This month'],
    ['last_month', 'Last month'],
    ['custom', 'Custom range'],
];

const colors = {
    newMembers: '#1677ff',
    activeMemberships: '#13b981',
    revenue: '#7c3aed',
};

function GrowthTooltip({ active, payload, label, currency }) {
    if (!active || !payload?.length) {
        return null;
    }

    return (
        <div className="ad-tooltip">
            <strong>{label}</strong>
            {payload.map((item) => (
                <p key={item.dataKey} style={{ color: item.color }}>
                    {item.name}: {item.dataKey === 'revenue' ? formatCurrency(item.value, currency) : formatNumber(item.value)}
                </p>
            ))}
        </div>
    );
}

export default function PlatformGrowthChart({ data, loading, onDatePresetChange }) {
    const currency = data?.currency ?? 'GBP';
    const chartData = useMemo(() => {
        const labels = Array.isArray(data?.labels) ? data.labels : [];
        const series = Array.isArray(data?.series) ? data.series : [];

        return labels.map((label, index) => {
            const row = { label };
            series.forEach((serie) => {
                row[serie.key] = Number(serie.data?.[index] ?? 0);
            });
            return row;
        });
    }, [data]);
    const hasData = chartData.some((row) => Object.entries(row).some(([key, value]) => key !== 'label' && Number(value) > 0));
    const latest = chartData.at(-1) ?? {};
    const summary = {
        newMembers: Number(latest.newMembers ?? 0),
        activeMemberships: Number(latest.activeMemberships ?? 0),
        revenue: Number(latest.revenue ?? 0),
    };

    return (
        <Panel
            title="Platform Growth (Overview)"
            className="ad-panel-growth"
            action={(
                <label className="ad-select-label">
                    <span className="sr-only">Growth chart date range</span>
                    <select
                        className="ad-compact-select"
                        defaultValue="last_30_days"
                        onChange={(event) => onDatePresetChange(event.target.value)}
                    >
                        {presetOptions.map(([value, label]) => (
                            <option value={value} key={value}>{label}</option>
                        ))}
                    </select>
                </label>
            )}
        >
            {loading && !data ? (
                <Skeleton rows={5} />
            ) : (
                <>
                    <div className="ad-chart-summary">
                        <div>
                            <span className="ad-summary-icon is-blue"><UserRoundPlus size={16} aria-hidden="true" /></span>
                            <p>New Members</p>
                            <strong>{formatNumber(summary.newMembers)}</strong>
                        </div>
                        <div>
                            <span className="ad-summary-icon is-green"><Users size={16} aria-hidden="true" /></span>
                            <p>Active Memberships</p>
                            <strong>{formatNumber(summary.activeMemberships)}</strong>
                        </div>
                        <div>
                            <span className="ad-summary-icon is-purple"><BarChart3 size={16} aria-hidden="true" /></span>
                            <p>Revenue</p>
                            <strong>{formatCurrency(summary.revenue, currency)}</strong>
                        </div>
                    </div>
                    {!hasData ? (
                        <EmptyChartState
                            icon={LineChart}
                            title="No growth recorded yet"
                            body="Once gyms start adding members, memberships, and payments, this chart will show platform growth over time."
                            action={(
                                <a className="ad-empty-action" href="/super-admin/gyms/create">
                                    Add New Gym
                                    <ArrowRight size={15} aria-hidden="true" />
                                </a>
                            )}
                        />
                    ) : (
                        <div className="ad-growth-chart" aria-label="Platform growth chart">
                            <ResponsiveContainer width="100%" height="100%">
                                <AreaChart data={chartData} margin={{ top: 8, right: 8, left: -18, bottom: 0 }}>
                                    <CartesianGrid strokeDasharray="3 3" vertical={false} />
                                    <XAxis dataKey="label" tickLine={false} axisLine={false} />
                                    <YAxis yAxisId="left" tickFormatter={formatCompact} tickLine={false} axisLine={false} />
                                    <YAxis yAxisId="right" orientation="right" tickFormatter={(value) => formatCompact(value)} tickLine={false} axisLine={false} />
                                    <Tooltip content={<GrowthTooltip currency={currency} />} />
                                    <Area yAxisId="left" type="monotone" dataKey="newMembers" name="New Members" stroke={colors.newMembers} strokeWidth={3} fill={colors.newMembers} fillOpacity={0.14} />
                                    <Area yAxisId="left" type="monotone" dataKey="activeMemberships" name="Active Memberships" stroke={colors.activeMemberships} strokeWidth={3} fill={colors.activeMemberships} fillOpacity={0.12} />
                                    <Area yAxisId="right" type="monotone" dataKey="revenue" name="Revenue" stroke={colors.revenue} strokeWidth={3} fill={colors.revenue} fillOpacity={0.1} />
                                </AreaChart>
                            </ResponsiveContainer>
                        </div>
                    )}
                </>
            )}
        </Panel>
    );
}
