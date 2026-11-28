import { t } from '../marketing-i18n/translate';
import React, { useEffect, useId, useRef, useState } from 'react';
import { Icon } from './AppIcons';

const classes = [
    { name: 'HIIT', time: '10:00 – 11:00', coach: 'with Emma', image: 'class' },
    { name: 'Strength', time: '11:00 – 12:00', coach: 'with James', image: 'class' },
    { name: 'Yoga', time: '14:00 – 15:00', coach: 'with Maya', image: 'yoga' },
    { name: 'Pilates', time: '17:00 – 18:00', coach: 'with Chloe', image: 'yoga' },
];
const membershipNames = ['Monthly Membership', 'Unlimited Membership', 'Student Membership'];

function StatusBar() {
    return <div className="ba-statusbar"><b>9:41</b><span><Icon name="wifi" /><Icon name="battery" /></span></div>;
}

export function Phone({ title, children, className = '', navigation = false }) {
    return <div className={`ba-phone ${className}`}><span className="ba-phone-notch" aria-hidden="true" /><StatusBar /><div className="ba-phone-screen"><div className="ba-phone-title"><Icon name="back" /><strong>{t(title)}</strong><span /></div>{t(children)}{t(navigation ? <div className="ba-phone-nav"><span className="is-active"><Icon name="home" />{t("Home")}</span><span><Icon name="calendar" />{t("Bookings")}</span><span><Icon name="user" />{t("Profile")}</span></div> : null)}</div></div>;
}

function MiniChart() {
    return <div className="ba-mini-chart" aria-label={t("Example: 12 visits this month")}><div><strong>12</strong><small>{t("visits this month")}</small></div><div className="ba-bars">{[22, 35, 30, 48, 42, 64, 82, 100].map((height, index) => <i key={index} style={{ height: `${height}%` }} />)}</div></div>;
}

function HomeScreen() {
    return <><div className="ba-greeting"><strong>{t("Good morning, Alex")}</strong><small>{t("Ready for your next gym session?")}</small></div><div className="ba-quick-links">{[['calendar', 'Book'], ['card', 'Pay'], ['chart', 'Visits'], ['scan', 'My card']].map(([icon, label]) => <span key={label}><Icon name={icon} />{t(label)}</span>)}</div><div className="ba-next-class"><small>{t("Next class")}</small><strong>{t("HIIT")}</strong><span>{t("Today, 10:00")}</span><span className="ba-screen-link">{t("View bookings")}</span></div><MiniChart /></>;
}

function ClassList({ images, interactive = false, day = 0 }) {
    const [booked, setBooked] = useState([]);
    const choose = name => setBooked(current => current.includes(name) ? current.filter(item => item !== name) : [...current, name]);
    return <div className="ba-class-list">{t(classes.map((item, index) => {
        const key = `${day}-${item.name}`;
        const selected = booked.includes(key);
        return <div className="ba-class-row" key={item.name}><img src={images[item.image]} alt="" width="50" height="50" loading="lazy" className={`ba-class-thumb ba-class-thumb-${index}`} /><div><strong>{t(item.name)}</strong><span>{t(day % 2 ? item.time.replace('10:00', '09:00') : item.time)}</span><small>{t(item.coach)}</small></div>{t(interactive ? <button type="button" aria-pressed={selected} aria-label={t(t(":value0 :name in this preview", { value0: t(selected ? 'Cancel' : 'Book'), name: t(item.name) }))} onClick={() => choose(key)}>{t(selected ? 'Booked ✓' : 'Book')}</button> : <span className="ba-sample-book">{t("Book")}</span>)}</div>;
    }))}<span className="ba-preview-status" aria-live="polite">{t(interactive && booked.some(item => item.startsWith(`${day}-`)) ? 'Example booking saved. Tap Booked to cancel.' : interactive ? 'Try booking a class. This is a preview.' : '')}</span></div>;
}

function DesktopDashboard() {
    return <div className="ba-desktop"><div className="ba-window-top"><i /><i /><i /></div><div className="ba-desktop-body"><aside><strong><Icon name="globe" />{t("Your Gym")}</strong>{[['home', 'Dashboard'], ['calendar', 'Bookings'], ['card', 'Payments'], ['history', 'Visits'], ['scan', 'Gym tools'], ['message', 'Messages'], ['settings', 'Settings']].map(([icon, text], index) => <span className={index === 0 ? 'is-active' : ''} key={text}><Icon name={icon} />{t(text)}</span>)}</aside><div className="ba-desktop-content"><div className="ba-greeting"><strong>{t("Good morning, Alex")}</strong><small>{t("Here’s everything for your gym day.")}</small></div><div className="ba-desktop-stats"><div><small>{t("Next class")}</small><strong>{t("HIIT")}</strong><span>{t("Today, 10:00")}</span><b>{t("View booking")}</b></div><div><small>{t("Membership")}</small><strong>{t("Active")}</strong><span>{t("Unlimited access")}</span><b>{t("Manage")}</b></div></div><MiniChart /></div></div></div>;
}

export function HeroPreview({ images }) {
    return <div className="ba-hero-visual"><div className="ba-hero-art" role="img" aria-label={t("Example of your branded web dashboard, member phone app and class timetable")}><DesktopDashboard /><Phone title={t("Your Gym")} className="ba-hero-home" navigation><HomeScreen /></Phone><Phone title={t("Class timetable")} className="ba-hero-classes"><div className="ba-tiny-tabs"><b>{t("All")}</b><span>{t("Strength")}</span><span>{t("Cardio")}</span><span>{t("Yoga")}</span></div><ClassList images={images} /></Phone></div><div className="ba-platforms">{[['globe', 'Web app', 'Instant access'], ['phone', 'iOS app', 'Monthly add-on'], ['phone', 'Android app', 'Monthly add-on']].map(([icon, title, description]) => <a key={title} href="#native-apps"><Icon name={icon} /><span><strong>{t(title)}</strong><small>{t(description)}</small></span></a>)}</div><p className="ba-example-note">{t("Illustrative screens · try the previews below")}</p></div>;
}

const accountRows = [['user', 'Personal details'], ['shield', 'Membership'], ['card', 'Payments'], ['calendar', 'Bookings'], ['history', 'Visit history'], ['message', 'Support']];

export function AccountPreview({ images }) {
    return <div className="ba-section-preview ba-account-preview" role="img" aria-label={t("Example member profile and active membership")}><Phone title={t("Your account")}><div className="ba-member"><img src={images.member} alt="" width="40" height="40" loading="lazy" /><div><strong>{t("Alex Carter")}</strong><small>{t("Member since June 2025")}</small></div></div><div className="ba-account-rows">{accountRows.map(([icon, label]) => <div key={label}><Icon name={icon} /><span>{t(label)}</span><Icon name="next" /></div>)}</div></Phone><div className="ba-membership-panel"><strong>{t("Membership")}</strong><div className="ba-active-plan"><span>{t("Active")}</span><div><strong>{t("Unlimited Membership")}</strong><b>{t("Active")}</b><small>{t("Renews 1 October")}</small></div></div>{accountRows.slice(0, 3).map(([icon, label]) => <div className="ba-panel-row" key={label}><Icon name={icon} />{t(label)}<Icon name="next" /></div>)}</div></div>;
}

export function BookingPreview({ images }) {
    const [day, setDay] = useState(0);
    return <div className="ba-section-preview ba-booking-preview"><div className="ba-tablet"><strong>{t("Class booking")}</strong><div className="ba-date-picker" role="group" aria-label={t("Choose a day in the class preview")}>{['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'].map((label, index) => <button type="button" key={label} aria-pressed={day === index} onClick={() => setDay(index)}><span>{t(label)}</span><b>{t(14 + index)}</b></button>)}</div><ClassList images={images} interactive day={day} /></div></div>;
}

function ScreenTabs({ items, selected, onSelect, label, prefix }) {
    return <div className="ba-screen-tabs" role="tablist" aria-label={t(label)}>{items.map((item, index) => <button type="button" role="tab" id={`${prefix}-tab-${index}`} aria-controls={`${prefix}-panel`} aria-selected={selected === index} tabIndex={selected === index ? 0 : -1} key={item} onClick={() => onSelect(index)} onKeyDown={event => {
        if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
        event.preventDefault();
        const next = event.key === 'Home' ? 0 : event.key === 'End' ? items.length - 1 : (index + (event.key === 'ArrowRight' ? 1 : -1) + items.length) % items.length;
        onSelect(next);
        event.currentTarget.parentElement.children[next].focus();
    }}>{t(item)}</button>)}</div>;
}

export function PaymentPreview({ samplePrices }) {
    const [tab, setTab] = useState(0);
    const prefix = useId();
    return <div className="ba-section-preview ba-payment-preview"><Phone title={t("Payments")}><ScreenTabs items={['Invoices', 'Payment methods']} selected={tab} onSelect={setTab} label={t("Payment preview")} prefix={prefix} /><div role="tabpanel" id={`${prefix}-panel`} aria-labelledby={`${prefix}-tab-${tab}`} tabIndex={0}>{t(tab === 0 ? <div className="ba-invoice-list">{['September 2026', 'August 2026', 'July 2026', 'June 2026'].map(month => <div key={month}><span><strong>{t(month)}</strong><small>{t(samplePrices[0])}</small></span><b>{t("Paid")}</b></div>)}</div> : <div className="ba-saved-payment"><Icon name="card" /><strong>{t("Visa ending 4242")}</strong><span>{t("Expires 08/2028")}</span><b>{t("Default payment card")}</b><p>{t("Members manage their payment methods here.")}</p></div>)}</div><small className="ba-screen-example">{t("Example account")}</small></Phone></div>;
}

export function VisitsPreview() {
    const [tab, setTab] = useState(0);
    const prefix = useId();
    return <div className="ba-section-preview ba-visits-preview"><Phone title={t("Your gym activity")}><ScreenTabs items={['My visits', 'Progress']} selected={tab} onSelect={setTab} label={t("Activity preview")} prefix={prefix} /><div role="tabpanel" id={`${prefix}-panel`} aria-labelledby={`${prefix}-tab-${tab}`} tabIndex={0}>{t(tab === 0 ? <><div className="ba-visit-total"><Icon name="chart" /><span><b>{t("12 visits")}</b><small>{t("This month")}</small></span><strong>↑ 3</strong></div>{[['Today', '09:42', '1 hr 10 min'], ['Yesterday', '10:15', '55 min'], ['Monday, 14 Sep', '09:30', '1 hr 5 min']].map(([date, time, duration]) => <div className="ba-visit-row" key={date}><span><strong>{t(date)}</strong><small>{t(time)}{t(" · Main entrance")}</small></span><b>{t(duration)}</b></div>)}</> : <><div className="ba-streak"><Icon name="star" /><strong>{t("3 days in a row")}</strong><span>{t("Keep your routine going")}</span></div><MiniChart /><div className="ba-activity-grid" aria-label={t("Example visit calendar")}>{t(Array.from({ length: 28 }, (_, index) => <span className={index % 3 !== 0 ? 'visited' : ''} key={index}>{t(index + 1)}</span>))}</div></>)}</div><small className="ba-screen-example">{t("Example visit history")}</small></Phone></div>;
}

export function JoinPreview({ samplePrices, contactUrl }) {
    const [plan, setPlan] = useState(0);
    const [continued, setContinued] = useState(false);
    const groupName = useId();
    const heading = useRef(null);
    const continueButton = useRef(null);
    const hasInteracted = useRef(false);
    useEffect(() => {
        if (hasInteracted.current) (continued ? heading.current : continueButton.current)?.focus();
    }, [continued]);
    return <div className="ba-section-preview ba-join-preview"><Phone title={t("Join our gym")}>{t(continued ? <div className="ba-join-confirmation"><Icon name="check" /><strong ref={heading} tabIndex={-1}>{t("Your plan is selected")}</strong><span>{t(membershipNames[plan])}</span><p>{t("In your gym’s app, members continue to their details and payment.")}</p><a href={contactUrl}>{t("See it in a demo")}<Icon name="arrow" /></a><button type="button" onClick={() => setContinued(false)}>{t("Back to plans")}</button></div> : <><strong className="ba-join-heading">{t("Choose your membership")}</strong><div className="ba-plan-options" role="radiogroup" aria-label={t("Example memberships")}>{membershipNames.map((name, index) => <label key={name}><Icon name="shield" /><span><strong>{t(name)}</strong><small>{t(samplePrices[index])}{t(" per month")}</small></span><input type="radio" name={groupName} checked={plan === index} onChange={() => setPlan(index)} value={name} /></label>)}</div><button ref={continueButton} className="ba-screen-button" type="button" onClick={() => { hasInteracted.current = true; setContinued(true); }}>{t("Continue")}<Icon name="arrow" /></button><small className="ba-screen-example">{t("Example plans · no payment taken")}</small></>)}</Phone></div>;
}

export function KioskPreview({ image }) {
    return <figure className="ba-kiosk-preview"><img src={image} alt={t("A gym member using their phone to check in at a tablet beside the entrance")} width="1536" height="1024" loading="lazy" /><figcaption><Icon name="scan" /><span><strong>{t("Your Gym")}</strong><small>{t("A familiar welcome, every visit.")}</small></span><span className="ba-kiosk-check"><Icon name="check" /></span></figcaption></figure>;
}
