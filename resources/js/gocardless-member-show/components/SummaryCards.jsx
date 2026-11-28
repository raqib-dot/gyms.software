import React from 'react';
import {
    Banknote,
    CalendarDays,
    FileText,
    HeartPulse,
    Repeat,
    ShieldCheck,
} from 'lucide-react';

const ICONS = {
    plan: FileText,
    shield: ShieldCheck,
    repeat: Repeat,
    calendar: CalendarDays,
    amount: Banknote,
    health: HeartPulse,
};

export default function SummaryCards({ cards }) {
    return (
        <div className="gcs-cards">
            {cards.map((card) => {
                const Icon = ICONS[card.icon] ?? FileText;

                return (
                    <div className="gcs-card" key={card.key}>
                        <div className="gcs-card-top">
                            <span className="gcm-stat-icon" data-tone={card.tone}>
                                <Icon size={18} aria-hidden="true" />
                            </span>
                            <p className="gcs-card-label">{card.label}</p>
                        </div>
                        <p className="gcs-card-value">
                            {card.value}
                            {card.badge && (
                                <span className="gcm-chip" data-tone={card.badge.tone}>{card.badge.label}</span>
                            )}
                        </p>
                        {card.sub && (
                            <p className="gcm-stat-sub" data-tone={card.sub_tone}>{card.sub}</p>
                        )}
                        {card.link && (
                            <a className="gcs-card-link" href={card.link.href}>{card.link.label}</a>
                        )}
                    </div>
                );
            })}
        </div>
    );
}
