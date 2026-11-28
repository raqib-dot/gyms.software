import { t } from '../marketing-i18n/translate';
import React from 'react';
import { Icon } from '../marketing-home/ProductPreviews';
import { Check, Tile, PreviewFrame, Stats, GrowthChart } from '../marketing-gyms/ProductPreviews';

const classes = [
    { time: '08:00', name: 'Morning Flow', instructor: 'Sarah', booked: 18, capacity: 20 },
    { time: '10:00', name: 'Vinyasa', instructor: 'James', booked: 16, capacity: 22 },
    { time: '12:00', name: 'Yin Yoga', instructor: 'Priya', booked: 14, capacity: 16 },
    { time: '17:00', name: 'Power Yoga', instructor: 'Alex', booked: 20, capacity: 24 },
    { time: '18:30', name: 'Restorative', instructor: 'Emma', booked: 12, capacity: 18 },
];

export function BookingPhone() {
    return <div className="ig-phone ys-phone" aria-hidden="true">
        <div className="ig-phone-island" />
        <div className="ig-phone-top"><span>9:41</span><span>••• ▰</span></div>
        <span className="ig-phone-brand">{"gym"}<span>{".software"}</span></span>
        <div className="ys-phone-success"><Check large /></div>
        <strong>{t("Class booking")}<br />{t("confirmed")}</strong>
        <small>{t("Your space on the mat is ready.")}</small>
        <div className="ys-phone-class"><Icon name="calendar" /><strong>{t("Vinyasa Flow")}</strong><span>{t("Today · 10:00")}</span><span>{t("Studio One · with James")}</span></div>
        <span className="ig-phone-action">{t("Booking confirmed")}</span>
        <div className="ig-phone-nav"><Icon name="screen" /><Icon name="calendar" /><Icon name="users" /></div>
    </div>;
}

export function StudioDashboard() {
    return <figure className="ig-hero-visual ys-dashboard" aria-label={t("Illustrative yoga studio dashboard and class booking confirmation")}>
        <PreviewFrame title={t("Dashboard")} subtitle={t("Good morning. A little space for your day.")} className="ig-dashboard-preview">
            <Stats items={[
                ['Active members', '284', 'Your studio community'],
                ['Classes today', '5', 'Ready for the day'],
                ['Monthly revenue', '£6,420', 'Memberships & classes'],
                ['Bookings this week', '342', 'All in one place'],
            ]} />
            <GrowthChart title={t("Class bookings")} />
            <div className="ys-upcoming"><strong>{t("Upcoming classes")}</strong>{classes.slice(0, 3).map(session => <div className="ys-upcoming-row" key={session.name}>
                <span className="ig-member-avatar">{t(session.instructor.slice(0, 1))}</span>
                <span className="ys-class-name"><strong>{t(session.name)}</strong><small>{t("Today · ")}{t(session.time)}</small></span>
                <span className="ys-booked">{t(session.booked)}/{t(session.capacity)}</span>
                <meter min="0" max={session.capacity} value={session.booked} aria-label={t(t(":name: :booked of :capacity places booked", { name: t(session.name), booked: t(session.booked), capacity: t(session.capacity) }))} />
            </div>)}</div>
        </PreviewFrame>
        <BookingPhone />
        <figcaption>{t("Illustrative product preview · sample data")}</figcaption>
    </figure>;
}

export function TimetablePreview() {
    return <figure className="ig-members-visual ys-timetable">
        <PreviewFrame title={t("Classes")} subtitle={t("Your studio timetable, in one place.")}>
            <div className="ys-timetable-toolbar"><span className="ys-today">{t("Today")}</span><span>{t("5 scheduled classes")}</span></div>
            <table className="ys-class-table">
                <caption className="sr-only">{t("Example yoga studio timetable showing class times, instructors and booked places")}</caption>
                <thead><tr><th scope="col">{t("Time")}</th><th scope="col">{t("Class")}</th><th scope="col">{t("Instructor")}</th><th scope="col">{t("Booked")}</th></tr></thead>
                <tbody>{classes.map(session => <tr key={session.time}><th scope="row">{t(session.time)}</th><td>{t(session.name)}</td><td>{t(session.instructor)}</td><td><span className="ys-capacity">{t(session.booked)}/{t(session.capacity)}</span></td></tr>)}</tbody>
            </table>
            <div className="ys-timetable-note"><Check /><span>{t("Your team and timetable, connected.")}</span></div>
        </PreviewFrame>
        <figcaption>{t("Illustrative timetable · sample data")}</figcaption>
    </figure>;
}

export function BookingPreview({ image }) {
    return <figure className="ig-photo ys-booking-photo">
        <img src={image} alt={t("A woman checking her phone while holding a rolled yoga mat")} width="1400" height="2100" loading="lazy" decoding="async" />
        <div className="ig-checkin-card ys-booking-card"><Check large /><strong>{t("Class booked!")}</strong><span>{t("Vinyasa Flow")}</span><span>{t("Today · 10:00")}</span><span className="ys-mat-message">{t("See you on the mat.")}</span><small>{t("Example booking confirmation")}</small></div>
    </figure>;
}

export function CommunityPreview({ image }) {
    const messages = [
        ['calendar', 'Class reminder', 'Gentle Yoga starts in 2 hours. See you soon!'],
        ['users', 'Something new to try', 'Our new beginner class is on the timetable.'],
        ['diamond', 'Your next visit', 'Find a membership that fits your practice.'],
    ];
    return <figure className="ig-photo ys-community-photo">
        <img src={image} alt={t("Three members talking together on yoga mats")} width="1400" height="933" loading="lazy" decoding="async" />
        <div className="ig-notifications">{messages.map(([icon, title, body]) => <div className="ig-notification" key={title}><Tile name={icon} /><div><strong>{t(title)}</strong><span>{t(body)}</span></div></div>)}<span className="ig-photo-caption">{t("Example member communications")}</span></div>
    </figure>;
}

export function MembershipPreview({ image }) {
    const offers = [
        ['Monthly membership', 'Unlimited classes', '£65', '/ month'],
        ['4 classes a month', 'A regular space to practise', '£40', '/ month'],
        ['Single class', 'Drop in when it suits you', '£14', '/ class'],
    ];
    return <figure className="ig-photo ys-membership-photo">
        <img src={image} alt={t("Rolled yoga mats and folded blankets arranged on a studio shelf")} width="1400" height="933" loading="lazy" decoding="async" />
        <div className="ys-membership-card">
            <span className="ys-sample-label">{t("Example member options")}</span>
            <strong>{t("A plan for every practice.")}</strong>
            <div className="ys-offers">{offers.map(([title, description, price, period], index) => <div className={`ys-offer${index === 0 ? ' ys-offer-featured' : ''}`} key={title}><span className="ys-offer-dot" aria-hidden="true" /><span className="ys-offer-copy"><strong>{t(title)}</strong><small>{t(description)}</small></span><span className="ys-offer-price"><strong>{t(price)}</strong><small>{t(period)}</small></span></div>)}</div>
            <span className="ys-pricing-note">{t("Illustrative prices. Set your own studio rates.")}</span>
        </div>
    </figure>;
}
