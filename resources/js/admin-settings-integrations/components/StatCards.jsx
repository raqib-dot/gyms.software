import React from 'react';
import { KeyRound, Mail, Plug, Send } from 'lucide-react';
import { IconTile } from './ui';

const ICONS = {
    plug: Plug,
    key: KeyRound,
    mail: Mail,
    send: Send,
};

export default function StatCards({ stats }) {
    if (!Array.isArray(stats) || stats.length === 0) {
        return null;
    }

    return (
        <div className="pi-stats">
            {stats.map((stat) => {
                const Icon = ICONS[stat.icon] ?? Plug;

                return (
                    <div key={stat.key} className="pi-stat">
                        <div className="pi-stat-top">
                            <p className="pi-stat-label">{stat.label}</p>
                            <IconTile tone={stat.tone}>
                                <Icon size={17} aria-hidden="true" />
                            </IconTile>
                        </div>
                        <p className="pi-stat-value">{stat.value}</p>
                        <p className="pi-stat-hint">{stat.hint}</p>
                    </div>
                );
            })}
        </div>
    );
}
