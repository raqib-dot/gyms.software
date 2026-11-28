import React from 'react';
import { CalendarDays, Clock3, FileText, Headset, Timer } from 'lucide-react';

const ICONS = {
    created: CalendarDays,
    updated: Clock3,
    assignee: Headset,
    response: Timer,
    attachments: FileText,
};

export default function SummaryCards({ summary }) {
    return (
        <div className="sts-summary">
            {summary.map((card) => {
                const Icon = ICONS[card.key] ?? FileText;

                return (
                    <div className="sts-summary-card" key={card.key}>
                        <span className="sts-summary-icon">
                            <Icon size={17} aria-hidden="true" />
                        </span>
                        <div>
                            <p className="sts-summary-label">{card.label}</p>
                            <p className="sts-summary-value">{card.value ?? '—'}</p>
                            {card.sub && <p className="sts-summary-sub">{card.sub}</p>}
                        </div>
                    </div>
                );
            })}
        </div>
    );
}
