import React from 'react';
import { ArrowRight } from 'lucide-react';
import { SectionCard } from './ui.jsx';

export function PlaceholderTab({ title, text, links }) {
    return (
        <SectionCard labelId="sys-placeholder-tab-title" title={title}>
            <p className="sys-placeholder-text">{text}</p>
            <div className="sys-placeholder-links">
                {links.map((link) => (
                    <a key={link.href + link.label} className="sys-button" href={link.href}>
                        {link.label}
                        <ArrowRight size={14} aria-hidden="true" />
                    </a>
                ))}
            </div>
        </SectionCard>
    );
}

export const placeholderTabContent = (tab, routes) => {
    const general = { label: 'Open General settings', href: routes.settingsIndex };
    const integrations = { label: 'Open Platform Integrations', href: routes.integrations };

    switch (tab) {
        case 'security':
            return {
                title: 'Security',
                text: 'Sign-in protection (Cloudflare Turnstile) is managed on the Platform Integrations page. Login attempts and IP blocking have their own page.',
                links: [integrations, { label: 'Open Login Attempts', href: routes.loginAttempts }],
            };
        case 'localization':
            return {
                title: 'Localization',
                text: 'Visitor locale detection and the country-to-locale map are on the General tab.',
                links: [general],
            };
        case 'email':
            return {
                title: 'Email',
                text: 'Outbound and inbound mail settings are on the Platform Integrations page.',
                links: [integrations],
            };
        case 'sms':
            return {
                title: 'SMS',
                text: 'Twilio SMS settings are on the Platform Integrations page.',
                links: [integrations],
            };
        case 'billing':
            return {
                title: 'Billing',
                text: 'Stripe recurring billing settings are on the Platform Integrations page. Payments and payouts have their own pages under Billing.',
                links: [integrations, { label: 'Open Billing', href: routes.billing }],
            };
        case 'advanced':
        default:
            return {
                title: 'Advanced',
                text: 'Database cleanup for soft-deleted rows is in the Danger Zone at the bottom of the General tab.',
                links: [general],
            };
    }
};
