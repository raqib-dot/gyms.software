import { t } from '../marketing-i18n/translate';
import React from 'react';
import { Icon } from '../marketing-home/ProductPreviews';
import { Check, Tile, PreviewFrame, Stats, GrowthChart } from '../marketing-gyms/ProductPreviews';

const clients = [
    ['EW', 'Emma Wilson', 'Monthly PT', 'Today, 10:00'],
    ['LC', 'Liam Carter', '8 sessions / month', 'Today, 14:00'],
    ['ST', 'Sophie Turner', 'Monthly PT', 'Tomorrow'],
    ['DK', 'Daniel Kim', 'Monthly PT', 'Tomorrow'],
    ['OB', 'Olivia Brown', 'Single session', 'Fri, 09:00'],
];

export function SessionPhone() {
    return <div className="ig-phone pt-phone" aria-hidden="true">
        <div className="ig-phone-island" />
        <div className="ig-phone-top"><span>9:41</span><span>••• ▰</span></div>
        <span className="ig-phone-brand">{"gym"}<span>{".software"}</span></span>
        <div className="pt-phone-success"><Check large /></div>
        <strong>{t("Session")}<br />{t("confirmed!")}</strong>
        <small>{t("Time to focus on you.")}</small>
        <div className="pt-phone-details">
            <span><Icon name="calendar" />{t("Monday · 10:00–11:00")}</span>
            <span><Icon name="bolt" />{t("Personal training")}</span>
            <span><Icon name="users" />{t("With Alex Carter")}</span>
        </div>
        <span className="ig-phone-action">{t("You’re booked in")}</span>
        <div className="ig-phone-nav"><Icon name="screen" /><Icon name="calendar" /><Icon name="users" /></div>
    </div>;
}

export function TrainerDashboard() {
    const activity = [
        ['EW', 'Emma booked a PT session', '2 min ago'],
        ['LC', 'Liam renewed Monthly PT', '20 min ago'],
        ['ST', 'Sophie checked in', '1 hour ago'],
    ];
    return <figure className="ig-hero-visual pt-dashboard" aria-label={t("Illustrative personal training dashboard and session confirmation")}>
        <PreviewFrame title={t("Dashboard")} subtitle={t("Good morning, Alex. Ready for a great day?")} className="ig-dashboard-preview">
            <Stats items={[
                ['Active clients', '124', 'Your studio community'],
                ['Sessions today', '18', 'Across your trainers'],
                ['Monthly revenue', '£8,420', 'Memberships & sessions'],
                ['Bookings this week', '36', 'Your upcoming sessions'],
            ]} />
            <GrowthChart title={t("Revenue")} />
            <div className="ig-activity"><strong>{t("Recent activity")}</strong>{activity.map(([initials, label, time]) => <div key={initials}><span className="ig-member-avatar">{t(initials)}</span><span>{t(label)}</span><small>{t(time)}</small></div>)}</div>
        </PreviewFrame>
        <SessionPhone />
        <figcaption>{t("Illustrative product preview · sample data")}</figcaption>
    </figure>;
}

export function ClientsPreview() {
    return <figure className="ig-members-visual pt-clients">
        <PreviewFrame title={t("Clients")} subtitle={t("The details that make coaching personal.")}>
            <div className="pt-client-summary"><span>{t("All clients ")}<strong>124</strong></span><span>{t("Today’s sessions ")}<strong>18</strong></span></div>
            <table className="pt-client-table">
                <caption className="sr-only">{t("Example clients showing memberships, next sessions and membership status")}</caption>
                <thead><tr><th scope="col">{t("Name")}</th><th scope="col">{t("Membership")}</th><th scope="col">{t("Next session")}</th><th scope="col">{t("Status")}</th></tr></thead>
                <tbody>{clients.map(([initials, name, plan, next]) => <tr key={initials}>
                    <th scope="row"><span className="pt-client-name"><span className="ig-member-avatar" aria-hidden="true">{t(initials)}</span><span>{t(name)}</span></span></th><td>{t(plan)}</td><td>{t(next)}</td><td><span className="ig-member-status">{t("Active")}</span></td>
                </tr>)}</tbody>
            </table>
            <div className="pt-client-note"><Check /><span>{t("A clearer picture of every client.")}</span></div>
        </PreviewFrame>
        <figcaption>{t("Illustrative client overview · sample data")}</figcaption>
    </figure>;
}

export function SessionPreview({ image }) {
    return <figure className="ig-photo pt-session-photo">
        <img src={image} alt={t("A trainer and client reviewing a workout plan together in the gym")} width="1400" height="788" loading="lazy" decoding="async" />
        <div className="ig-checkin-card pt-booking-card"><Check large /><strong>{t("You’re booked in!")}</strong><span>{t("Personal training with Alex")}</span><span>{t("Monday · 10:00")}</span><small>{t("Example booking confirmation")}</small></div>
    </figure>;
}

export function ClientExperiencePreview({ image }) {
    const messages = [
        ['calendar', 'Session reminder', 'Your PT session is tomorrow at 10:00.'],
        ['card', 'Make time for training', 'Explore the membership options for your next step.'],
        ['bolt', 'Keep showing up', 'Ready for your next session? We’re here for you.'],
    ];
    return <figure className="ig-photo ig-engagement-photo pt-experience-photo">
        <img src={image} alt={t("A client smiling at her phone beside gym equipment")} width="1400" height="933" loading="lazy" decoding="async" />
        <div className="ig-notifications">{messages.map(([icon, title, body]) => <div className="ig-notification" key={title}><Tile name={icon} /><div><strong>{t(title)}</strong><span>{t(body)}</span></div></div>)}<span className="ig-photo-caption">{t("Example client communications")}</span></div>
    </figure>;
}

export function PackagesPreview() {
    const packages = [
        { title: 'Monthly PT', type: 'Build your routine', price: '£220', period: 'per month', items: ['4 sessions a month', 'One-to-one coaching', 'Regular monthly billing'] },
        { title: 'More time to train', type: 'Make room for more', price: '£400', period: 'per month', items: ['8 sessions a month', 'One-to-one coaching', 'Regular monthly billing'] },
        { title: 'Single session', type: 'Start with one visit', price: '£60', period: 'per session', items: ['One training session', 'One-to-one coaching', 'Pay for each visit'] },
    ];
    return <figure className="pt-packages" aria-label={t("Illustrative personal training membership and session prices")}>
        <div className="pt-packages-heading"><strong>{t("Your training options")}</strong><span>{t("Example studio pricing")}</span></div>
        <div className="pt-package-grid">{packages.map((plan, index) => <div className={`pt-package${index === 1 ? ' pt-package-featured' : ''}`} key={plan.title}>
            <span className="pt-package-icon"><Icon name={index === 2 ? 'bolt' : 'calendar'} /></span>
            <strong className="pt-package-title">{t(plan.title)}</strong><span className="pt-package-type">{t(plan.type)}</span>
            <div className="pt-package-price">{t(plan.price)}<small>{t(plan.period)}</small></div>
            <ul>{plan.items.map(item => <li key={item}><Check />{t(item)}</li>)}</ul>
        </div>)}</div>
        <figcaption>{t("Illustrative prices. Set your own rates and session allowances.")}</figcaption>
    </figure>;
}
