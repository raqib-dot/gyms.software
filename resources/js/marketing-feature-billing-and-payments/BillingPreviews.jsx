import { t } from '../marketing-i18n/translate';
import React from 'react';
import { AppFrame, Avatar, Icon, Logo, MiniAction, PreviewHeading, Status, Tick } from './BillingUi';

const payments = [
    { member: 'James Carter', initials: 'JC', date: '12 Apr 2026', amount: '£29.00', method: 'Direct debit', status: 'Successful', action: 'View' },
    { member: 'Emma Wilson', initials: 'EW', date: '12 Apr 2026', amount: '£45.00', method: 'Card', status: 'Successful', action: 'View' },
    { member: 'Liam Brown', initials: 'LB', date: '11 Apr 2026', amount: '£29.00', method: 'Direct debit', status: 'Failed', action: 'Retry' },
    { member: 'Sophie Clark', initials: 'SC', date: '11 Apr 2026', amount: '£35.00', method: 'Card', status: 'Successful', action: 'View' },
    { member: 'Noah Harris', initials: 'NH', date: '10 Apr 2026', amount: '£29.00', method: 'Card', status: 'Overdue', action: 'View' },
];

export function BillingDashboard() {
    return <AppFrame hero className="bp-dashboard" label={t("Illustrative billing dashboard: £12,480 collected, 23 failed payments, two connected accounts and £540 overdue. Recent payment attempts show successful, failed and overdue payments.")}>
        <PreviewHeading title={t("Billing & payments")} subtitle={t("Your payments at a glance")} />
        <div className="bp-metrics">{[['£12,480', 'Total collected', '↑ 12% vs last month', 'green'], ['23', 'Failed payments', '↓ 25% vs last month', 'red'], ['2', 'Accounts connected', '', ''], ['£540', 'Overdue payments', '', 'red']].map(([value, label, detail, tone]) => <div key={label}><strong>{t(value)}</strong><span>{t(label)}</span>{t(detail ? <small className={`bp-text-${tone}`}>{t(detail)}</small> : null)}</div>)}</div>
        <div className="bp-dashboard-ledger"><PreviewHeading title={t("Recent payment attempts")}><span className="bp-mini-link">{t("View all ")}<Icon name="next" /></span></PreviewHeading><table className="bp-table"><thead><tr><th>{t("Member")}</th><th>{t("Date")}</th><th>{t("Amount")}</th><th>{t("Method")}</th><th>{t("Status")}</th><th>{t("Action")}</th></tr></thead><tbody>{payments.map((payment, index) => <tr key={payment.member}><td><span className="bp-person"><Avatar initials={payment.initials} index={index} />{t(payment.member)}</span></td><td>{t(payment.date)}</td><td>{t(payment.amount)}</td><td>{t(payment.method)}</td><td><Status tone={payment.status === 'Successful' ? 'green' : 'red'}>{t(payment.status)}</Status></td><td><MiniAction secondary>{t(payment.action)}</MiniAction></td></tr>)}</tbody></table></div>
    </AppFrame>;
}

export function PaymentAccounts() {
    const providers = [
        { brand: 'stripe', name: 'Stripe', detail: 'Card payments', status: 'Connected', account: '•••• 4242', action: 'Manage', tone: 'green' },
        { brand: 'GoCardless', name: 'GoCardless', detail: 'Direct debit payments', status: 'Connected', account: '•••• 3910', action: 'Manage', tone: 'green' },
        { brand: 'PayPal', name: 'PayPal', detail: 'One-off payments', status: 'Not connected', account: '', action: 'Connect', tone: 'red' },
        { brand: 'cash', name: 'Cash at the till', detail: 'Record in-person cash payments', status: 'Enabled', account: '', action: 'Configure', tone: 'green' },
    ];
    return <AppFrame className="bp-accounts" label={t("Illustrative payment accounts: Stripe and GoCardless connected, PayPal not connected, and cash recording enabled.")}><PreviewHeading title={t("Payment accounts")} subtitle={t("Connect and manage your payment providers.")}><MiniAction>{t("Add account")}</MiniAction></PreviewHeading><div className="bp-provider-list">{providers.map(provider => <div className="bp-provider-row" key={provider.name}><span className={`bp-provider-brand bp-provider-${provider.brand.toLowerCase()}`}>{t(provider.brand === 'cash' ? <Icon name="cash" /> : provider.brand)}</span><div className="bp-provider-name"><strong>{t(provider.name)}</strong><small>{t(provider.detail)}</small></div><Status tone={provider.tone}>{t(provider.status)}</Status><span className="bp-provider-account">{t(provider.account)}</span><MiniAction secondary>{t(provider.action)}<Icon name="next" /></MiniAction></div>)}</div></AppFrame>;
}

export function RecoveryRules() {
    const rules = [['Retry failed payment', '3 attempts over 7 days'], ['Keep gym access open', 'For 7 days'], ['Cancel unpaid membership', 'When retries run out'], ['Email payment receipts', 'Automatically']];
    return <div className="bp-recovery" role="img" aria-label={t("Illustrative billing rules: three payment attempts over seven days, seven days of continued gym access, cancellation when retries run out and automatic payment receipts.")}><div className="bp-recovery-inner"><div className="bp-recovery-heading"><span><Icon name="refresh" /></span><div><strong>{t("Failed payment rules")}</strong><small>{t("Choose what happens if a payment fails.")}</small></div></div><div className="bp-recovery-rules">{rules.map(([label, value], index) => <div className="bp-rule" key={label}><b>{t(index + 1)}</b><span>{t(label)}</span><span className="bp-rule-value">{t(value)}<Icon name="down" /></span><span className="bp-rule-enabled"><i />{t("On")}</span></div>)}</div></div></div>;
}

function MemberPhone() {
    return <div className="bp-phone"><div className="bp-phone-notch" /><div className="bp-phone-status"><strong>9:41</strong><span>▮▮▮ ▰</span></div><div className="bp-phone-screen"><span className="bp-phone-back">‹</span><PreviewHeading title={t("My payments")}><Icon name="file" /></PreviewHeading><div className="bp-phone-balance"><span>{t("Outstanding balance")}</span><strong>£29.00</strong><MiniAction>{t("Pay now")}</MiniAction></div><div className="bp-phone-menu">{[['card', 'Payment methods'], ['file', 'Invoices & receipts'], ['user', 'Membership'], ['settings', 'Account settings']].map(([icon, text]) => <div key={text}><Icon name={icon} /><span>{t(text)}</span><Icon name="next" /></div>)}</div><div className="bp-phone-nav">{[['home', 'Home'], ['calendar', 'Bookings'], ['wallet', 'Payments'], ['user', 'More']].map(([icon, label]) => <span className={icon === 'wallet' ? 'is-active' : ''} key={icon}><Icon name={icon} />{t(label)}</span>)}</div></div></div>;
}

function InvoicesPreview() {
    return <div className="bp-invoices"><header><Logo /><span><Avatar initials="SY" />{t(" Sportsly ")}<Icon name="down" /></span></header><PreviewHeading title={t("Invoices")} /><div className="bp-preview-tabs"><b>{t("All")}</b><span>{t("Unpaid")}</span><span>{t("Paid")}</span></div><table className="bp-table"><thead><tr><th>{t("Date")}</th><th>{t("Order")}</th><th>{t("Amount")}</th><th>{t("Status")}</th><th /></tr></thead><tbody>{['12 Apr 2026', '12 Mar 2026', '12 Feb 2026', '12 Jan 2026'].map((date, index) => <tr key={date}><td>{t(date)}</td><td>{t("Membership · Monthly")}</td><td>£29.00</td><td><Status tone={index === 0 ? 'red' : 'green'}>{t(index === 0 ? 'Unpaid' : 'Paid')}</Status></td><td><MiniAction secondary={index !== 0}>{t(index === 0 ? 'Pay now' : 'View')}</MiniAction></td></tr>)}</tbody></table></div>;
}

export function MemberPayments() {
    return <div className="bp-member-payments" role="img" aria-label={t("Illustrative member billing on mobile and desktop, showing a £29 outstanding balance, payment methods and a monthly invoice list.")}><MemberPhone /><InvoicesPreview /></div>;
}

export function FrontDeskPayment({ memberImage }) {
    return <div className="bp-front-desk" role="img" aria-label={t("Illustrative front desk card payment for Emma Wilson's £29 monthly membership, with a successful payment receipt.")}><div className="bp-take-payment"><PreviewHeading title={t("Take a payment")} /><div className="bp-preview-tabs"><b>{t("Membership")}</b><span>{t("Products")}</span><span>{t("Other amount")}</span></div><div className="bp-payment-details"><div><small>{t("Member")}</small><div className="bp-person"><img src={memberImage} alt="" width="28" height="32" loading="lazy" /><div><strong>{t("Emma Wilson")}</strong><small>#104</small></div></div></div><div><small>{t("Amount")}</small><strong className="bp-payment-amount">£29.00</strong></div></div><span className="bp-method-label">{t("Payment method")}</span><div className="bp-payment-methods"><b><Icon name="card" />{t("Card")}</b><span><Icon name="cash" />{t("Cash")}</span><span><Icon name="file" />{t("Manual")}</span></div><MiniAction>{t("Take payment ")}<Icon name="arrow" /></MiniAction></div><div className="bp-receipt"><Logo /><Tick /><strong>{t("Payment successful")}</strong><b>£29.00</b><p>{t("Membership · Monthly")}<br />{t("Emma Wilson")}<br />{t("12 Apr 2026, 10:24")}</p><MiniAction secondary>{t("View receipt")}</MiniAction></div></div>;
}

export function PaymentHistory() {
    return <div className="bp-payment-history" role="img" aria-label={t("Illustrative payment history with dates, members, descriptions, amounts, payment methods and successful, failed and overdue statuses.")}><div className="bp-history-toolbar"><strong><Icon name="wallet" />{t("Payment history")}</strong><span className="bp-app-search"><Icon name="search" />{t("Search members or payments…")}</span><MiniAction secondary><Icon name="filter" />{t("Filter")}</MiniAction><MiniAction><Icon name="download" />{t("Export")}</MiniAction></div><table className="bp-table"><thead><tr><th>{t("Date")}</th><th>{t("Member")}</th><th>{t("Description")}</th><th>{t("Amount")}</th><th>{t("Method")}</th><th>{t("Status")}</th></tr></thead><tbody>{payments.map((payment, index) => <tr key={payment.member}><td>{t(payment.date)}</td><td><strong>{t(payment.member)}</strong></td><td>{t(index === 3 ? 'PT Session' : 'Membership · Monthly')}</td><td>{t(payment.amount)}</td><td>{t(payment.method)}</td><td><Status tone={payment.status === 'Successful' ? 'green' : 'red'}>{t(payment.status)}</Status></td></tr>)}</tbody></table></div>;
}
