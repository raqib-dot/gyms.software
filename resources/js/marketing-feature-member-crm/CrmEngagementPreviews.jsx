import { t } from '../marketing-i18n/translate';
import React, { useId, useState } from 'react';
import { Avatar, Icon, TabGroup } from './CrmUi';

const inactiveMembers = [
    { name: 'Mark Stevens', date: '12 Aug 2026', days: 35, visits: 0, plan: 'Standard', risk: 'High' },
    { name: 'Rachel Green', date: '15 Aug 2026', days: 32, visits: 1, plan: 'Premium', risk: 'High' },
    { name: 'Tom Harris', date: '28 Jul 2026', days: 50, visits: 0, plan: 'Standard', risk: 'High' },
    { name: 'Emily Parker', date: '10 Jul 2026', days: 68, visits: 1, plan: 'Premium', risk: 'High' },
    { name: 'Daniel Scott', date: '16 Aug 2026', days: 31, visits: 2, plan: 'Standard', risk: 'Medium' },
];

export function InactiveMembersPreview() {
    const [days, setDays] = useState('30');
    const [plan, setPlan] = useState('all');
    const [search, setSearch] = useState('');
    const rows = inactiveMembers.filter(member => member.days >= Number(days) && (plan === 'all' || member.plan === plan) && member.name.toLowerCase().includes(search.trim().toLowerCase()));
    return <div className="crm-inactive crm-preview"><header><strong>{t("Inactive members")}</strong><p>{t("Members who haven’t visited recently")}</p></header><div className="crm-inactive-filters"><select aria-label={t("Filter example members by last visit")} value={days} onChange={event => setDays(event.target.value)}><option value="30">{t("No visit in 30+ days")}</option><option value="45">{t("No visit in 45+ days")}</option><option value="60">{t("No visit in 60+ days")}</option></select><select aria-label={t("Filter example members by membership")} value={plan} onChange={event => setPlan(event.target.value)}><option value="all">{t("All memberships")}</option><option value="Standard">{t("Standard")}</option><option value="Premium">{t("Premium")}</option></select><label className="crm-search-field"><Icon name="search" /><input aria-label={t("Search inactive example members")} placeholder={t("Search members…")} value={search} onChange={event => setSearch(event.target.value)} /></label></div><div className="crm-table-scroll" role="region" aria-label={t("Inactive example members")} tabIndex={0}><table><thead><tr><th>{t("Name")}</th><th>{t("Last visit")}</th><th>{t("Visits (30d)")}</th><th>{t("Membership")}</th><th>{t("Risk")}</th></tr></thead><tbody>{rows.map(member => <tr key={member.name}><td><span className="crm-member-cell"><Avatar name={member.name} /><strong>{t(member.name)}</strong></span></td><td>{t(member.date)}</td><td>{t(member.visits)}</td><td>{t(member.plan)}</td><td><span className={`crm-risk crm-risk-${member.risk.toLowerCase()}`}>{t(member.risk)}</span></td></tr>)}{t(rows.length === 0 ? <tr><td colSpan={5} className="crm-empty-state">{t("No example members match these filters.")}</td></tr> : null)}</tbody></table></div><div className="crm-inactive-footer" aria-live="polite"><span>{t(rows.length)}{t(" example ")}{t(rows.length === 1 ? 'member' : 'members')}</span><span>{t("Try the filters above")}</span></div></div>;
}

const followups = {
    attendance: [
        ['Lisa Thompson', '10 Aug 2026', '37 days without a visit'], ['Matt Robinson', '12 Aug 2026', '35 days without a visit'], ['Olivia James', '15 Aug 2026', '32 days without a visit'], ['Chris Walker', '11 Aug 2026', '36 days without a visit'], ['Natalie Cooper', '14 Aug 2026', '33 days without a visit'],
    ],
    renewal: [['James Carter', 'Today', 'Renews in 3 days'], ['Emma Wilson', 'Yesterday', 'Renews in 5 days'], ['Liam Brooks', '12 Sep 2026', 'Renews in 7 days']],
    payment: [['Tom Harris', '12 Sep 2026', 'Payment overdue'], ['Daniel Scott', '10 Sep 2026', 'Payment needs attention']],
};
const followupTabs = [{ id: 'attendance', label: 'Hasn’t visited (5)' }, { id: 'renewal', label: 'Expiring soon (3)' }, { id: 'payment', label: 'Payment issues (2)' }];

export function FollowupPreview({ onCompose }) {
    const [category, setCategory] = useState('attendance');
    const [selected, setSelected] = useState([]);
    function toggle(name) { setSelected(current => current.includes(name) ? current.filter(item => item !== name) : [...current, name]); }
    function changeCategory(value) { setCategory(value); setSelected([]); }
    return <div className="crm-followups crm-preview"><div className="crm-mini-heading"><strong>{t("Members to follow up")}</strong><a href="#communication">{t("Start a conversation ")}<span aria-hidden="true">›</span></a></div><TabGroup items={followupTabs} selected={category} onChange={changeCategory} label={t("Example follow-up categories")}>{key => <div className="crm-table-scroll" role="region" aria-label={t(t(":label example members", { label: t(followupTabs.find(item => item.id === key).label) }))} tabIndex={0}><table><thead><tr><th><input type="checkbox" aria-label={t(t("Select all :key example members", { key: t(key) }))} checked={selected.length === followups[key].length && category === key} onChange={event => setSelected(event.target.checked ? followups[key].map(member => member[0]) : [])} /></th><th>{t("Name")}</th><th>{t("Last visit")}</th><th>{t("Reason")}</th><th>{t("Action")}</th></tr></thead><tbody>{followups[key].map(([name, visit, reason]) => <tr key={name}><td><input type="checkbox" aria-label={t(t("Select :name", { name: t(name) }))} checked={selected.includes(name)} onChange={() => toggle(name)} /></td><td><span className="crm-member-cell"><Avatar name={name} /><strong>{t(name)}</strong></span></td><td>{t(visit)}</td><td>{t(reason)}</td><td><button type="button" className="crm-row-action" aria-label={t(t("Draft message to :name", { name: t(name) }))} onClick={() => onCompose(name)}><Icon name="message" />{t("Message")}</button></td></tr>)}</tbody></table></div>}</TabGroup><div className="crm-followup-footer"><span aria-live="polite">{t(selected.length ? t(":length selected", { length: t(selected.length) }) : 'Example list · choose a member to follow up')}</span><button type="button" className="crm-row-action" disabled={!selected.length} onClick={() => onCompose(selected.length === 1 ? selected[0] : 'Selected members')}><Icon name="mail" />{t("Draft message")}</button></div></div>;
}

const templates = {
    checkin: name => t("Hi :name,\n\nJust checking in! We haven’t seen you at the gym for a little while and we’d love to welcome you back. Let us know if you need anything.\n\n– The IronWorks Team", { name: t(name) }),
    renewal: name => t("Hi :name,\n\nYour membership is due to renew soon. If you have any questions about your plan, our team is happy to help.\n\n– The IronWorks Team", { name: t(name) }),
    welcome: name => t("Hi :name,\n\nWelcome to IronWorks! We’re looking forward to seeing you at the gym. Get in touch if you need help with your first visit.\n\n– The IronWorks Team", { name: t(name) }),
};

export function MessagePreview({ recipient }) {
    const firstName = recipient === 'Selected members' ? 'everyone' : recipient.split(' ')[0];
    const [channel, setChannel] = useState('Email');
    const [template, setTemplate] = useState('checkin');
    const [message, setMessage] = useState(() => templates.checkin(firstName));
    const [status, setStatus] = useState('');
    const inputId = useId();
    function selectTemplate(value) { setTemplate(value); setMessage(templates[value](firstName)); setStatus(''); }
    function sendPreview(event) {
        event.preventDefault();
        if (message.trim()) setStatus(t(":channel preview saved for :recipient. Nothing was sent.", { channel: t(channel), recipient: t(recipient) }));
    }
    return <form className="crm-composer crm-preview" onSubmit={sendPreview}><div className="crm-composer-toolbar"><div role="group" aria-label={t("Example message channel")}>{['Email', 'SMS'].map(value => <button type="button" key={value} aria-pressed={channel === value} onClick={() => { setChannel(value); setStatus(''); }}>{t(value)}</button>)}</div><select aria-label={t("Choose an example message template")} value={template} onChange={event => selectTemplate(event.target.value)}><option value="checkin">{t("Check-in template")}</option><option value="renewal">{t("Renewal reminder")}</option><option value="welcome">{t("Welcome message")}</option></select></div><div className="crm-recipient"><Icon name="user" /><span>{t("To: ")}<strong>{t(recipient)}</strong></span><span>{t(channel === 'SMS' ? 'SMS add-on' : 'Member email')}</span></div><label className="crm-sr-only" htmlFor={inputId}>{t("Example message draft")}</label><textarea id={inputId} data-crm-message-input rows={5} maxLength={500} value={message} onChange={event => { setMessage(event.target.value); setStatus(''); }} aria-describedby={`${inputId}-notice`} /><div className="crm-composer-actions"><span className="crm-message-decoration" aria-hidden="true"><Icon name="note" /><Icon name="smile" /><Icon name="mail" /></span><span>{t(message.length)}/500</span><button type="submit" className="crm-small-button" disabled={!message.trim()}>{t("Preview send")}<Icon name="arrow" /></button></div><p id={`${inputId}-notice`} className="crm-composer-status" role="status">{t(status || 'Interactive example. No messages are sent.')}</p></form>;
}
