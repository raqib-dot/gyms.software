import React from 'react';
import {
    Calendar, Clock, Percent, RefreshCw, Trophy, Users,
} from 'lucide-react';
import { formatMoney } from '../../reports-overview/helpers';

function Stat({ icon: Icon, tone, label, value, sub }) {
    return (
        <section className="ro-card rr-stat">
            <span className={`rr-stat-icon ${tone}`} aria-hidden="true">
                <Icon size={15} />
            </span>
            <span className="rr-stat-copy">
                <span className="rr-stat-label">{label}</span>
                <span className="rr-stat-value">{value}</span>
                {sub && <span className="rr-stat-sub">{sub}</span>}
            </span>
        </section>
    );
}

/** The six fact tiles under the charts: best day, busiest hour, and so on. */
export default function StatsRow({ stats, symbol }) {
    return (
        <div className="rr-stats">
            <Stat
                icon={Calendar}
                tone="is-blue"
                label="Best Day"
                value={stats.best_day ? stats.best_day.label : '—'}
                sub={stats.best_day ? formatMoney(symbol, stats.best_day.amount) : 'No revenue yet'}
            />
            <Stat
                icon={Clock}
                tone="is-teal"
                label="Busiest Hour"
                value={stats.busiest_hour ? stats.busiest_hour.label : '—'}
                sub={stats.busiest_hour
                    ? `${formatMoney(symbol, stats.busiest_hour.amount)} in-club sales`
                    : 'No in-club sales yet'}
            />
            <Stat
                icon={Trophy}
                tone="is-amber"
                label="Top Category"
                value={stats.top_category ? stats.top_category.label : '—'}
                sub={stats.top_category
                    ? `${formatMoney(symbol, stats.top_category.amount)} (${stats.top_category.pct}%)`
                    : 'No revenue yet'}
            />
            <Stat
                icon={Users}
                tone="is-purple"
                label="Membership Income"
                value={formatMoney(symbol, stats.membership_income.amount)}
                sub={`${stats.membership_income.pct}% of total revenue`}
            />
            <Stat
                icon={RefreshCw}
                tone="is-green"
                label="Recurring Revenue"
                value={formatMoney(symbol, stats.recurring_revenue.amount)}
                sub={`${stats.recurring_revenue.pct}% of total revenue`}
            />
            <Stat
                icon={Percent}
                tone="is-red"
                label="Refund Rate"
                value={`${stats.refund_rate.pct}%`}
                sub={`${formatMoney(symbol, stats.refund_rate.amount)} refunded`}
            />
        </div>
    );
}
