import React from 'react';
import { ArrowDownRight, ArrowUpRight, Building2, ChartNoAxesCombined, Minus, ReceiptText, Sunrise, Wallet } from 'lucide-react';
import { formatDate, formatMoney, formatNumber, formatTrendPct } from '../formatters';

const meta = {
    totalRevenue: { icon: Wallet, tone: 'violet' },
    gymsWithRevenue: { icon: Building2, tone: 'blue' },
    avgPerDay: { icon: ChartNoAxesCombined, tone: 'green' },
    peakDay: { icon: Sunrise, tone: 'amber' },
    transactions: { icon: ReceiptText, tone: 'rose' },
};

export default function KpiCard({ kpi, currency, comparisonLabel }) {
    const { icon: Icon, tone } = meta[kpi.key] ?? meta.totalRevenue;
    const TrendIcon = kpi.direction === 'up' ? ArrowUpRight : kpi.direction === 'down' ? ArrowDownRight : Minus;

    return (
        <div className="arr-card arr-kpi">
            <span className={`arr-kpi-icon tone-${tone}`}>
                <Icon size={20} aria-hidden="true" />
            </span>
            <div className="arr-kpi-body">
                <p className="arr-kpi-label">{kpi.label}</p>
                <p className="arr-kpi-value">
                    {kpi.isCurrency ? formatMoney(kpi.value, currency) : formatNumber(kpi.value)}
                </p>
                {kpi.note && <p className="arr-kpi-note">{formatDate(kpi.note)}</p>}
                {kpi.trendPct != null && (
                    <p className={`arr-kpi-trend arr-trend-${kpi.direction}`}>
                        <TrendIcon size={13} aria-hidden="true" />
                        <span>{formatTrendPct(kpi.trendPct)}</span>
                        <span className="arr-trend-note">{comparisonLabel}</span>
                    </p>
                )}
            </div>
        </div>
    );
}
