import React from 'react';
import {
    Bell,
    CreditCard,
    Database,
    Globe,
    Home,
    Monitor,
    Settings as SettingsIcon,
    ShieldCheck,
} from 'lucide-react';
import '../../css/settings-tabs.css';

const TAB_ICONS = {
    overview: Home,
    general: SettingsIcon,
    billing: CreditCard,
    notifications: Bell,
    access: ShieldCheck,
    localization: Globe,
    system: Monitor,
    data: Database,
};

/**
 * The settings tab strip. Every settings page renders this from the same
 * server-built tab list, so the row reads identically wherever you land.
 */
export default function SettingsTabs({ tabs = [] }) {
    return (
        <nav className="settings-tabs" aria-label="Settings sections">
            {tabs.map((tab) => {
                const Icon = TAB_ICONS[tab.key] ?? SettingsIcon;

                if (tab.locked) {
                    return (
                        <span key={tab.key} className="settings-tab is-locked" title={tab.lockedNote || undefined}>
                            <Icon size={15} aria-hidden="true" />
                            {tab.label}
                        </span>
                    );
                }

                return (
                    <a
                        key={tab.key}
                        href={tab.href}
                        className={`settings-tab${tab.current ? ' is-current' : ''}`}
                        aria-current={tab.current ? 'page' : undefined}
                    >
                        <Icon size={15} aria-hidden="true" />
                        {tab.label}
                    </a>
                );
            })}
        </nav>
    );
}
