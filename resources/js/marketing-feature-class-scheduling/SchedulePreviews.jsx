import { t } from '../marketing-i18n/translate';
import React, { useState } from 'react';
import { Icon, Tick } from './ScheduleIcons';

const days = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
const sessions = [
    ['HIIT', 'HIIT', 'Yoga', 'Pilates', 'Strength', 'Core', 'Core'],
    ['Yoga', 'Spin', 'Yoga', 'Spin', 'Strength', 'Pilates', 'Yoga'],
    ['Pilates', 'Pilates', 'Core', 'Strength', 'Core', 'Core', 'Mobility'],
    ['Strength', 'Strength', 'Strength', 'Circuit', 'Mobility', 'Strength', 'Mobility'],
    ['Core', 'Strength', 'Core', 'Boxing', 'Boxing', 'Yoga', 'Core'],
];
const tones = ['rose', 'mint', 'lavender', 'pink', 'sand'];
const staff = [
    ['Sarah Mitchell', 'Yoga, Pilates', '12', 'SM'],
    ['James Carter', 'HIIT, Strength', '10', 'JC'],
    ['Priya Shah', 'Spin, Cardio', '8', 'PS'],
    ['Michael Lewis', 'Boxing', '6', 'ML'],
    ['Emma Rogers', 'Pilates, Core', '9', 'ER'],
];

function Logo() { return <span className="cs-preview-logo">{"gym"}<span>{".software"}</span></span>; }
function Avatar({ initials, index = 0 }) { return <span className={`cs-avatar cs-avatar-${index % 4}`}>{t(initials)}</span>; }

function Sidebar() {
    return <aside className="cs-app-sidebar"><Logo /><div>{[['home', 'Dashboard'], ['users', 'Members'], ['calendar', 'Classes'], ['monitor', 'Bookings'], ['user', 'Instructors'], ['bars', 'Reports'], ['settings', 'Settings']].map(([icon, label]) => <span className={label === 'Classes' ? 'is-active' : ''} key={label}><Icon name={icon} />{t(label)}</span>)}</div></aside>;
}

function AppFrame({ children, className = '', topbar = false, label }) {
    return <div className={`cs-app-frame ${className}`} role="img" aria-label={t(label)}><Sidebar /><div className="cs-app-content">{t(topbar ? <div className="cs-app-topbar"><span><Icon name="search" />{t("Search members, classes…")}</span><Icon name="bell" /><Avatar initials="OC" /><b>{t("Olivia Carter")}<small>{t("Main Site")}</small></b></div> : null)}{t(children)}</div></div>;
}

export function TimetablePreview({ hero = false }) {
    return <AppFrame className={`cs-timetable-preview${hero ? ' cs-timetable-hero' : ''}`} topbar={hero} label={t("Example weekly class timetable with colour-coded classes, assigned studios and instructors")}>
        <div className="cs-preview-heading"><div><strong>{t("Class Timetable")}</strong><small>{t("Manage your classes, rooms and instructors.")}</small></div><span className="cs-mini-button">{t("+ Add class")}</span></div>
        <div className="cs-calendar-toolbar"><span className="cs-calendar-today">{t("Today")}</span><Icon name="back" /><Icon name="next" /><strong>{t("Mon 12 May – Sun 18 May 2025")}</strong><span>{t("All locations")}<Icon name="down" /></span><span>{t("Week view")}<Icon name="down" /></span></div>
        <div className="cs-calendar-grid"><div className="cs-calendar-corner" />{days.map((day, index) => <div className="cs-calendar-day" key={day}><strong>{t(day)}</strong><span>{t(12 + index)}{t(" May")}</span></div>)}
            {sessions.map((row, rowIndex) => <React.Fragment key={rowIndex}><div className="cs-calendar-time">{t(String(6 + rowIndex * 2).padStart(2, '0'))}:00</div>{row.map((name, dayIndex) => <div className="cs-calendar-cell" key={dayIndex}><div className={`cs-session cs-session-${tones[(rowIndex + (dayIndex > 4 ? 1 : 0)) % tones.length]}`}><b>{t(name)}</b><span>{t(String(6 + rowIndex * 2).padStart(2, '0'))}:00</span><small>{t("Studio ")}{t(dayIndex % 2 + 1)} · {t(12 + dayIndex)}/20</small></div></div>)}</React.Fragment>)}
            <div className="cs-calendar-time">16:00</div>{days.map(day => <div className="cs-calendar-empty" key={day} />)}
        </div>
    </AppFrame>;
}

export function WaitingListPreview() {
    const members = [['Emma Wilson', '#1042', 'EW'], ['James Parker', '#0871', 'JP'], ['Sophie Chen', '#0634', 'SC'], ['Daniel Roberts', '#0713', 'DR'], ['Mia Thompson', '#0991', 'MT']];
    return <div className="cs-waiting-preview" role="img" aria-label={t("Example member list with three booked members and two members on the waiting list")}><div className="cs-preview-heading"><strong><Icon name="users" />{t("Members (12)")}</strong><span className="cs-preview-muted">{t("Yoga · 10:00")}</span></div><div className="cs-member-rows">{members.map(([name, id, initials], index) => <div className="cs-member-row" key={name}><span>{t(index + 1)}</span><Avatar initials={initials} index={index} /><strong>{t(name)}</strong><small>{t(id)}</small><b className={`cs-status ${index > 2 ? 'cs-status-waiting' : ''}`}>{t(index > 2 ? 'Waiting list' : 'Booked')}</b></div>)}</div><div className="cs-waiting-foot"><span className="cs-status-dot" />{t("Automatically fill cancelled spaces")}</div></div>;
}

export function WaitingNotification() {
    return <div className="cs-waiting-notification" role="img" aria-label={t("A space has opened and the next waiting member is booked automatically")}><div className="cs-notification-orbit"><Icon name="users" /><svg viewBox="0 0 90 70" aria-hidden="true"><path d="M12 10 Q10 52 66 51 M57 41l11 10-11 10" /></svg></div><div className="cs-notification-card"><Tick /><div><strong>{t("A space just opened")}</strong><span>{t("Moving the next member")}<br />{t("from the waiting list…")}</span></div></div></div>;
}

export function RulesPreview() {
    return <AppFrame className="cs-rules-preview" label={t("Example booking rules for advance booking, cancellations, check-in and class allowances")}><div className="cs-preview-heading"><div><strong>{t("Booking Rules")}</strong><small>{t("Control how members can book your classes.")}</small></div></div><div className="cs-rule-tabs"><b>{t("General")}</b><span>{t("Cancellations")}</span><span>{t("Allowances")}</span><span>{t("Check-in")}</span></div><div className="cs-rule-rows">{[['Advance booking window', 'Up to 14 days'], ['Booking cut-off', '1 hour before class'], ['Cancellation cut-off', '2 hours before class'], ['Check-in opens', '15 minutes before'], ['Membership allowance', 'Unlimited classes']].map(([label, value]) => <div className="cs-rule-row" key={label}><span>{t(label)}</span><span>{t(value)}<Icon name="down" /></span></div>)}</div><div className="cs-rule-save"><span className="cs-mini-button">{t("Save changes")}</span></div></AppFrame>;
}

export function InstructorsPreview() {
    return <div className="cs-instructors-preview" role="img" aria-label={t("Example instructor roster with specialisms, assigned classes and active status")}><div className="cs-preview-heading"><div><strong>{t("Instructors")}</strong><small>{t("Manage instructors and assign them to classes.")}</small></div><span className="cs-mini-button">{t("+ Add instructor")}</span></div><div className="cs-instructor-search"><Icon name="search" />{t("Search instructors…")}</div><table><thead><tr><th>{t("Name")}</th><th>{t("Specialism")}</th><th>{t("Classes this week")}</th><th>{t("Status")}</th></tr></thead><tbody>{staff.map(([name, specialism, count, initials], index) => <tr key={name}><td><Avatar initials={initials} index={index} /><strong>{t(name)}</strong></td><td>{t(specialism)}</td><td>{t(count)}</td><td><span className="cs-status">{t("Active")}</span></td></tr>)}</tbody></table></div>;
}

const bookableClasses = [
    { name: 'Yoga', icon: 'user', time: '09:00 – 10:00', studio: 'Studio 1', booked: 12, tone: 'pink' },
    { name: 'HIIT', icon: 'users', time: '10:00 – 11:00', studio: 'Studio 2', booked: 18, tone: 'mint' },
    { name: 'Pilates', icon: 'user', time: '12:00 – 13:00', studio: 'Studio 1', booked: 14, tone: 'lavender' },
    { name: 'Spin', icon: 'refresh', time: '17:00 – 18:00', studio: 'Studio 3', booked: 9, tone: 'sand' },
];

export function BookingPreview({ image }) {
    const [day, setDay] = useState(0);
    const [booked, setBooked] = useState([]);
    const [message, setMessage] = useState('Try a booking. This is an example timetable.');

    function toggleBooking(name) {
        const key = `${day}-${name}`;
        const wasBooked = booked.includes(key);
        setBooked(current => wasBooked ? current.filter(item => item !== key) : [...current, key]);
        setMessage(t(":name :value1 for :value2 :value3 May. Preview only.", { name: t(name), value1: t(wasBooked ? 'cancelled' : 'booked'), value2: t(days[day]), value3: t(12 + day) }));
    }

    return <div className="cs-booking-preview"><div className="cs-booking-desktop" role="region" aria-label={t("Try the class booking preview")}><div className="cs-booking-heading"><strong>{t("Find your next class")}</strong><span>{t("Browse and book classes at your club")}</span></div><div className="cs-booking-days" role="group" aria-label={t("Choose a day in the booking preview")}>{days.slice(0, 5).map((label, index) => <button type="button" aria-pressed={day === index} key={label} onClick={() => { setDay(index); setMessage(t("Showing :label :value1 May. Preview only.", { label: t(label), value1: t(12 + index) })); }}>{t(label)} {t(12 + index)}{t(" May")}</button>)}</div><div className="cs-booking-list">{t(bookableClasses.map(item => {
        const selected = booked.includes(`${day}-${item.name}`);
        return <div className="cs-booking-row" key={item.name}><span className={`cs-booking-class-icon cs-session-${item.tone}`}><Icon name={item.icon} /></span><strong>{t(item.name)}</strong><span>{t(item.time)}</span><span>{t(item.studio)}</span><span className="cs-booking-spaces">{t(item.booked + (selected ? 1 : 0))}/20</span><button type="button" aria-pressed={selected} aria-label={t(t(":value0 :name in this preview", { value0: t(selected ? 'Cancel' : 'Book'), name: t(item.name) }))} onClick={() => toggleBooking(item.name)}>{t(selected ? 'Cancel' : 'Book')}</button></div>;
    }))}</div><p role="status" className="cs-booking-status">{t(message)}</p></div><div className="cs-booking-phone" role="img" aria-label={t("Example mobile class booking for a strength class")}><div className="cs-phone-camera" /><div className="cs-phone-header"><Icon name="back" /><b>{t("gym.")}</b><span>•••</span></div><img src={image} width="240" height="180" alt="" loading="lazy" /><div className="cs-phone-class"><strong>{t("Strength")}</strong><span><Icon name="clock" />{t("Today 11:00 – 12:00")}</span><span><Icon name="user" />{t("Studio 1")}</span><span><Icon name="users" />{t("14/20 places")}</span><b className="cs-mini-button">{t("Book now")}</b></div></div></div>;
}
