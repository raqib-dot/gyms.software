import React from 'react';
import {
    CalendarCheck, Clock, Timer, TrendingUp, UserCheck, Users,
} from 'lucide-react';
import { formatNumber } from '../../reports-overview/helpers';
import { Delta } from '../../reports-overview/components/Highlights';

const KPI_STYLE = {
    total: { tone: 'is-blue', icon: CalendarCheck },
    unique: { tone: 'is-green', icon: Users },
    avg_per_day: { tone: 'is-purple', icon: TrendingUp },
    peak_hour: { tone: 'is-amber', icon: Clock },
    avg_duration: { tone: 'is-teal', icon: Timer },
    attendance_rate: { tone: 'is-pink', icon: UserCheck },
};

const formatValue = (kpi) => {
    if (kpi.value === null) {
        return '—';
    }
    if (kpi.format === 'percent') {
        return `${kpi.value}%`;
    }
    if (kpi.format === 'minutes') {
        return `${formatNumber(kpi.value)} min`;
    }
    if (kpi.format === 'text') {
        return kpi.value;
    }
    if (kpi.format === 'decimal') {
        return Number(kpi.value).toLocaleString('en-GB', { minimumFractionDigits: 1, maximumFractionDigits: 1 });
    }

    return formatNumber(kpi.value);
};

/**
 * The six headline tiles. The first (total check-ins) is the filled blue
 * tile from the mockup; the rest are regular cards.
 */
export default function Kpis({ kpis, compareLabel }) {
    return (
        <div className="ro-kpis mr-kpis ar-kpis">
            {kpis.map((kpi) => {
                const style = KPI_STYLE[kpi.key] ?? { tone: 'is-blue', icon: Users };
                const Icon = style.icon;
                const primary = kpi.key === 'total';

                return (
                    <section key={kpi.key} className={`ro-card ro-kpi${primary ? ' mr-kpi-primary' : ''}`}>
                        <div className="ro-kpi-head">
                            <span className="ro-kpi-label">{kpi.label}</span>
                            <span className={`ro-kpi-icon ${style.tone}`} aria-hidden="true">
                                <Icon size={15} />
                            </span>
                        </div>
                        <div className="ro-kpi-value">{formatValue(kpi)}</div>
                        <div className="ro-kpi-delta">
                            {kpi.delta || !kpi.sub ? (
                                <Delta delta={kpi.delta} compareLabel={compareLabel} />
                            ) : (
                                <span>{kpi.sub}</span>
                            )}
                        </div>
                    </section>
                );
            })}
        </div>
    );
}
