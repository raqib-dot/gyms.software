import { t } from '../marketing-i18n/translate';
import React, { useRef, useState } from 'react';
import { Avatar, Icon, TabGroup } from './CrmUi';

export function DashboardPreview({ memberImage }) {
    const activity = [['Emma Wilson', 'Checked in at Main Floor', '2 mins ago'], ['James Carter', 'Purchased a PT package', '32 mins ago'], ['Sarah Mitchell', 'Updated personal details', '1 hour ago'], ['Liam Brooks', 'Renewed membership', '2 hours ago']];
    return <div className="crm-hero-visual"><div className="crm-dashboard crm-preview"><div className="crm-dashboard-top"><span className="crm-preview-logo"><b>{"gym"}</b>{".software"}</span><span className="crm-dashboard-search"><Icon name="search" />{t("Search members, email or member ID…")}</span><Icon name="bell" /><Avatar name="Sarah Mitchell" image={memberImage} /></div><div className="crm-dashboard-body"><aside className="crm-sidebar" aria-hidden="true">{['home', 'calendar', 'search', 'message', 'card', 'shield', 'settings'].map((icon, index) => <span key={icon} className={index === 0 ? 'is-active' : ''}><Icon name={icon} /></span>)}</aside><div className="crm-dashboard-main"><div className="crm-dashboard-heading"><div><strong>{t("Good morning, IronWorks Fitness ")}<span aria-hidden="true">👋</span></strong><p>{t("Here’s what’s happening with your members today.")}</p></div><small>{t("Tue, 15 Sep")}</small></div><div className="crm-stats">{[['Total members', '1,248', '+12%', 'up'], ['New members', '86', '+24%', 'up'], ['Check-ins this month', '8,432', '+18%', 'up'], ['To follow up', '42', '+6%', 'down']].map(([label, value, change, direction]) => <div key={label}><span>{t(label)}</span><strong>{t(value)}</strong><small><b className={`crm-trend-${direction}`}>↑ {t(change)}</b>{t(" vs last month")}</small></div>)}</div><div className="crm-dashboard-bottom"><div className="crm-activity"><div className="crm-mini-heading"><strong>{t("Recent member activity")}</strong><a href="#profile">{t("View profile")}</a></div>{activity.map(([name, action, time]) => <div className="crm-activity-row" key={name}><Avatar name={name} image={name === 'Sarah Mitchell' ? memberImage : null} /><strong>{t(name)}</strong><span>{t(action)}</span><small>{t(time)}</small></div>)}</div><div className="crm-overview-followups"><div className="crm-mini-heading"><strong>{t("Members to follow up")}</strong><a href="#churn">{t("View all")}</a></div>{[['12', 'Haven’t visited in 30+ days'], ['8', 'Membership expiring soon'], ['7', 'Renewal overdue'], ['15', 'Payment issues']].map(([count, label]) => <div key={label}><b>{t(count)}</b><span>{t(label)}</span></div>)}</div></div></div></div></div><p className="crm-example-caption">{t("Interactive previews · fictional member data")}</p></div>;
}

const tabs = [{ id: 'overview', label: 'Overview' }, { id: 'memberships', label: 'Memberships' }, { id: 'payments', label: 'Payments' }, { id: 'visits', label: 'Visit history' }, { id: 'notes', label: 'Notes' }, { id: 'communications', label: 'Communications' }];

function ContactDetails() {
    return <div className="crm-contact-details"><strong>{t("Contact details")}</strong><span><Icon name="mail" />{t("sarah.mitchell@example.com")}</span><span><Icon name="phone" />+44 1632 960024</span><span><Icon name="location" />{t("Manchester, UK")}</span><strong>{t("Emergency contact")}</strong><span><Icon name="user" />{t("James Mitchell (Brother)")}</span><span><Icon name="phone" />+44 1632 960025</span></div>;
}
function MembershipDetails({ price }) {
    return <div className="crm-membership-details"><strong>{t("Membership")}</strong><div className="crm-plan-name">{t("Premium Membership ")}<span className="crm-status">{t("Active")}</span></div><dl><div><dt>{t("Start date")}</dt><dd>{t("12 Jan 2026")}</dd></div><div><dt>{t("Renewal date")}</dt><dd>{t("12 Oct 2026")}</dd></div><div><dt>{t("Monthly fee")}</dt><dd>{t(price)}</dd></div><div><dt>{t("Payment method")}</dt><dd>{t("Direct Debit")}</dd></div></dl></div>;
}

export function ProfilePreview({ memberImage, price, onCompose }) {
    const [tab, setTab] = useState('overview');
    const [profile, setProfile] = useState({ name: 'Sarah Mitchell', notes: 'Loves early morning classes. Training for her first 10K. Prefers a morning check-in.' });
    const [error, setError] = useState('');
    const dialog = useRef(null);
    const nameInput = useRef(null);
    const noteInput = useRef(null);
    function editProfile() {
        setError('');
        nameInput.current.value = profile.name;
        noteInput.current.value = t(profile.notes);
        dialog.current.showModal();
        nameInput.current.focus();
    }
    function saveProfile(event) {
        event.preventDefault();
        const name = nameInput.current.value.trim();
        if (!name) { setError('Please enter a member name.'); nameInput.current.focus(); return; }
        setProfile({ name, notes: noteInput.current.value.trim() });
        dialog.current.close();
    }
    return <div className="crm-profile crm-preview"><div className="crm-profile-header"><Avatar name={profile.name} image={memberImage} large /><div><strong>{t(profile.name)}</strong><small>{t("Example member profile")}</small></div><span className="crm-status">{t("Active member")}</span><button type="button" className="crm-small-button" onClick={editProfile}>{t("Edit member")}</button></div><TabGroup items={tabs} selected={tab} onChange={setTab} label={t("Example member profile")}>{key => {
        if (key === 'overview') return <div className="crm-profile-overview"><ContactDetails /><MembershipDetails price={price} /><div className="crm-profile-notes"><strong>{t("Account")}</strong><div className="crm-chips"><span>{t("QR check-in")}</span><span>{t("Direct Debit")}</span></div><strong>{t("Notes")}</strong><p>{t(profile.notes || 'No notes yet.')}</p></div></div>;
        if (key === 'memberships') return <div className="crm-profile-detail"><MembershipDetails price={price} /><p className="crm-detail-hint">{t("One membership record with its status, renewal date and payment details.")}</p></div>;
        if (key === 'payments') return <div className="crm-profile-payments">{['12 September 2026', '12 August 2026', '12 July 2026'].map(date => <div key={date}><span>{t(date)}</span><strong>{t(price)}</strong><span className="crm-status">{t("Paid")}</span></div>)}<small>{t("Example payments · Direct Debit")}</small></div>;
        if (key === 'visits') return <div className="crm-profile-payments">{[['Today, 07:30', 'Main Floor'], ['Yesterday, 07:15', 'Main Entrance'], ['Monday, 08:00', 'Main Floor']].map(([date, location]) => <div key={date}><Icon name="calendar" /><span>{t(date)}</span><strong>{t(location)}</strong><span className="crm-status">{t("QR code")}</span></div>)}<small>{t("Example attendance history")}</small></div>;
        if (key === 'notes') return <div className="crm-notes-panel"><strong>{t("Staff notes")}</strong><p>{t(profile.notes || 'No notes yet.')}</p><button type="button" className="crm-outline-button" onClick={editProfile}><Icon name="note" />{t("Edit example notes")}</button></div>;
        return <div className="crm-notes-panel"><strong>{t("Recent email")}</strong><p>{t("Your membership renewal confirmation was delivered on 12 September.")}</p><button type="button" className="crm-outline-button" onClick={() => onCompose(profile.name)}><Icon name="mail" />{t("Draft a message")}</button></div>;
    }}</TabGroup><dialog ref={dialog} className="crm-edit-dialog" aria-labelledby="crm-edit-title"><form onSubmit={saveProfile}><div className="crm-dialog-heading"><h2 id="crm-edit-title">{t("Edit example member")}</h2><button type="button" aria-label={t("Close member editor")} onClick={() => dialog.current.close()}><Icon name="close" /></button></div><p>{t("Changes stay in this page’s preview.")}</p><label>{t("Member name")}<input ref={nameInput} required maxLength={60} autoComplete="off" /></label><label>{t("Staff notes")}<textarea ref={noteInput} maxLength={240} rows={4} /></label>{t(error ? <p role="alert" className="crm-form-error">{t(error)}</p> : null)}<div className="crm-dialog-actions"><button type="button" className="crm-outline-button" onClick={() => dialog.current.close()}>{t("Cancel")}</button><button type="submit" className="crm-small-button">{t("Save example")}</button></div></form></dialog></div>;
}

function MobilePhone({ children, className = '', title }) {
    return <div className={`crm-phone ${className}`}><span className="crm-phone-notch" /><div className="crm-phone-status"><b>9:41</b><span>▰ ▰</span></div><div className="crm-phone-content"><div className="crm-phone-heading"><Icon name="back" /><strong>{t(title)}</strong><Icon name="search" /></div>{t(children)}</div></div>;
}

export function MobilePreview({ memberImage }) {
    const members = ['Sarah Mitchell', 'James Carter', 'Emma Wilson', 'Tom Harris', 'Olivia James', 'Liam Brooks'];
    return <div className="crm-mobile-preview" role="img" aria-label={t("Example mobile member list and Sarah Mitchell’s profile")}><MobilePhone title={t("Members")} className="crm-phone-list"><div className="crm-phone-search"><Icon name="search" />{t("Search members…")}</div>{members.map(name => <div className="crm-phone-member" key={name}><Avatar name={name} image={name === 'Sarah Mitchell' ? memberImage : null} /><div><strong>{t(name)}</strong><small>{t("Active")}</small></div></div>)}</MobilePhone><MobilePhone title="" className="crm-phone-profile"><div className="crm-mobile-member"><Avatar name="Sarah Mitchell" image={memberImage} large /><strong>{t("Sarah Mitchell")}</strong><span className="crm-status">{t("Active member")}</span></div><div className="crm-mobile-actions">{[['phone', 'Call'], ['message', 'Message'], ['note', 'Notes']].map(([icon, label]) => <span key={label}><Icon name={icon} />{t(label)}</span>)}</div><div className="crm-mobile-tabs"><b>{t("Overview")}</b><span>{t("Membership")}</span><span>{t("Notes")}</span></div><ContactDetails /><div className="crm-chips"><span>{t("QR check-in")}</span><span>{t("Premium")}</span></div></MobilePhone><div className="crm-mobile-annotation">{t("Your members,")}<br />{t("wherever you are.")}<svg viewBox="0 0 70 55" aria-hidden="true"><path d="M60 3c15 28-52 2-40 39m-8-8 8 9 6-11" /></svg></div></div>;
}
