import React from 'react';
import { CalendarDays, KeyRound, LogIn, Mail, Users } from 'lucide-react';

const ICONS = {
    active: Users,
    signed_in: LogIn,
    classes: CalendarDays,
    invites: Mail,
    two_factor: KeyRound,
};

export default function MetricRow({ metrics = [], onSelect }) {
    if (metrics.length === 0) {
        return null;
    }

    return (
        <section className="stf-metric-grid" aria-label="Staff overview">
            {metrics.map((metric) => {
                const Icon = ICONS[metric.id] ?? Users;
                const target = metric.id === 'invites' ? 'invitations' : null;

                return (
                    <article className="stf-metric" data-tone={metric.tone} key={metric.id}>
                        <div className="stf-metric-head">
                            <span className="stf-metric-label">{metric.label}</span>
                            <span className="stf-metric-icon" aria-hidden="true"><Icon size={16} /></span>
                        </div>
                        <div className="stf-metric-value">{metric.value}</div>
                        {target
                            ? (
                                <button type="button" className="stf-metric-link" onClick={() => onSelect(target)}>
                                    {metric.foot}
                                </button>
                            )
                            : <p className="stf-metric-foot">{metric.foot}</p>}
                    </article>
                );
            })}
        </section>
    );
}
