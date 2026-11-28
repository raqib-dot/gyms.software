import React from 'react';
import { CalendarDays, CircleAlert, ShieldAlert, TrendingUp, Users } from 'lucide-react';

const ICONS = {
    members: Users,
    alert: CircleAlert,
    shield: ShieldAlert,
    calendar: CalendarDays,
    trend: TrendingUp,
};

export default function StatCards({ stats }) {
    return (
        <div className="gcm-stats">
            {stats.map((stat) => {
                const Icon = ICONS[stat.icon] ?? Users;

                return (
                    <div className="gcm-stat" key={stat.key}>
                        <span className="gcm-stat-icon" data-tone={stat.tone}>
                            <Icon size={19} aria-hidden="true" />
                        </span>
                        <div className="gcm-stat-body">
                            <p className="gcm-stat-label">{stat.label}</p>
                            <p className="gcm-stat-value">{stat.value}</p>
                            {stat.sub && (
                                <p className="gcm-stat-sub" data-tone={stat.sub_tone}>{stat.sub}</p>
                            )}
                        </div>
                    </div>
                );
            })}
        </div>
    );
}
