import React from 'react';
import { formatMoney } from '../formatters';

const TOP_COUNT = 5;

export default function RevenueByGym({ gyms, currency, onViewAll }) {
    const top = gyms.slice(0, TOP_COUNT);
    const max = top.length ? top[0].revenue : 0;

    return (
        <section className="arr-card arr-panel arr-bygym-panel">
            <div className="arr-panel-head">
                <div>
                    <h2>Revenue by Gym</h2>
                    <p>Top gyms by revenue in the selected period</p>
                </div>
                <div className="arr-panel-actions">
                    <button type="button" className="arr-ghost-btn" onClick={onViewAll}>
                        View All
                    </button>
                </div>
            </div>
            {top.length === 0 ? (
                <p className="arr-empty">No gyms with revenue in this period.</p>
            ) : (
                <ul className="arr-bygym-list">
                    {top.map((gym) => (
                        <li key={gym.id}>
                            <span className="arr-bygym-name" title={gym.name}>{gym.name}</span>
                            <span className="arr-bygym-track">
                                <span
                                    className="arr-bygym-bar"
                                    style={{ width: `${max > 0 ? Math.max(4, (gym.revenue / max) * 100) : 0}%` }}
                                />
                            </span>
                            <span className="arr-bygym-amount">{formatMoney(gym.revenue, currency)}</span>
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}
