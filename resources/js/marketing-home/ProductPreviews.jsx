import React from 'react';
import { t } from '../marketing-i18n/translate';

const iconPaths = {
    chart: <><path d="M4 3v17h17M7 14l4-5 4 3 5-7" /></>,
    users: <><circle cx="9" cy="7" r="3" /><path d="M3 20v-3a6 6 0 0 1 12 0v3M16 4a3 3 0 0 1 0 6m2 3a5 5 0 0 1 3 5v2" /></>,
    calendar: <><rect x="3" y="5" width="18" height="16" rx="3" /><path d="M7 3v4m10-4v4M3 10h18m-13 5h3v3H8z" /></>,
    shield: <><path d="M12 3 4 6v6c0 5 8 9 8 9s8-4 8-9V6z" /><path d="m8 12 3 3 5-6" /></>,
    card: <><rect x="3" y="5" width="18" height="14" rx="3" /><path d="M3 10h18M7 15h4" /></>,
    send: <><path d="m21 3-7 18-4-7-7-4L21 3ZM10 14 21 3" /></>,
    diamond: <><path d="m3 9 4-5h10l4 5-9 12L3 9Zm0 0h18M8 4l4 17 4-17" /></>,
    bars: <><path d="M5 14v6h3v-6H5Zm6-6v12h3V8h-3Zm6-5v17h3V3h-3Z" /></>,
    target: <><circle cx="12" cy="12" r="9" /><circle cx="12" cy="12" r="5" /><circle cx="12" cy="12" r="1" /></>,
    qr: <><path d="M3 3h6v6H3zm12 0h6v6h-6zM3 15h6v6H3zm12 0h2v2h-2zm4 0h2v6h-4v-2h-2v2M5 5h2v2H5zm12 0h2v2h-2zM5 17h2v2H5z" /></>,
    finger: <><path d="M2 12a10 10 0 0 1 18-6" /><path d="M21.8 16c.2-2 .13-5.35 0-6" /><path d="M9 6.8a6 6 0 0 1 9 5.2v2" /><path d="M5 19.5C5.5 18 6 15 6 12a6 6 0 0 1 .34-2" /><path d="M12 10a2 2 0 0 0-2 2c0 1.02-.1 2.51-.26 4" /><path d="M14 13.12c0 2.38 0 6.38-1 8.88" /><path d="M17.29 21.02c.12-.6.43-2.3.5-3.02" /><path d="M8.65 22c.21-.66.45-1.32.57-2" /><path d="M2 16h.01" /></>,
    radio: <><path d="M5 5a13 13 0 0 0 0 14m14-14a13 13 0 0 1 0 14M8 8a7 7 0 0 0 0 8m8-8a7 7 0 0 1 0 8M11 4h2v16h-2z" /></>,
    screen: <><rect x="3" y="4" width="18" height="13" rx="2" /><path d="M8 21h8m-4-4v4" /></>,
    box: <><path d="m12 3 9 5v9l-9 5-9-5V8l9-5Zm-9 5 9 5 9-5M12 13v9M7 6l10 5v6" /></>,
    headset: <><path d="M4 14v-3a8 8 0 0 1 16 0v3M5 12H3v6h4v-6H5Zm14 0h2v6h-4v-6h2Zm0 6c0 3-3 3-7 3" /></>,
    bolt: <path d="m13 2-9 12h7l-1 8 10-13h-8l1-7Z" />,
    arrow: <path d="M4 12h16m-6-6 6 6-6 6" />,
    refresh: <><path d="M20 7v5h-5M4 17v-5h5" /><path d="M6.1 6.1A8 8 0 0 1 20 12M4 12a8 8 0 0 0 13.9 5.9" /></>,
    tag: <><path d="M3 3h8l10 10-8 8L3 11V3Z" /><circle cx="7.5" cy="7.5" r="1" /></>,
    settings: <><path d="m9 3-1 3-3 1-2 3 2 2-1 3 3 2 2-1 3 2 3-2 2 1 3-2-1-3 2-2-2-3-3-1-1-3H9Z" /><circle cx="12" cy="11" r="3" /></>,
    bell: <><path d="M5 9a7 7 0 0 1 14 0c0 8 3 8 3 9H2c0-1 3-1 3-9M9 21h6" /></>,
    trophy: <><path d="M7 3h10v7a5 5 0 0 1-10 0V3ZM7 5H3v3a4 4 0 0 0 4 4m10-7h4v3a4 4 0 0 1-4 4M12 15v6m-4 0h8" /></>,
    heart: <path d="M20.8 4.6a5.5 5.5 0 0 0-7.8 0L12 5.7l-1.1-1.1a5.5 5.5 0 0 0-7.8 7.8L12 21l8.8-8.6a5.5 5.5 0 0 0 0-7.8Z" />,
    clock: <><circle cx="12" cy="12" r="9" /><path d="M12 6v6l4 2" /></>,
    close: <path d="M6 6l12 12M18 6 6 18" />,
    pin: <><circle cx="12" cy="10" r="3" /><path d="M19 10c0 6-7 12-7 12S5 16 5 10a7 7 0 0 1 14 0Z" /></>,
    globe: <><circle cx="12" cy="12" r="9" /><path d="M3.5 9h17m-17 6h17M12 3c-2.5 2.4-3.8 5.4-3.8 9S9.5 18.6 12 21c2.5-2.4 3.8-5.4 3.8-9S14.5 5.4 12 3Z" /></>,
};

export function Icon({ name, className = '' }) {
    return <svg className={`hp-icon ${className}`} width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">{iconPaths[name] ?? iconPaths.chart}</svg>;
}

export function IconTile({ name, small = false }) {
    return <span className={`hp-icon-tile${small ? ' hp-icon-tile-small' : ''}`}><Icon name={name === 'Hyrox' ? name : t(name)} /></span>;
}

export function Sparkline({ wide = false }) {
    return <svg className={`hp-sparkline${wide ? ' hp-sparkline-wide' : ''}`} viewBox="0 0 280 100" role="img" aria-label={t("Illustrative revenue growth chart")}>
        <path d="M0 94 25 78 45 81 65 64 88 68 108 46 132 53 153 31 174 35 196 14 218 23 240 5 262 14 280 2V100H0Z" fill="currentColor" opacity=".09" />
        <path d="M0 94 25 78 45 81 65 64 88 68 108 46 132 53 153 31 174 35 196 14 218 23 240 5 262 14 280 2" fill="none" stroke="currentColor" strokeWidth="3" strokeLinejoin="round" />
    </svg>;
}

function StatTiles({ items }) {
    return <div className="hp-stat-tiles">{items.map(([label, value, change]) => <div key={label}><span>{t(label)}</span><strong>{value}</strong>{change ? <small className="hp-positive">↑ {change}</small> : null}</div>)}</div>;
}

export function OwnerPreview() {
    return <div className="hp-preview hp-owner-preview">
        <div className="hp-revenue"><span className="hp-preview-label">{t('Monthly Recurring Revenue')}</span><span className="hp-ellipsis">···</span><strong>£68,420</strong><small className="hp-positive">{t('↑ :percent% vs last month', { percent: '11.8' })}</small><Sparkline /></div>
        <StatTiles items={[["New Leads", '42', '12%'], ['Trials Booked', '28', '8%'], ['Members Joined', '31', '10%'], ['Active Members', '412', '6%']]} />
    </div>;
}

function PreviewRows({ rows }) {
    return <div className="hp-preview hp-preview-rows">{rows.map(([icon, label, value, status]) => <div className="hp-preview-row" key={label}>
        <IconTile name={icon} small /><span className="hp-row-label">{t(label)}</span>{value ? <strong>{value}</strong> : null}<span className={`hp-status ${status === 'Active' || status === 'Live' ? 'hp-status-green' : ''}`}>{t(status)}</span>
    </div>)}</div>;
}

export function MembersPreview() {
    return <PreviewRows rows={[["users", 'New Members', '42', 'View'], ['send', 'Renewals Due', '18', 'View'], ['target', 'Enquiries', '27', 'View'], ['users', 'Total Members', '412', 'View']]} />;
}

export function AccessPreview() {
    return <><PreviewRows rows={[["qr", 'PIN / Passcode', null, 'Active'], ['qr', 'QR Code Check-in', null, 'Active'], ['finger', 'Fingerprint', null, 'Active'], ['radio', 'RFID / NFC', null, 'Active']]} /><div className="hp-access-summary"><span>{t(':count Check-ins today', { count: 70 })}</span><span className="hp-positive">{t('All systems operational')}</span></div></>;
}

export function BillingPreview() {
    return <div className="hp-preview"><div className="hp-billing"><div><span className="hp-preview-label">{t("Failed Payment Recovery")}</span><strong>£2,351</strong><small>{t(':count retries scheduled', { count: 3 })}</small></div><div className="hp-recovery-ring"><div><strong>92%</strong><span>{t("Recovery Rate")}</span></div></div></div><StatTiles items={[["Active Subscriptions", '389'], ['This Month', '£67,842'], ['Outstanding', '£1,245']]} /></div>;
}

export function ClassesPreview() {
    return <div className="hp-preview hp-class-preview"><div className="hp-preview-title"><span>{t("Today’s Schedule")}</span><span>{t("View all")}</span></div>{[['7.00 AM', 'Hyrox', '14 / 18'], ['9.00 AM', 'Strength', '18 / 20'], ['6.00 PM', 'Boxing', '9 / 12']].map(([time, name, booked]) => <div className="hp-class-row" key={time}><span className="hp-class-time">{t(time)}</span><span className="hp-class-name">{name === 'Hyrox' ? name : t(name)}</span><span className="hp-class-booking"><strong>{booked}</strong><small>{t("Booked")}</small></span><span className="hp-status">{t("Open")}</span></div>)}</div>;
}

export function MarketingPreview() {
    return <PreviewRows rows={[["users", 'At-risk members', '14', 'View'], ['send', 'Campaigns active', '3', 'Live'], ['target', 'Win-back queue', '8', 'View']]} />;
}

export function DashboardPreview({ imageUrl }) {
    return <div className="hp-devices" aria-label={t("Gyms Software dashboard and member app previews")}>
        <div className="hp-dashboard-device">
            <a className="hp-dashboard-zoom" href={imageUrl} target="_blank" rel="noopener noreferrer" aria-label={t("View full-size dashboard image in a new tab")}>
            <img
                src={imageUrl}
                alt={t("Iron Paradise gym owner dashboard showing members, payments, check-ins, classes, and revenue")}
                width="1407"
                height="1118"
                loading="eager"
                fetchPriority="high"
                decoding="async"
            />
                <span className="hp-dashboard-zoom-label"><Icon name="screen" />{t("View full-size dashboard")}</span>
            </a>
        </div>
        <div className="hp-phone-device"><div className="hp-phone-top"><span className="hp-mini-logo">gym</span><span className="hp-avatar">JD</span></div><strong>{t("Members")}<span>⌄</span></strong><small>{t("Member overview")}</small><div className="hp-phone-stat"><span>{t("Total members")}</span><strong>1,246</strong><small className="hp-positive">↑ 8.4%</small></div><div className="hp-phone-check"><Icon name="qr" />{t("Check-in")}</div>{[['users', 'Members'], ['calendar', 'Classes'], ['bars', 'Payments'], ['box', 'Programmes']].map(([icon, name]) => <div className="hp-phone-nav" key={name}><Icon name={icon} /><span>{t(name)}</span><span>›</span></div>)}</div>
        <div className="hp-handwritten" aria-hidden="true"><span className="hp-handwritten-label">{t('#1 Software for Gyms & Fitness Studios')}</span><svg viewBox="0 0 72 65"><path d="M55 4C68 35 28 20 21 54m-7-12 7 14 14-8" /></svg></div>
    </div>;
}
