import React from 'react';
import {
    AlertCircle, ArrowRight, PiggyBank, Receipt, RotateCcw, ShoppingCart, TrendingUp,
} from 'lucide-react';
import { formatMoney, formatNumber } from '../../reports-overview/helpers';
import { Delta } from './shared';

const ICONS = {
    total_revenue: PiggyBank,
    transactions: ShoppingCart,
    average_transaction: Receipt,
    refunds: RotateCcw,
    outstanding: AlertCircle,
    growth: TrendingUp,
};

const TONES = {
    transactions: 'is-blue',
    average_transaction: 'is-teal',
    refunds: 'is-red',
    outstanding: 'is-amber',
    growth: 'is-green',
};

function value(kpi, symbol) {
    if (kpi.format === 'growth') {
        if (kpi.value === null) {
            return '—';
        }

        return `${kpi.value > 0 ? '▲ ' : (kpi.value < 0 ? '▼ ' : '')}${Math.abs(kpi.value)}%`;
    }
    if (kpi.format === 'money') {
        return formatMoney(symbol, kpi.value);
    }

    return formatNumber(kpi.value);
}

/**
 * The six headline tiles. Total Revenue is the filled blue tile from the
 * mockup; the rest are plain cards with a colored icon.
 */
export default function Kpis({ kpis, symbol, compareLabel }) {
    return (
        <div className="rr-kpis">
            {kpis.map((kpi) => {
                const Icon = ICONS[kpi.key] ?? Receipt;
                const primary = kpi.key === 'total_revenue';
                const growthTone = kpi.format === 'growth'
                    ? (kpi.value > 0 ? 'is-good' : (kpi.value < 0 ? 'is-bad' : ''))
                    : '';

                return (
                    <section key={kpi.key} className={`ro-card rr-kpi${primary ? ' is-primary' : ''}`}>
                        <div className="rr-kpi-head">
                            <span className="rr-kpi-label">{kpi.label}</span>
                            <span className={`rr-kpi-icon ${primary ? 'is-onblue' : (TONES[kpi.key] ?? 'is-blue')}`} aria-hidden="true">
                                <Icon size={15} />
                            </span>
                        </div>
                        <div className={`rr-kpi-value ${growthTone}`}>{value(kpi, symbol)}</div>
                        <div className="rr-kpi-foot">
                            {kpi.key === 'growth' ? (
                                <span className="rr-delta-note">
                                    {kpi.change === undefined || kpi.value === null
                                        ? compareLabel
                                        : `${formatMoney(symbol, Math.abs(kpi.change))} ${kpi.change >= 0 ? 'increase' : 'decrease'}`}
                                </span>
                            ) : kpi.link ? (
                                <a className="rr-kpi-link" href={kpi.link}>
                                    View details
                                    <ArrowRight size={12} />
                                </a>
                            ) : (
                                <Delta delta={kpi.delta} invert={kpi.tone === 'inverse'} compareLabel={compareLabel} />
                            )}
                        </div>
                    </section>
                );
            })}
        </div>
    );
}
