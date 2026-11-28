import React from 'react';
import { Bell, Mail, MessageSquare, Monitor } from 'lucide-react';

/**
 * The four headline counts, all derived from the live entries so they update
 * as toggles change.
 */
export default function StatCards({ entries }) {
    const total = entries.length;
    const active = entries.filter((entry) => entry.enabled).length;
    const email = entries.filter((entry) => entry.channels.email).length;
    const sms = entries.filter((entry) => entry.channels.sms).length;
    const web = entries.filter((entry) => entry.channels.web).length;

    const cards = [
        {
            key: 'total',
            icon: Bell,
            tone: 'violet',
            label: 'Total Notifications',
            value: active,
            note: 'Active notifications configured',
        },
        {
            key: 'email',
            icon: Mail,
            tone: 'green',
            label: 'Email Enabled',
            value: email,
            note: `Out of ${total} notifications`,
        },
        {
            key: 'sms',
            icon: MessageSquare,
            tone: 'amber',
            label: 'SMS Enabled',
            value: sms,
            note: `Out of ${total} notifications`,
        },
        {
            key: 'web',
            icon: Monitor,
            tone: 'blue',
            label: 'Web Enabled',
            value: web,
            note: `Out of ${total} notifications`,
        },
    ];

    return (
        <div className="nf-stats">
            {cards.map(({ key, icon: Icon, tone, label, value, note }) => (
                <section key={key} className="nf-stat-card">
                    <span className={`nf-stat-icon is-${tone}`}>
                        <Icon size={22} aria-hidden="true" />
                    </span>
                    <div>
                        <p className="nf-stat-label">{label}</p>
                        <p className="nf-stat-value">{value}</p>
                        <p className="nf-stat-note">{note}</p>
                    </div>
                </section>
            ))}
        </div>
    );
}
