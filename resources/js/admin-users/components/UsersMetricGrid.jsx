import React from 'react';
import { Crown, Trash2, UserCheck, Users } from 'lucide-react';

const cards = [
    { id: 'total_users', label: 'Total Users', helper: 'All platform accounts', icon: Users, tone: 'blue' },
    { id: 'active_users', label: 'Active Users', helper: 'Active non-deleted users', icon: UserCheck, tone: 'green' },
    { id: 'gym_owners', label: 'Gym Owners', helper: 'Owner-level accounts', icon: Crown, tone: 'purple' },
    { id: 'soft_deleted_users', label: 'Soft-Deleted Users', helper: 'Restorable deleted users', icon: Trash2, tone: 'red' },
];

export default function UsersMetricGrid({ metrics, loading = false }) {
    return (
        <section className="aus-metrics" aria-label="User metrics">
            {cards.map((card) => {
                const Icon = card.icon;

                return (
                    <article className={`aus-metric tone-${card.tone}`} key={card.id}>
                        <div className="aus-metric-main">
                            <span className="aus-metric-icon">
                                <Icon size={23} aria-hidden="true" />
                            </span>
                            <div>
                                <p>{card.label}</p>
                                {loading ? <span className="aus-skeleton is-value" /> : <strong>{Number(metrics?.[card.id] || 0).toLocaleString()}</strong>}
                            </div>
                        </div>
                        <div className="aus-metric-foot">
                            <span>{card.helper}</span>
                        </div>
                    </article>
                );
            })}
        </section>
    );
}
