import React from 'react';
import { Area, AreaChart, ResponsiveContainer } from 'recharts';
import { Building2, CreditCard, Info, ShieldCheck, TriangleAlert, Users } from 'lucide-react';
import { formatNumber } from '../formatters';

const meta = {
    totalGyms: { icon: Building2, tone: 'blue' },
    activeGyms: { icon: ShieldCheck, tone: 'teal' },
    totalMembers: { icon: Users, tone: 'purple' },
    activeMemberships: { icon: CreditCard, tone: 'green' },
    atRiskGyms: { icon: TriangleAlert, tone: 'rose' },
};

export default function KpiCard({ kpi, palette }) {
    const { icon: Icon, tone } = meta[kpi.key] ?? meta.totalGyms;
    const strokeColor = {
        blue: palette.gyms,
        teal: palette.active,
        purple: palette.newSeries,
        green: palette.members,
        rose: palette.overdue,
    }[tone];

    const sparkData = (kpi.spark ?? []).map((value, i) => ({ i, value }));
    const gradientId = `agr-spark-${kpi.key}`;

    return (
        <article className="agr-card agr-kpi">
            <div className="agr-kpi-head">
                <span className={`agr-kpi-icon tone-${tone}`}>
                    <Icon size={19} aria-hidden="true" />
                </span>
                <p className="agr-kpi-label">
                    {kpi.label}
                    {kpi.hint && (
                        <span className="agr-hint" tabIndex={0} role="note" aria-label={kpi.hint} data-tip={kpi.hint}>
                            <Info size={12} aria-hidden="true" />
                        </span>
                    )}
                </p>
            </div>

            <div className="agr-kpi-figures">
                <p className="agr-kpi-value">{formatNumber(kpi.value)}</p>
                {kpi.badge && <span className={`agr-badge tone-${kpi.badgeTone}`}>{kpi.badge}</span>}
            </div>

            <p className="agr-kpi-note">{kpi.note}</p>

            <div className="agr-kpi-spark" aria-hidden="true">
                {sparkData.length > 1 && (
                    <ResponsiveContainer width="100%" height="100%" initialDimension={{ width: 180, height: 42 }}>
                        <AreaChart data={sparkData} margin={{ top: 4, right: 0, bottom: 0, left: 0 }}>
                            <defs>
                                <linearGradient id={gradientId} x1="0" y1="0" x2="0" y2="1">
                                    <stop offset="0%" stopColor={strokeColor} stopOpacity={0.28} />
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
        </article>
    );
}
