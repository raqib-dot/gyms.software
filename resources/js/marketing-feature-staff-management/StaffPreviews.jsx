import { t } from '../marketing-i18n/translate';
import React from 'react';
import { Icon, Tile } from './StaffIcons';

const staff = [
    ['Sarah Mitchell', 'Owner', 'All locations', 'SM'],
    ['James Carter', 'Manager', 'City Centre', 'JC'],
    ['Emma Wilson', 'Coach', 'City Centre, West End', 'EW'],
    ['Daniel Brooks', 'Coach', 'Riverside', 'DB'],
    ['Olivia Reed', 'Front Desk', 'City Centre', 'OR'],
    ['Liam Parker', 'Coach', 'West End', 'LP'],
];

function Avatar({ initials, index = 0, large = false }) {
    return <span className={`sm-avatar sm-avatar-${index % 4}${large ? ' sm-avatar-large' : ''}`}>{t(initials)}</span>;
}

function AppFrame({ children, label, className = '' }) {
    return <div className={`sm-app ${className}`} role="img" aria-label={t(label)}>
        <div className="sm-app-chrome"><div className="sm-window-dots"><i /><i /><i /></div><span className="sm-app-account"><span>{t("GY")}</span>{t("Your Gym")}<Icon name="down" /></span></div>
        <div className="sm-app-layout"><aside className="sm-app-sidebar"><span className="sm-app-logo">{"gym"}<span>{".software"}</span></span><div>{[['home', 'Dashboard'], ['users', 'Members'], ['calendar', 'Classes'], ['contact', 'Staff'], ['location', 'Locations'], ['bars', 'Reports'], ['settings', 'Settings']].map(([icon, text]) => <span className={text === 'Staff' ? 'is-active' : ''} key={text}><Icon name={icon} />{t(text)}</span>)}</div></aside><div className="sm-app-content">{t(children)}</div></div>
    </div>;
}

function Heading({ title, subtitle, action }) {
    return <div className="sm-preview-heading"><div><strong>{t(title)}</strong><small>{t(subtitle)}</small></div>{t(action ? <span className="sm-mini-action">+ {t(action)}</span> : null)}</div>;
}

function Status({ pending = false }) {
    return <span className={`sm-status${pending ? ' sm-status-pending' : ''}`}>{t(pending ? 'Pending' : 'Active')}</span>;
}

export function StaffPreview() {
    return <AppFrame className="sm-roster" label={t("Illustrative staff dashboard showing six team members, their roles, locations and active status.")}>
        <Heading title={t("Staff")} subtitle={t("Manage your team, roles and access across all locations.")} />
        <div className="sm-preview-toolbar"><span className="sm-search"><Icon name="search" />{t("Search staff…")}</span><span className="sm-mini-action">{t("+ Invite staff")}</span></div>
        <table className="sm-preview-table"><thead><tr><th>{t("Name ")}<Icon name="down" /></th><th>{t("Role")}</th><th>{t("Locations")}</th><th>{t("Status")}</th></tr></thead><tbody>{staff.map(([name, role, location, initials], index) => <tr key={name}><td><div className="sm-person"><Avatar initials={initials} index={index} /><div><strong>{t(name)}</strong><small>{t(name.split(' ')[0].toLowerCase())}{t("@yourgym.example")}</small></div></div></td><td>{t(role)}</td><td>{t(location)}</td><td><Status /></td></tr>)}</tbody></table>
    </AppFrame>;
}

export function RolesPreview() {
    const roles = [['crown', 'Owner', 'Full access to all features', 'gold'], ['users', 'Manager', 'Daily operations, reports and settings', 'blue'], ['user', 'Coach', 'Dashboard, members and classes', 'teal'], ['contact', 'Front Desk', 'Members, payments and support', 'teal']];
    return <AppFrame label={t("Illustrative role permissions: Owner has full access; Manager handles daily operations; Coach accesses members and classes; Front Desk handles members, payments and support.")}><Heading title={t("Role permissions")} subtitle={t("Choose the right access for every role in your gym.")} /><div className="sm-role-grid">{roles.map(([icon, title, body, tone]) => <div className="sm-role-card" key={title}><Tile name={icon} tone={tone} /><div><strong>{t(title)}</strong><small>{t(body)}</small></div></div>)}</div></AppFrame>;
}

export function InvitationsPreview() {
    const invites = [['Mia Thompson', 'Coach', 'MT'], ['Noah Williams', 'Front Desk', 'NW'], ['Sophie Green', 'Coach', 'SG'], ['Ryan Clark', 'Manager', 'RC']];
    return <AppFrame label={t("Illustrative invitations list with two pending invitations and two accepted invitations.")}><Heading title={t("Invite staff")} subtitle={t("Send an invitation to join your gym.")} action={t("Send invitation")} /><div className="sm-preview-tabs"><b>{t("All (4)")}</b><span>{t("Pending (2)")}</span><span>{t("Accepted (2)")}</span></div><table className="sm-preview-table"><thead><tr><th>{t("Name")}</th><th>{t("Email")}</th><th>{t("Role")}</th><th>{t("Status")}</th></tr></thead><tbody>{invites.map(([name, role, initials], index) => <tr key={name}><td><div className="sm-person"><Avatar initials={initials} index={index} /><strong>{t(name)}</strong></div></td><td>{t(name.split(' ')[0].toLowerCase())}{t("@yourgym.example")}</td><td>{t(role)}</td><td>{t(index < 2 ? <Status pending /> : <span className="sm-status">{t("Accepted")}</span>)}</td></tr>)}</tbody></table></AppFrame>;
}

export function CoachPreview() {
    return <AppFrame className="sm-coach-preview" label={t("Illustrative coach profile for Emma Wilson, with bio, areas of expertise, hourly rate, weekly sessions and member ratings.")}>
        <span className="sm-back">{t("← Back to staff")}</span><div className="sm-profile-heading"><Avatar initials="EW" index={2} large /><div><strong>{t("Emma Wilson")}</strong><small>{t("Coach")}</small></div><span className="sm-mini-action sm-mini-action-outline">{t("Edit profile")}</span></div>
        <div className="sm-preview-tabs"><b>{t("Overview")}</b><span>{t("Classes (12)")}</span><span>{t("Member ratings")}</span><span>{t("Activity")}</span></div><div className="sm-profile-columns"><dl><div><dt>{t("Email")}</dt><dd>{t("emma@yourgym.example")}</dd></div><div><dt>{t("Specialisms")}</dt><dd>{t("HIIT, Strength, Nutrition")}</dd></div><div><dt>{t("Hourly rate")}</dt><dd>£35.00</dd></div><div><dt>{t("This week")}</dt><dd>{t("12 sessions ")}<span className="sm-positive">↑ 2</span></dd></div></dl><div className="sm-profile-bio"><strong>{t("Bio")}</strong><p>{t("Passionate about helping people build confidence through fitness. I specialise in HIIT and strength coaching, with a focus on attainable progress.")}</p><strong>{t("Member rating")}</strong><span className="sm-rating">★★★★★ <b>4.9 / 5</b></span></div></div>
    </AppFrame>;
}

export function ActivityPreview() {
    const events = [['James Carter', 'updated member details', '10:24', 'JC'], ['Emma Wilson', 'updated a membership', '09:15', 'EW'], ['Sarah Mitchell', 'recorded a payment', '08:03', 'SM'], ['Daniel Brooks', 'updated member details', '16:43', 'DB'], ['Olivia Reed', 'added a new member', '14:21', 'OR']];
    return <AppFrame label={t("Illustrative activity history showing who changed member details, memberships and payments, with timestamps.")}><Heading title={t("Activity history")} subtitle={t("Track changes and actions across your account.")} /><div className="sm-activity-filters"><span>{t("All activity")}<Icon name="down" /></span><span>{t("All staff")}<Icon name="down" /></span><span>{t("Last 30 days")}<Icon name="down" /></span></div><div className="sm-activity-list">{events.map(([name, action, time, initials], index) => <React.Fragment key={name}>{t(index === 0 || index === 3 ? <strong className="sm-activity-day">{t(index === 0 ? 'Today' : 'Yesterday')}</strong> : null)}<div className="sm-activity-row"><i /><Avatar initials={initials} index={index} /><strong>{t(name)}</strong><span>{t(action)}</span><time>{t(time)}</time></div></React.Fragment>)}</div></AppFrame>;
}

export function SecurityPreview() {
    const settings = [['lock', 'Password requirements', 'A fresh password for every invite'], ['shield', 'Two-factor authentication', 'Add an extra sign-in check'], ['crown', 'Owner protection', 'Protect the owner account'], ['key', 'Passkeys', 'Sign in with a supported device']];
    return <AppFrame className="sm-security-preview" label={t("Illustrative security settings for passwords, two-factor authentication, owner protection and passkeys.")}><Heading title={t("Security settings")} subtitle={t("Keep your account safe and secure.")} /><span className="sm-security-emblem"><Icon name="shield" /></span><div className="sm-security-grid">{settings.map(([icon, title, body], index) => <div className="sm-security-card" key={title}><Tile name={icon} tone={index % 2 ? 'teal' : 'blue'} /><div><strong>{t(title)}</strong><small>{t(body)}</small></div><span className="sm-visual-toggle" /></div>)}</div></AppFrame>;
}

export function TeamPreview() {
    const sessions = [
        [['HIIT Class', '09:00', 'mint'], null, ['Strength', '09:00', 'blue'], ['HIIT Class', '09:00', 'mint'], null],
        [null, ['Spin Class', '10:00', 'violet'], null, ['Circuits', '11:00', 'peach'], ['Spin Class', '10:00', 'violet']],
        [null, ['Yoga', '15:00', 'mint'], ['Pilates', '10:00', 'blue'], null, ['Yoga', '10:00', 'blue']],
    ];
    return <AppFrame className="sm-team-preview" label={t("Illustrative weekly team schedule showing class assignments for Emma Wilson, Daniel Brooks and Mia Thompson.")}><Heading title={t("Team schedule")} subtitle={t("Your team's upcoming classes, all in one place.")} /><div className="sm-team-calendar"><div />{['Mon 12 Aug', 'Tue 13 Aug', 'Wed 14 Aug', 'Thu 15 Aug', 'Fri 16 Aug'].map(day => <strong className="sm-team-day" key={day}>{t(day)}</strong>)}{[['Emma Wilson', 'EW'], ['Daniel Brooks', 'DB'], ['Mia Thompson', 'MT']].map(([name, initials], row) => <React.Fragment key={name}><div className="sm-person"><Avatar initials={initials} index={row} /><strong>{t(name)}</strong></div>{sessions[row].map((session, column) => <div className="sm-team-cell" key={column}>{t(session ? <span className={`sm-session sm-session-${session[2]}`}><b>{t(session[0])}</b><span>{t(session[1])}</span></span> : null)}</div>)}</React.Fragment>)}</div></AppFrame>;
}
