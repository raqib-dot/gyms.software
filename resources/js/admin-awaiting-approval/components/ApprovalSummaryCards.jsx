import React from 'react';
import { Check, ClipboardList, Clock3, Info, Users } from 'lucide-react';

const cards = [
    {
        id: 'total_pending',
        label: 'Total Pending',
        helper: 'Signups awaiting review',
        tone: 'blue',
        icon: Users,
    },
    {
        id: 'manual_review',
        label: 'Manual Review',
        helper: 'Require manual approval',
        tone: 'orange',
        icon: ClipboardList,
    },
    {
        id: 'ready_to_approve',
        label: 'Ready to Approve',
        helper: 'Auto-ready for approval',
        tone: 'green',
        icon: Check,
    },
    {
        id: 'avg_wait_time',
        label: 'Avg Wait Time',
        helper: 'Average pending time',
        tone: 'purple',
        icon: Clock3,
    },
];

export default function ApprovalSummaryCards({ summary, loading = false }) {
    return (
        <section className="aap-metrics-grid" aria-label="Approval metrics">
            {cards.map((card) => {
                const Icon = card.icon;
                return (
                    <article className={`aap-metric-card tone-${card.tone}`} key={card.id} aria-busy={loading ? 'true' : 'false'}>
                        <span className="aap-metric-icon">
                            <Icon size={28} strokeWidth={2.35} aria-hidden="true" />
                        </span>
                        <div>
                            <p>{card.label}</p>
                            {loading ? <span className="aap-skeleton aap-skeleton-value" /> : <strong>{summary?.[card.id] ?? 0}</strong>}
                            <small className="aap-metric-helper">
                                <span>{card.helper}</span>
                                {card.id === 'avg_wait_time' ? <Info size={14} aria-hidden="true" /> : null}
                            </small>
                        </div>
                    </article>
                );
            })}
        </section>
    );
}
