import React from 'react';
import {
    Blocks,
    CreditCard,
    Globe2,
    Mail,
    MessageSquare,
    Settings,
    Shield,
    SlidersHorizontal,
    Wrench,
} from 'lucide-react';

const TABS = {
    general: { label: 'General', icon: Settings },
    security: { label: 'Security', icon: Shield },
    localization: { label: 'Localization', icon: Globe2 },
    email: { label: 'Email', icon: Mail },
    sms: { label: 'SMS', icon: MessageSquare },
    billing: { label: 'Billing', icon: CreditCard },
    integrations: { label: 'Integrations', icon: Blocks },
    maintenance: { label: 'Maintenance', icon: Wrench },
    advanced: { label: 'Advanced', icon: SlidersHorizontal },
};

export default function SettingsTabs({ activeTab, routes }) {
    const hrefFor = (key) => {
        if (key === 'general') {
            return routes.settingsIndex;
        }

        return `${routes.settingsIndex}?tab=${key}`;
    };

    return (
        <nav className="sys-tabs" aria-label="Settings sections">
            <ul>
                {Object.entries(TABS).map(([key, { label, icon: Icon }]) => (
                    <li key={key}>
                        <a
                            href={hrefFor(key)}
                            className={key === activeTab ? 'is-active' : ''}
                            aria-current={key === activeTab ? 'page' : undefined}
                        >
                            <Icon size={14} aria-hidden="true" />
                            {label}
                        </a>
                    </li>
                ))}
            </ul>
        </nav>
    );
}
