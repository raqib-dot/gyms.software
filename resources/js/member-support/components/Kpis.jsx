import React from 'react';
import {
    ArrowDownRight,
    ArrowUpRight,
    CheckCircle2,
    Clock3,
    MessageCircle,
    Timer,
    UserRound,
} from 'lucide-react';

const TILE_ICONS = {
    open_cases: MessageCircle,
    waiting_on_staff: Clock3,
    waiting_on_member: UserRound,
    resolved_this_week: CheckCircle2,
    avg_response_time: Timer,
};

/** The five stat tiles across the top of the page. */
export default function Kpis({ stats }) {
    return (
        <div className="ro-kpis st-kpis">
            {stats.map((stat) => {
                const Icon = TILE_ICONS[stat.key] ?? MessageCircle;

                return (
                    <section key={stat.key} className="ro-card ro-kpi st-kpi">
                        <div className="ro-kpi-head">
                            <span className="ro-kpi-label">{stat.label}</span>
                            <span className={`ro-kpi-icon is-${stat.tone}`} aria-hidden="true">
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
