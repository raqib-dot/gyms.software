import { t } from '../marketing-i18n/translate';
import React from 'react';
import { Icon } from '../marketing-home/ProductPreviews';

export function Check({ large = false }) {
    return <span className={`ig-check${large ? ' ig-check-large' : ''}`} aria-hidden="true"><svg width="14" height="14" viewBox="0 0 20 20" fill="none"><path d="m5 10 3.5 3.5L15 6.5" stroke="currentColor" strokeWidth="2.4" strokeLinecap="round" strokeLinejoin="round" /></svg></span>;
}

export function Tile({ name }) {
    return <span className="ig-icon-tile"><Icon name={name} /></span>;
}

function Sidebar() {
    return <div className="ig-preview-sidebar" aria-hidden="true"><span className="ig-preview-brand">{t("g")}</span>{['screen', 'users', 'calendar', 'card', 'bars', 'shield'].map(name => <Icon key={name} name={name} />)}</div>;
}

export function PreviewFrame({ title, subtitle, children, className = '' }) {
    return <div className={`ig-preview ${className}`}>
        <div className="ig-window-bar" aria-hidden="true"><span /><span /><span /><i /></div>
        <div className="ig-preview-layout"><Sidebar /><div className="ig-preview-content"><div className="ig-preview-header"><div><strong>{t(title)}</strong><small>{t(subtitle)}</small></div><span className="ig-preview-avatar">{t("AH")}</span></div>{t(children)}</div></div>
    </div>;
}

export function Stats({ items }) {
    return <div className="ig-preview-stats">{items.map(([label, value, detail]) => <div key={label}><span>{t(label)}</span><strong>{t(value)}</strong><small>{t(detail)}</small></div>)}</div>;
}

export function GrowthChart({ title = 'Member growth' }) {
    return <div className="ig-chart"><div><strong>{t(title)}</strong><small>{t("Last 30 days")}</small></div><svg viewBox="0 0 420 140" aria-hidden="true">
        <defs><linearGradient id="ig-chart-fill" x1="0" y1="0" x2="0" y2="1"><stop stopColor="#1684ff" stopOpacity=".23" /><stop offset="1" stopColor="#1684ff" stopOpacity="0" /></linearGradient></defs>
        {[25, 65, 105].map(y => <path key={y} d={`M0 ${y}H420`} stroke="#e8eef5" strokeDasharray="4 4" />)}
        <path d="M0 115 30 105 60 89 90 94 120 79 150 85 180 63 210 70 240 52 270 59 300 36 330 41 360 21 390 24 420 8V140H0Z" fill="url(#ig-chart-fill)" />
        <path d="M0 115 30 105 60 89 90 94 120 79 150 85 180 63 210 70 240 52 270 59 300 36 330 41 360 21 390 24 420 8" fill="none" stroke="#1684ff" strokeWidth="3" strokeLinecap="round" strokeLinejoin="round" />
    </svg><div className="ig-chart-axis"><span>{t("1 May")}</span><span>{t("15 May")}</span><span>{t("30 May")}</span></div></div>;
}

export function PhonePreview({ memberPass }) {
    return <div className="ig-phone" aria-hidden="true"><div className="ig-phone-island" /><div className="ig-phone-top"><span>9:41</span><span>••• ▰</span></div><span className="ig-phone-brand">{"gym"}<span>{".software"}</span></span><strong>{t("Welcome back,")}<br />{t("Sarah ")}<span className="ig-wave">✦</span></strong><small>{t("Ready for a great session?")}</small><div className="ig-phone-qr"><img src={memberPass} alt="" width="100" height="100" /></div><span className="ig-phone-id">{t("Your member pass")}</span><span className="ig-phone-action">{t("Scan to check in")}</span><div className="ig-phone-nav"><Icon name="screen" /><Icon name="calendar" /><Icon name="users" /></div></div>;
}

export function DashboardPreview({ memberPass }) {
    return <figure className="ig-hero-visual" aria-label={t("Illustrative gym dashboard and member pass")}>
        <PreviewFrame title={t("Dashboard")} subtitle={t("Good morning, Alex!")} className="ig-dashboard-preview">
            <Stats items={[["Active members", '284', '↑ 12 this month'], ['Check-ins today', '87', 'Across your gym'], ['Monthly revenue', '£12,430', '↑ 8% this month']]} />
            <GrowthChart />
            <div className="ig-activity"><strong>{t("Recent activity")}</strong>{[['SK', 'Sarah checked in', 'Just now'], ['JC', 'James booked Strength', '4 min ago'], ['PS', 'Priya joined Monthly', '12 min ago']].map(([initials, label, time]) => <div key={initials}><span className="ig-member-avatar">{t(initials)}</span><span>{t(label)}</span><small>{t(time)}</small></div>)}</div>
        </PreviewFrame><PhonePreview memberPass={memberPass} /><figcaption>{t("Illustrative product preview · sample data")}</figcaption>
    </figure>;
}

export function MembersPreview() {
    return <figure className="ig-members-visual"><PreviewFrame title={t("Members")} subtitle={t("A little detail. A better connection.")}>
        <Stats items={[["Total members", '284', 'In one place'], ['New this month', '24', 'Growing together'], ['Checked in today', '87', 'Keep in touch']]} />
        <div className="ig-member-table"><div className="ig-member-table-head"><span>{t("Name")}</span><span>{t("Membership")}</span><span>{t("Status")}</span></div>{[['SK', 'Sarah Mitchell', 'Unlimited'], ['JC', 'James Carter', '12 months'], ['PS', 'Priya Sharma', 'Monthly'], ['ML', 'Michael Lee', '12 months'], ['EW', 'Emma Wilson', 'Monthly']].map(([initials, name, plan]) => <div className="ig-member-table-row" key={initials}><span><span className="ig-member-avatar">{t(initials)}</span>{t(name)}</span><span>{t(plan)}</span><span className="ig-member-status">{t("Active")}</span></div>)}</div>
    </PreviewFrame><figcaption>{t("Illustrative member overview · sample data")}</figcaption></figure>;
}

export function CheckinPreview({ image }) {
    return <figure className="ig-photo ig-checkin-photo"><img src={image} alt={t("A member arriving at the gym reception desk with her training bag")} width="1400" height="933" loading="lazy" decoding="async" /><div className="ig-checkin-card"><Check large /><strong>{t("Check-in successful")}</strong><span>{t("Welcome back, Sarah.")}</span><small>{t("Example check-in")}</small></div></figure>;
}

export function EngagementPreview({ image }) {
    return <figure className="ig-photo ig-engagement-photo"><img src={image} alt={t("A gym member checking her phone while holding a water bottle")} width="1400" height="933" loading="lazy" decoding="async" /><div className="ig-notifications">{[['calendar', 'Class reminder', 'Your Strength class starts in 1 hour.'], ['users', 'A place just opened up', 'You’re booked in for tomorrow’s class.'], ['bolt', 'Good to see you again', 'Make time for your next session.']].map(([icon, title, body]) => <div className="ig-notification" key={title}><Tile name={icon} /><div><strong>{t(title)}</strong><span>{t(body)}</span></div></div>)}<span className="ig-photo-caption">{t("Example member messages")}</span></div></figure>;
}

export function PaymentPreview({ image }) {
    return <figure className="ig-photo ig-payment-photo"><img src={image} alt={t("Rows of dumbbells beside a bright gym window")} width="1400" height="933" loading="lazy" decoding="async" /><div className="ig-payment-card"><Check large /><strong>{t("Payment received")}</strong><div className="ig-payment-amount">£49.00<span>{t("Monthly membership")}</span></div><dl><div><dt>{t("Payment method")}</dt><dd>{t("Card •••• 4242")}</dd></div><div><dt>{t("Membership")}</dt><dd className="ig-paid">{t("Active")}</dd></div></dl><small>{t("Example member payment")}</small></div></figure>;
}
