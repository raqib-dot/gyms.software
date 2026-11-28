import React from 'react';
import {
    ArrowDownRight,
    ArrowUpRight,
    CheckCircle2,
    Clock3,
    Headset,
    Ticket,
    UserRound,
} from 'lucide-react';

const TILE_STYLE = {
    open: { icon: Ticket, tone: 'is-blue' },
    waiting_on_support: { icon: Headset, tone: 'is-purple' },
    waiting_on_you: { icon: UserRound, tone: 'is-amber' },
    resolved_this_month: { icon: CheckCircle2, tone: 'is-green' },
    avg_first_response: { icon: Clock3, tone: 'is-teal' },
};

/** The five stat tiles across the top of the page. */
export default function Kpis({ stats }) {
    return (
        <div className="ro-kpis st-kpis">
            {stats.map((stat) => {
                const style = TILE_STYLE[stat.key] ?? { icon: Ticket, tone: 'is-blue' };
                const Icon = style.icon;

                return (
                    <section key={stat.key} className="ro-card ro-kpi st-kpi">
                        <div className="ro-kpi-head">
                            <span className="ro-kpi-label">{stat.label}</span>
                            <span className={`ro-kpi-icon ${style.tone}`} aria-hidden="true">
                                <Icon size={15} />
                            </span>
                        </div>
                        <div className="ro-kpi-value">{stat.value}</div>
                        <div className="ro-kpi-delta">
                            {stat.direction === 'up' && <ArrowUpRight size={13} className="st-delta is-up" aria-hidden="true" />}
                            {stat.direction === 'down' && <ArrowDownRight size={13} className="st-delta is-down" aria-hidden="true" />}
                            <span>{stat.sub}</span>
                        </div>
                    </section>
                );
            })}
        </div>
    );
}
