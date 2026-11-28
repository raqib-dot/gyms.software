import React from 'react';
import { AlertTriangle, CheckCircle2, Mail, Plug } from 'lucide-react';
import { IconTile } from './ui';

const ICONS = {
    check: CheckCircle2,
    plug: Plug,
    alert: AlertTriangle,
    mail: Mail,
};

export default function StatCards({ stats }) {
    if (!Array.isArray(stats) || stats.length === 0) {
        return null;
    }

    return (
        <div className="si-stats">
            {stats.map((stat) => {
                const Icon = ICONS[stat.icon] ?? Plug;

                return (
                    <div key={stat.key} className="si-stat">
                        <div className="si-stat-top">
                            <p className="si-stat-label">{stat.label}</p>
                            <IconTile tone={stat.tone}>
                                <Icon size={17} aria-hidden="true" />
                            </IconTile>
                        </div>
                        <p className="si-stat-value">{stat.value}</p>
                        <p className="si-stat-hint">{stat.hint}</p>
                    </div>
                );
            })}
        </div>
    );
}
