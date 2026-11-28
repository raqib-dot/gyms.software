import React from 'react';
import {
    Banknote, CalendarCheck, RotateCcw, UserMinus, UserPlus, Users,
} from 'lucide-react';
import { formatMoney, formatNumber } from '../../reports-overview/helpers';
import { Delta } from '../../reports-overview/components/Highlights';

const KPI_STYLE = {
    active: { tone: 'is-blue', icon: Users },
    new: { tone: 'is-green', icon: UserPlus },
    cancelled: { tone: 'is-red', icon: UserMinus },
    churn: { tone: 'is-purple', icon: RotateCcw },
    mrr: { tone: 'is-amber', icon: Banknote },
    renewals_due: { tone: 'is-teal', icon: CalendarCheck },
};

const formatValue = (kpi, symbol) => {
    if (kpi.format === 'money') {
        return formatMoney(symbol, kpi.value);
    }
    if (kpi.format === 'percent') {
        return kpi.value === null ? '—' : `${kpi.value}%`;
    }
    if (kpi.format === 'signed') {
        return `${kpi.value >= 0 ? '+' : ''}${formatNumber(kpi.value)}`;
    }

    return formatNumber(kpi.value);
};

/**
 * The six headline tiles. The first (active memberships) is the filled blue
 * tile from the mockup; the rest are regular cards.
 */
export default function Kpis({ kpis, symbol, compareLabel }) {
    return (
        <div className="ro-kpis mr-kpis">
            {kpis.map((kpi) => {
                const style = KPI_STYLE[kpi.key] ?? { tone: 'is-blue', icon: Users };
                const Icon = style.icon;
                const primary = kpi.key === 'active';

                return (
                    <section key={kpi.key} className={`ro-card ro-kpi${primary ? ' mr-kpi-primary' : ''}`}>
                        <div className="ro-kpi-head">
                            <span className="ro-kpi-label">{kpi.label}</span>
                            <span className={`ro-kpi-icon ${style.tone}`} aria-hidden="true">
                                <Icon size={15} />
                            </span>
                        </div>
                        <div className="ro-kpi-value">{formatValue(kpi, symbol)}</div>
                        <div className="ro-kpi-delta">
                            {kpi.link ? (
                                <>
                                    <span>{kpi.sub}</span>
                                    <a className="mr-kpi-link" href={kpi.link}>View all →</a>
                                </>
                            ) : (
                                <Delta
                                    delta={kpi.delta}
                                    compareLabel={compareLabel}
                                    downIsGood={kpi.tone === 'inverse'}
                                />
                            )}
                        </div>
                    </section>
                );
            })}
        </div>
    );
}
