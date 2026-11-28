import React from 'react';
import {
    Banknote, CalendarCheck, Clock, PauseCircle, RefreshCw, ShieldCheck,
} from 'lucide-react';
import { formatMoney, formatNumber } from '../../reports-overview/helpers';
import { Delta } from '../../reports-overview/components/Highlights';

/**
 * The six small tiles under the charts. The schema has no trial or
 * freeze-request data, so the mockup's tiles for those are replaced with
 * renewals processed, memberships on pause and the auto-renew share.
 */
export default function StatTiles({ stats, symbol, compareLabel }) {
    const tiles = [
        {
            key: 'retention',
            icon: ShieldCheck,
            tone: 'is-blue',
            label: 'Retention Rate',
            value: stats.retention.value === null ? '—' : `${stats.retention.value}%`,
            delta: stats.retention.delta,
        },
        {
            key: 'avg_length',
            icon: Clock,
            tone: 'is-purple',
            label: 'Avg Membership Length',
            value: stats.avg_length_months.value === null ? '—' : `${stats.avg_length_months.value} months`,
            // The payload compares against the average 30 days ago, not the
            // toolbar window, and the unit is months — rendered by hand.
            sub: stats.avg_length_months.delta
                ? `${stats.avg_length_months.delta.direction === 'down' ? '−' : '+'}${stats.avg_length_months.delta.pct} mo vs 30 days ago`
                : 'vs 30 days ago',
        },
        {
            key: 'avg_revenue',
            icon: Banknote,
            tone: 'is-green',
            label: 'Avg Revenue Per Member',
            value: formatMoney(symbol, stats.avg_revenue_per_member.value),
            delta: stats.avg_revenue_per_member.delta,
        },
        {
            key: 'renewals',
            icon: RefreshCw,
            tone: 'is-teal',
            label: 'Renewals Processed',
            value: formatNumber(stats.renewals_processed.value),
            delta: stats.renewals_processed.delta,
        },
        {
            key: 'paused',
            icon: PauseCircle,
            tone: 'is-amber',
            label: 'On Pause',
            value: formatNumber(stats.paused.value),
            sub: 'right now',
        },
        {
            key: 'auto_renew',
            icon: CalendarCheck,
            tone: 'is-pink',
            label: 'Auto-Renew Share',
            value: stats.auto_renew_share.value === null ? '—' : `${stats.auto_renew_share.value}%`,
            sub: 'of active memberships',
        },
    ];

    return (
        <div className="mr-stats">
            {tiles.map((tile) => {
                const Icon = tile.icon;

                return (
                    <section key={tile.key} className="ro-card mr-stat">
                        <span className={`ro-kpi-icon ${tile.tone}`} aria-hidden="true">
                            <Icon size={15} />
                        </span>
                        <div className="mr-stat-copy">
                            <span className="ro-kpi-label">{tile.label}</span>
                            <span className="mr-stat-value">{tile.value}</span>
                            <span className="mr-stat-delta">
                                {tile.sub ?? <Delta delta={tile.delta} compareLabel={compareLabel} />}
                            </span>
                        </div>
                    </section>
                );
            })}
        </div>
    );
}
