import React from 'react';
import {
    CalendarCheck, CheckCircle2, PieChart, TrendingUp, UserX, XCircle,
} from 'lucide-react';
import { formatNumber } from '../../reports-overview/helpers';
import { Delta } from '../../reports-overview/components/Highlights';
import { Sparkline } from '../../reports-overview/components/charts';

const KPI_STYLE = {
    total: { tone: 'is-blue', icon: CalendarCheck, color: 'blue' },
    attended: { tone: 'is-green', icon: CheckCircle2, color: 'green' },
    attendance_rate: { tone: 'is-purple', icon: PieChart, color: 'purple' },
    no_shows: { tone: 'is-pink', icon: UserX, color: 'pink' },
    cancellations: { tone: 'is-amber', icon: XCircle, color: 'amber' },
    fill_rate: { tone: 'is-teal', icon: TrendingUp, color: 'teal' },
};

const formatValue = (kpi) => {
    if (kpi.value === null) {
        return '—';
    }
    if (kpi.format === 'percent') {
        return `${kpi.value}%`;
    }

    return formatNumber(kpi.value);
};

/**
 * The six headline tiles from the mockup, each with its daily sparkline.
 * The first (total bookings) is the filled blue tile.
 */
export default function Kpis({ kpis, compareLabel, palette }) {
    const sparkColor = (style, primary) => {
        if (primary) {
            return 'rgba(255, 255, 255, 0.85)';
        }
        if (style.color === 'pink') {
            return palette.donut[4];
        }

        return palette[style.color] ?? palette.blue;
    };

    return (
        <div className="ro-kpis cr-kpis">
            {kpis.map((kpi) => {
                const style = KPI_STYLE[kpi.key] ?? { tone: 'is-blue', icon: CalendarCheck, color: 'blue' };
                const Icon = style.icon;
                const primary = kpi.key === 'total';
                const spark = kpi.spark ?? [];

                return (
                    <section key={kpi.key} className={`ro-card ro-kpi cr-kpi${primary ? ' mr-kpi-primary' : ''}`}>
                        <div className="ro-kpi-head">
                            <span className="ro-kpi-label">{kpi.label}</span>
                            <span className={`ro-kpi-icon ${style.tone}`} aria-hidden="true">
                                <Icon size={15} />
                            </span>
                        </div>
                        <div className="ro-kpi-value">{formatValue(kpi)}</div>
                        <div className="ro-kpi-delta">
                            {kpi.delta || !kpi.sub ? (
                                <Delta
                                    delta={kpi.delta}
                                    compareLabel={compareLabel}
                                    downIsGood={kpi.down_is_good ?? false}
                                />
                            ) : (
                                <span>{kpi.sub}</span>
                            )}
                        </div>
                        {spark.some((value) => value > 0) && (
                            <div className="cr-kpi-spark">
                                <Sparkline points={spark} color={sparkColor(style, primary)} fill={!primary} id={`kpi-${kpi.key}`} />
                            </div>
                        )}
                    </section>
                );
            })}
        </div>
    );
}
