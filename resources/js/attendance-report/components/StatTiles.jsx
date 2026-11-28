import React from 'react';
import {
    CalendarDays, Clock3, ScanLine, UserMinus, Users,
} from 'lucide-react';
import { formatNumber } from '../../reports-overview/helpers';
import { Delta } from '../../reports-overview/components/Highlights';

/**
 * The five small tiles under the charts. "Missed expected visits" counts
 * members who visited in the previous period but not in this one.
 */
export default function StatTiles({ stats, compareLabel }) {
    const tiles = [
        {
            key: 'busiest_day',
            icon: CalendarDays,
            tone: 'is-blue',
            label: 'Busiest Day',
            value: stats.busiest_day.value ?? '—',
            sub: stats.busiest_day.sub ?? 'No check-ins in this period',
        },
        {
            key: 'top_method',
            icon: ScanLine,
            tone: 'is-purple',
            label: 'Most Common Method',
            value: stats.top_method.value ?? '—',
            sub: stats.top_method.sub ?? 'No check-ins in this period',
        },
        {
            key: 'first_checkin',
            icon: Clock3,
            tone: 'is-teal',
            label: 'Avg. First Check-in Time',
            value: stats.first_checkin.value ?? '—',
            sub: stats.first_checkin.value ? stats.first_checkin.sub : 'No check-ins in this period',
        },
        {
            key: 'returning_rate',
            icon: Users,
            tone: 'is-green',
            label: 'Returning Visitor Rate',
            value: stats.returning_rate.value === null ? '—' : `${stats.returning_rate.value}%`,
            delta: stats.returning_rate.delta,
        },
        {
            key: 'missed_visits',
            icon: UserMinus,
            tone: 'is-amber',
            label: 'Missed Expected Visits',
            value: formatNumber(stats.missed_visits.value),
            delta: stats.missed_visits.delta,
            downIsGood: true,
        },
    ];

    return (
        <div className="mr-stats ar-stats">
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
                                {tile.sub ?? (
                                    <Delta
                                        delta={tile.delta}
                                        compareLabel={compareLabel}
                                        downIsGood={tile.downIsGood ?? false}
                                    />
                                )}
                            </span>
                        </div>
                    </section>
                );
            })}
        </div>
    );
}
