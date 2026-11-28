import React from 'react';
import { ArrowRight, BarChart3, Megaphone, Plus, Settings, Users } from 'lucide-react';
import { Skeleton } from './Panel';

const icons = {
    plus: Plus,
    chart: BarChart3,
    users: Users,
    settings: Settings,
    megaphone: Megaphone,
};

export default function QuickActionsPanel({ actions = [], permissions = {}, loading }) {
    const visibleActions = actions.filter((action) => !action.permission || permissions[action.permission] !== false);

    return (
        <section className="ad-quick-panel" id="quick-actions">
            <h2>Quick Actions</h2>
            {loading && visibleActions.length === 0 ? (
                <Skeleton rows={2} />
            ) : (
                <div className="ad-quick-grid">
                    {visibleActions.map((action) => {
                        const Icon = icons[action.icon] ?? Plus;

                        return (
                            <a
                                href={action.route}
                                className="ad-quick-action"
                                key={action.label}
                                aria-label={`${action.label}: ${action.description}`}
                            >
                                <span><Icon size={24} aria-hidden="true" /></span>
                                <div>
                                    <strong>{action.label}</strong>
                                    <small>{action.description}</small>
                                </div>
                                <ArrowRight className="ad-quick-arrow" size={17} aria-hidden="true" />
                            </a>
                        );
                    })}
                </div>
            )}
        </section>
    );
}
