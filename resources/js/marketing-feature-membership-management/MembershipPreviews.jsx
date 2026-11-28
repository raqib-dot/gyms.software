import { t } from '../marketing-i18n/translate';
import React, { useState } from 'react';
import { Icon as SharedIcon } from '../marketing-home/ProductPreviews';

const extraIcons = {
    layers: <><path d="m12 3 10 5-10 5L2 8l10-5ZM2 12l10 5 10-5M2 16l10 5 10-5" /></>,
    snowflake: <><path d="M12 2v20M3.3 7l17.4 10M3.3 17 20.7 7M9 4l3 3 3-3M9 20l3-3 3 3M3.5 10l4-1-1-4m11 14-1-4 4-1M3.5 14l4 1-1 4m11-14-1 4 4 1" /></>,
    ticket: <><path d="M3 5h18v5a2 2 0 0 0 0 4v5H3v-5a2 2 0 0 0 0-4V5ZM15 5v3m0 3v2m0 3v3" /></>,
    scan: <><path d="M8 3H3v5m13-5h5v5M3 16v5h5m13-5v5h-5M3 12h18" /><circle cx="12" cy="8" r="2" /><path d="M8 18v-2a4 4 0 0 1 8 0v2" /></>,
    mail: <><rect x="3" y="5" width="18" height="14" rx="2" /><path d="m3 6 9 7 9-7" /></>,
    alert: <><path d="m12 3 10 18H2L12 3ZM12 9v5m0 3v.1" /></>,
    star: <path d="m12 3 2.8 5.7 6.2.9-4.5 4.4 1.1 6.2-5.6-3-5.6 3 1.1-6.2L3 9.6l6.2-.9L12 3Z" />,
    search: <><circle cx="10" cy="10" r="6" /><path d="m15 15 6 6" /></>,
    grid: <><rect x="3" y="3" width="7" height="7" rx="1.5" /><rect x="14" y="3" width="7" height="7" rx="1.5" /><rect x="3" y="14" width="7" height="7" rx="1.5" /><rect x="14" y="14" width="7" height="7" rx="1.5" /></>,
};

export function Icon({ name, className = '' }) {
    return extraIcons[name]
        ? <svg className={className} width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">{t(extraIcons[name])}</svg>
        : <SharedIcon name={name} className={className} />;
}

export function Check({ solid = false }) {
    return <span className={`mm-check${solid ? ' mm-check-solid' : ''}`} aria-hidden="true"><svg viewBox="0 0 16 16" fill="none"><path d="m4 8 2.6 2.7L12 5.5" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" /></svg></span>;
}

export function Tile({ name }) {
    return <span className="mm-icon-tile"><Icon name={name} /></span>;
}

export function Checklist({ items }) {
    return <ul className="mm-checklist">{items.map(item => <li key={item}><Check /><span>{t(item)}</span></li>)}</ul>;
}

function Sidebar() {
    return <div className="mm-preview-sidebar" aria-hidden="true">{['grid', 'users', 'search', 'settings', 'shield', 'layers'].map((icon, index) => <span className={index === 0 ? 'is-active' : ''} key={icon}><Icon name={icon} /></span>)}</div>;
}

function RevenueChart({ period }) {
    const points = period === '30' ? '8,93 63,76 118,77 173,45 228,56 286,33 309,29' : '8,104 63,91 118,70 173,76 228,49 286,21 309,12';
    return <svg className="mm-revenue-chart" viewBox="0 0 320 135" role="img" aria-label={t("Example membership revenue increasing over six months")}>
        <defs><linearGradient id="mm-revenue-fill" x1="0" y1="0" x2="0" y2="1"><stop stopColor="#0877ff" stopOpacity=".28" /><stop offset="1" stopColor="#0877ff" stopOpacity=".015" /></linearGradient></defs>
        {[30, 60, 90, 120].map(y => <path key={y} d={`M8 ${y}H309`} stroke="currentColor" opacity=".055" />)}
        <polygon points={`8,120 ${points} 309,120`} fill="url(#mm-revenue-fill)" />
        <polyline points={points} fill="none" stroke="#0877ff" strokeWidth="2.8" strokeLinejoin="round" />
        {t(points.split(' ').map(point => { const [cx, cy] = point.split(','); return <circle key={point} cx={cx} cy={cy} r="3" fill="#0877ff" />; }))}
        {['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun'].map((month, index) => <text key={month} x={12 + index * 58} y="134" fontSize="10" fill="currentColor">{t(month)}</text>)}
    </svg>;
}

export function HeroPreview() {
    const [period, setPeriod] = useState('30');
    const stats = period === '30'
        ? [['Total members', '1,842', '+12%'], ['Active plans', '1,596', '+8%'], ['New memberships', '246', '+24%'], ['Expiring soon', '32', '−18%']]
        : [['Total members', '1,842', '+26%'], ['Active plans', '1,596', '+19%'], ['New memberships', '604', '+32%'], ['Expiring soon', '32', '−22%']];
    return <div className="mm-hero-preview" aria-label={t("Illustrative membership dashboard and member app")}>
        <div className="mm-dashboard mm-preview-surface">
            <Sidebar />
            <div className="mm-dashboard-content">
                <div className="mm-preview-heading"><strong>{t("Memberships")}</strong><select aria-label={t("Dashboard example date range")} value={period} onChange={event => setPeriod(event.target.value)}><option value="30">{t("Last 30 days")}</option><option value="90">{t("Last 90 days")}</option></select></div>
                <div className="mm-stat-grid">{stats.map(([label, value, change]) => <div className="mm-stat" key={label}><span>{t(label)}</span><strong>{t(value)}</strong><small className="mm-positive">↑ {t(change)}</small></div>)}</div>
                <div className="mm-dashboard-charts">
                    <div className="mm-chart-card"><strong>{t("Membership revenue")}</strong><div className="mm-revenue-total"><b>{t(period === '30' ? '£68,420' : '£194,860')}</b><span className="mm-positive">↑ +12%</span></div><RevenueChart period={period} /></div>
                    <div className="mm-plan-types"><strong>{t("Plan types")}</strong>{[['Monthly', '40%'], ['12 Month', '28%'], ['3 Month', '12%'], ['Visit Pack', '8%'], ['Other', '12%']].map(([label, amount]) => <div key={label}><span>{t(label)}</span><b>{t(amount)}</b></div>)}</div>
                </div>
            </div>
        </div>
        <div className="mm-phone">
            <div className="mm-phone-camera" aria-hidden="true" />
            <div className="mm-phone-status" aria-hidden="true"><span>9:41</span><span>▴ ▰</span></div>
            <strong className="mm-phone-title">{t("My Membership")}</strong>
            <div className="mm-member-avatar" aria-hidden="true"><Icon name="users" /></div>
            <strong className="mm-phone-plan">{t("Monthly Unlimited")}</strong>
            <span className="mm-positive mm-active">{t("● Active")}</span>
            <dl>{[['calendar', 'Next payment', '1 July 2026'], ['layers', 'Access', 'Unlimited classes'], ['clock', 'Credits remaining', '∞']].map(([icon, label, value]) => <div key={label}><Icon name={icon} /><div><dt>{t(label)}</dt><dd>{t(value)}</dd></div></div>)}</dl>
            <a href="#examples" className="mm-mini-button">{t("View membership")}</a>
            <div className="mm-phone-home" aria-hidden="true" />
        </div>
        <span className="mm-preview-caption">{t("A little look inside your next chapter. ")}<span>{t("Illustrative product preview")}</span></span>
    </div>;
}

const plans = [
    { name: 'Monthly Unlimited', type: 'Rolling', term: '1 month', price: '£79.00', members: 428, status: 'Active' },
    { name: '12 Month Contract', type: 'Contract', term: '12 months', price: '£599.00', members: 312, status: 'Active' },
    { name: '3 Month Plan', type: 'Contract', term: '3 months', price: '£199.00', members: 184, status: 'Active' },
    { name: '10 Visit Pack', type: 'One-off', term: '—', price: '£95.00', members: 276, status: 'Active' },
    { name: 'Student Monthly', type: 'Rolling', term: '1 month', price: '£49.00', members: 203, status: 'Active' },
    { name: 'Off-Peak Access', type: 'Rolling', term: '1 month', price: '£59.00', members: 139, status: 'Active' },
    { name: 'Summer Pass', type: 'One-off', term: '3 months', price: '£149.00', members: 0, status: 'Inactive' },
];

export function PlansPreview({ contactUrl }) {
    const [filter, setFilter] = useState('All plans');
    const visiblePlans = plans.filter(plan => filter === 'All plans' || (filter === 'One-off plans' ? plan.type === 'One-off' : plan.status === filter));
    return <div className="mm-plans-preview mm-preview-surface">
        <Sidebar />
        <div className="mm-plans-content">
            <div className="mm-preview-heading"><strong>{t("Membership plans")}</strong><a href={contactUrl} className="mm-mini-button"><span aria-hidden="true">＋</span>{t(" Add plan")}</a></div>
            <div className="mm-plan-filters" role="group" aria-label={t("Filter example membership plans")}>{['All plans', 'Active', 'Inactive', 'One-off plans'].map(label => <button type="button" aria-pressed={filter === label} onClick={() => setFilter(label)} key={label}>{t(label)}</button>)}</div>
            <div className="mm-table-scroll" role="region" aria-label={t("Example membership plans")} tabIndex="0"><table><thead><tr>{['Plan name', 'Billing type', 'Term', 'Price', 'Members', 'Status'].map(label => <th key={label} scope="col">{t(label)}</th>)}</tr></thead><tbody>{visiblePlans.map(plan => <tr key={plan.name}><th scope="row">{t(plan.name)}</th><td>{t(plan.type)}</td><td>{t(plan.term)}</td><td>{t(plan.price)}</td><td>{t(plan.members)}</td><td><span className={plan.status === 'Active' ? 'mm-positive' : 'mm-inactive'}>● {t(plan.status)}</span></td></tr>)}</tbody></table></div>
            <span className="mm-table-note" aria-live="polite">{t(visiblePlans.length)}{t(" example plans · Your plans, your prices")}</span>
        </div>
    </div>;
}

export function EntitlementsPreview() {
    return <div className="mm-entitlements mm-preview-surface"><strong>{t("Plan entitlements")}</strong>{[['layers', 'Class credits', 'Unlimited'], ['calendar', 'Visit limit', '—'], ['clock', 'Access hours', 'All hours'], ['users', 'Trainer sessions', '4 per month']].map(([icon, label, value]) => <div className="mm-entitlement" key={label}><Tile name={icon} /><div><strong>{t(label)}</strong><span>{t(value)}</span></div></div>)}</div>;
}

export function FreezePreview() {
    return <div className="mm-freeze-preview"><div className="mm-freeze-card mm-preview-surface"><div className="mm-freeze-dates"><Tile name="snowflake" /><div><strong>{t("Freeze period")}</strong><span>{t("1 May 2026 → 31 May 2026")}</span><small>{t("31 days")}</small></div></div><div className="mm-freeze-success"><Check solid /><span>{t("End date extended")}<br />{t("automatically")}</span></div></div><strong className="mm-billing-label">{t("Billing periods")}</strong><ul className="mm-billing-periods">{['Daily', 'Weekly', 'Monthly', 'Quarterly', '6 Monthly', 'Yearly', 'Per session'].map(period => <li className={period === 'Monthly' ? 'is-selected' : ''} key={period}>{t(period)}</li>)}</ul></div>;
}

export function NotificationsPreview() {
    return <div className="mm-notifications mm-preview-surface"><strong>{t("Notifications")}</strong>{[
        ['mail', 'Membership expiring', 'Hi Sarah, your membership expires in 7 days.', '1h ago'],
        ['alert', 'Payment overdue', 'A friendly reminder: your membership payment is due.', '3h ago'],
        ['users', 'New member joined', 'Alex has joined on the Monthly Unlimited plan.', '1 day ago'],
        ['shield', 'Payment received', 'A membership payment was received successfully.', '2 days ago'],
    ].map(([icon, title, message, time]) => <div className={`mm-notification mm-notification-${icon}`} key={title}><Tile name={icon} /><div><strong>{t(title)}</strong><p>{t(message)}</p></div><time>{t(time)}</time></div>)}</div>;
}

export function ExamplePlans() {
    return <div className="mm-example-plans">{[
        { name: 'Monthly Unlimited', price: '£79', term: '/ month', features: ['Unlimited classes', 'Gym floor access', 'Book anytime', 'Auto-renews'], label: 'Popular plan' },
        { name: '12 Month Contract', price: '£599', term: '/ 12 months', features: ['Fixed term contract', 'Unlimited classes', 'Annual commitment', 'Auto-renews'], label: 'Contract plan' },
        { name: '10 Visit Pack', price: '£95', term: '/ one-off', features: ['10 class credits', 'Valid for 6 months', 'Use at any time', 'No auto-renew'], label: 'One-off plan' },
    ].map(plan => <article className="mm-example-plan" key={plan.name}><h3>{t(plan.name)}</h3><strong className="mm-example-price">{t(plan.price)}</strong><span className="mm-example-term">{t(plan.term)}</span><Checklist items={plan.features} /><span className="mm-plan-label">{t(plan.label)}</span></article>)}</div>;
}
