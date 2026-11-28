import React from 'react';
import { ArrowRight, BadgeCheck, Coins, Globe2, PlugZap, TriangleAlert } from 'lucide-react';

/**
 * Links to the SMS admin pages that sit alongside the package list. Each one
 * points at a page that already exists — nothing here is a placeholder.
 */
const CARDS = [
    {
        key: 'charges',
        icon: Coins,
        title: 'Number Pricing',
        body: 'Set the monthly charge for a rented number, by country and number type.',
        link: 'Manage number pricing',
    },
    {
        key: 'rates',
        icon: Globe2,
        title: 'Destination Rates',
        body: 'Per-country send rates imported from the price list. These set what a message costs a gym.',
        link: 'Review destination rates',
    },
    {
        key: 'provisioning',
        icon: TriangleAlert,
        tone: 'is-amber',
        title: 'Provisioning Issues',
        body: 'Gyms that paid for a number but whose Twilio purchase did not finish.',
        link: 'Review and retry',
    },
    {
        key: 'alphaRegistrations',
        icon: BadgeCheck,
        title: 'Sender IDs',
        body: 'Alpha sender requests waiting on approval, and the countries that accept them.',
        link: 'Review requests',
        secondary: { key: 'alphaCountries', label: 'Country matrix' },
    },
    {
        key: 'smsSettings',
        icon: PlugZap,
        tone: 'is-green',
        title: 'Twilio Connection',
        body: 'API credentials, webhook URLs and the platform sending settings.',
        link: 'Open SMS settings',
    },
];

export default function BottomCards({ routes }) {
    return (
        <div className="spk-bottom">
            {CARDS.map(({ key, icon: Icon, tone = '', title, body, link, secondary }) => (
                <section className="spk-link-card" key={key}>
                    <span className={`spk-link-icon ${tone}`}><Icon size={17} aria-hidden="true" /></span>
                    <h3>{title}</h3>
                    <p>{body}</p>
                    <span className="spk-link-row">
                        <a href={routes[key]}>
                            {link} <ArrowRight size={13} aria-hidden="true" />
                        </a>
                        {secondary ? <a href={routes[secondary.key]}>{secondary.label}</a> : null}
                    </span>
                </section>
            ))}
        </div>
    );
}
