import React from 'react';
import { Area, AreaChart, ResponsiveContainer } from 'recharts';
import { ArrowDownRight, ArrowUpRight, Info, UserMinus, UserPlus, Users, UserCheck } from 'lucide-react';
import { formatNumber } from '../formatters';

const meta = {
    totalUsers: { icon: Users, tone: 'blue' },
    activeUsers: { icon: UserCheck, tone: 'teal' },
    newUsers: { icon: UserPlus, tone: 'purple' },
    suspendedUsers: { icon: UserMinus, tone: 'rose' },
};

export default function KpiCard({ kpi, palette }) {
    const { icon: Icon, tone } = meta[kpi.key] ?? meta.totalUsers;
    const strokeColor = {
        blue: palette.users,
        teal: palette.active,
        purple: palette.trainers,
        rose: palette.suspended,
    }[tone];

    const sparkData = (kpi.spark ?? []).map((value, i) => ({ i, value }));
    const gradientId = `aur-spark-${kpi.key}`;
    const TrendIcon = kpi.direction === 'down' ? ArrowDownRight : ArrowUpRight;

    return (
        <article className="aur-card aur-kpi">
            <div className="aur-kpi-head">
                <span className={`aur-kpi-icon tone-${tone}`}>
                    <Icon size={19} aria-hidden="true" />
                </span>
                <p className="aur-kpi-label">
                    {kpi.label}
                    {kpi.hint && (
                        <span className="aur-hint" tabIndex={0} role="note" aria-label={kpi.hint} data-tip={kpi.hint}>
                            <Info size={12} aria-hidden="true" />
                        </span>
                    )}
                </p>
            </div>

            <p className="aur-kpi-value">{formatNumber(kpi.value)}</p>

            {kpi.badge && (
                <span className={`aur-badge tone-${kpi.badgeTone}`}>
                    {kpi.direction !== 'flat' && kpi.trendPct !== null && (
                        <TrendIcon size={12} aria-hidden="true" />
                    )}
                    {kpi.badge}
                </span>
            )}

            <p className="aur-kpi-note">{kpi.note}</p>

            <div className="aur-kpi-spark" aria-hidden="true">
                {sparkData.length > 1 && (
                    <ResponsiveContainer width="100%" height="100%" initialDimension={{ width: 240, height: 40 }}>
                        <AreaChart data={sparkData} margin={{ top: 4, right: 0, bottom: 0, left: 0 }}>
                            <defs>
                                <linearGradient id={gradientId} x1="0" y1="0" x2="0" y2="1">
                                    <stop offset="0%" stopColor={strokeColor} stopOpacity={0.24} />
                                    <stop offset="100%" stopColor={strokeColor} stopOpacity={0} />
                                </linearGradient>
                            </defs>
                            <Area
                                type="monotone"
                                dataKey="value"
                                stroke={strokeColor}
                                strokeWidth={1.8}
                                fill={`url(#${gradientId})`}
                                isAnimationActive={false}
                            />
                        </AreaChart>
                    </ResponsiveContainer>
                )}
            </div>
        </article>
    );
}
