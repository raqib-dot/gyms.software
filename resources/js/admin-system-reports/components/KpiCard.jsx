import React from 'react';
import { Area, AreaChart, ResponsiveContainer } from 'recharts';
import { ArrowDownRight, ArrowUpRight, Building2, CircleDollarSign, Minus, ShieldCheck, Users } from 'lucide-react';
import { formatMoney, formatNumber, formatTrendPct } from '../formatters';

const meta = {
    totalGyms: { icon: Building2, tone: 'blue', color: 'gyms' },
    totalUsers: { icon: Users, tone: 'green', color: 'users' },
    activeMemberships: { icon: ShieldCheck, tone: 'amber', color: 'memberships' },
    totalRevenue: { icon: CircleDollarSign, tone: 'rose', color: 'revenue' },
};

export default function KpiCard({ kpi, currency, otherCurrencies = [], palette }) {
    const { icon: Icon, tone, color } = meta[kpi.key] ?? meta.totalGyms;
    const strokeColor = palette[color];
    const TrendIcon = kpi.direction === 'up' ? ArrowUpRight : kpi.direction === 'down' ? ArrowDownRight : Minus;
    const sparkData = (kpi.spark ?? []).map((value, i) => ({ i, value }));
    const gradientId = `asr-spark-${kpi.key}`;

    return (
        <div className="asr-card asr-kpi">
            <div className="asr-kpi-top">
                <span className={`asr-kpi-icon tone-${tone}`}>
                    <Icon size={21} aria-hidden="true" />
                </span>
                <div>
                    <p className="asr-kpi-label">
                        {kpi.label}
                        {kpi.isCurrency && otherCurrencies.length > 0 ? ` (${currency} only)` : ''}
                    </p>
                </div>
            </div>
            <div className="asr-kpi-main">
                <p className="asr-kpi-value">
                    {kpi.isCurrency ? formatMoney(kpi.value, currency) : formatNumber(kpi.value)}
                </p>
                <div className="asr-kpi-spark" aria-hidden="true">
                    {sparkData.length > 1 && (
                        <ResponsiveContainer width="100%" height="100%">
                            <AreaChart data={sparkData} margin={{ top: 4, right: 0, bottom: 0, left: 0 }}>
                                <defs>
                                    <linearGradient id={gradientId} x1="0" y1="0" x2="0" y2="1">
                                        <stop offset="0%" stopColor={strokeColor} stopOpacity={0.25} />
                                        <stop offset="100%" stopColor={strokeColor} stopOpacity={0} />
                                    </linearGradient>
                                </defs>
                                <Area
                                    type="monotone"
                                    dataKey="value"
                                    stroke={strokeColor}
                                    strokeWidth={2}
                                    fill={`url(#${gradientId})`}
                                    isAnimationActive={false}
                                />
                            </AreaChart>
                        </ResponsiveContainer>
                    )}
                </div>
            </div>
            <p className={`asr-kpi-trend asr-trend-${kpi.direction}`}>
                <TrendIcon size={14} aria-hidden="true" />
                {kpi.delta != null && kpi.delta > 0 && <span>{formatNumber(kpi.delta)}</span>}
                <span>({formatTrendPct(kpi.trendPct)})</span>
                <span className="asr-trend-note">vs previous period</span>
            </p>
        </div>
    );
}
