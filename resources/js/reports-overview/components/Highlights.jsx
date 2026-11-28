import React from 'react';
import { ArrowDownRight, ArrowUpRight } from 'lucide-react';
import { formatMoney, formatNumber } from '../helpers';
import { RingGauge, SemiGauge, Sparkline } from './charts';

export function Delta({ delta, compareLabel, downIsGood = false }) {
    if (!delta) {
        return <span className="ro-delta is-flat">— {compareLabel}</span>;
    }

    const better = delta.direction === 'up' ? !downIsGood : (delta.direction === 'down' ? downIsGood : null);
    const tone = delta.direction === 'flat' ? 'is-flat' : (better ? 'is-up' : 'is-down');

    return (
        <>
            <span className={`ro-delta ${tone}`}>
                {delta.direction === 'down'
                    ? <ArrowDownRight size={12} aria-label="Down" />
                    : <ArrowUpRight size={12} aria-label="Up" />}
                {delta.pct}{delta.unit === 'pts' ? ' pts' : '%'}
            </span>
            <span>{compareLabel}</span>
        </>
    );
}

/**
 * The four secondary cards under the charts: growth, capacity utilization,
 * retention, outstanding balances.
 */
export default function Highlights({ highlights, compareLabel, symbol, palette, visible }) {
    const growth = highlights.membership_growth;
    const capacity = highlights.capacity;
    const retention = highlights.retention;
    const outstanding = highlights.outstanding;

    return (
        <div className="ro-highlights">
            {visible.memberships && (
                <section className="ro-card ro-highlight">
                    <div className="ro-highlight-copy">
                        <h3 className="ro-highlight-title">Membership Growth</h3>
                        <p className="ro-highlight-value is-green">
                            {growth.value >= 0 ? '+' : ''}{formatNumber(growth.value)}
                        </p>
                        <p className="ro-highlight-sub">{growth.sub}</p>
                        <p className="ro-highlight-delta">
                            <Delta delta={growth.delta} compareLabel={compareLabel} />
                        </p>
                    </div>
                    <Sparkline points={growth.points} color={palette.green} fill id="growth" />
                </section>
            )}

            {visible.classes && (
                <section className="ro-card ro-highlight">
                    <div className="ro-highlight-copy">
                        <h3 className="ro-highlight-title">Class Capacity Utilization</h3>
                        <p className="ro-highlight-value">{capacity.value === null ? '—' : `${capacity.value}%`}</p>
                        <p className="ro-highlight-sub">{capacity.sub}</p>
                        <p className="ro-highlight-delta">
                            <Delta delta={capacity.delta} compareLabel={compareLabel} />
                        </p>
                    </div>
                    <SemiGauge value={capacity.value} color={palette.purple} track={palette.track} />
                </section>
            )}

            {visible.memberships && (
                <section className="ro-card ro-highlight">
                    <div className="ro-highlight-copy">
                        <h3 className="ro-highlight-title">Retention Rate</h3>
                        <p className="ro-highlight-value">{retention.value === null ? '—' : `${retention.value}%`}</p>
                        <p className="ro-highlight-sub">{retention.sub}</p>
                        <p className="ro-highlight-delta">
                            <Delta delta={retention.delta} compareLabel={compareLabel} />
                        </p>
                    </div>
                    <RingGauge value={retention.value} color={palette.teal} track={palette.track} />
                </section>
            )}

            {visible.revenue && (
                <section className="ro-card ro-highlight">
                    <div className="ro-highlight-copy">
                        <h3 className="ro-highlight-title">Outstanding Balances</h3>
                        <p className="ro-highlight-value">{formatMoney(symbol, outstanding.value)}</p>
                        <p className="ro-highlight-sub">
                            From {formatNumber(outstanding.members)} {outstanding.members === 1 ? 'member' : 'members'}
                        </p>
                        <p className="ro-highlight-delta">
                            <Delta delta={outstanding.delta} compareLabel={compareLabel} downIsGood />
                        </p>
                    </div>
                    <Sparkline points={outstanding.points} color={palette.amber} id="owed" />
                </section>
            )}
        </div>
    );
}
