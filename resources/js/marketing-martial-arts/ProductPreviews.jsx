import { t } from '../marketing-i18n/translate';
import React, { useId, useState } from 'react';
import { Icon } from '../marketing-home/ProductPreviews';
import { Check, PreviewFrame, Stats } from '../marketing-gyms/ProductPreviews';
import { StudioBookingPreview, StudioMessagesPreview } from '../marketing-solutions/StudioPreviews';

const sessions = [
    { time: '07:00', name: 'Adult BJJ', instructor: 'Mark Wilson', booked: 10, capacity: 16 },
    { time: '09:00', name: 'Kids Karate', instructor: 'Emma Wilson', booked: 12, capacity: 16 },
    { time: '11:00', name: 'Muay Thai', instructor: 'James Carter', booked: 8, capacity: 12 },
    { time: '16:00', name: 'Kids Kickboxing', instructor: 'Priya Shah', booked: 14, capacity: 16 },
    { time: '18:00', name: 'No-Gi BJJ', instructor: 'Daniel Lee', booked: 10, capacity: 14 },
    { time: '19:30', name: 'Sparring', instructor: 'Chris Taylor', booked: 6, capacity: 12 },
];

const laterSessions = [
    { day: 'Sun', time: '09:00', name: 'Family Taekwondo', instructor: 'Emma Wilson', booked: 14, capacity: 20 },
    { day: 'Sun', time: '11:00', name: 'Open Mat', instructor: 'Mark Wilson', booked: 9, capacity: 16 },
    { day: 'Sun', time: '14:00', name: 'Self-Defence Workshop', instructor: 'Priya Shah', booked: 11, capacity: 14 },
];

const allSessions = [...sessions, ...laterSessions,
    { day: 'Mon', time: '07:00', name: 'Advanced BJJ', instructor: 'Daniel Lee', booked: 8, capacity: 12 },
    { day: 'Mon', time: '18:30', name: 'Competition Team', instructor: 'James Carter', booked: 10, capacity: 12 },
];

function BookingChart() {
    const [period, setPeriod] = useState('week');
    const gradientId = useId();
    const line = period === 'week'
        ? 'M0 91 25 81 50 68 75 70 100 57 125 55 150 37 175 41 200 37 225 42 250 48 275 32 300 35 322 28 345 18'
        : 'M0 96 25 86 50 90 75 77 100 62 125 67 150 48 175 50 200 38 225 45 250 29 275 32 300 14 322 18 345 5';

    return <div className="bx-chart">
        <div className="bx-preview-heading"><strong>{t("Class bookings")}</strong><select value={period} onChange={event => setPeriod(event.target.value)} aria-label={t("Booking chart period")}><option value="week">{t("Last 7 days")}</option><option value="month">{t("Last 30 days")}</option></select></div>
        <svg viewBox="0 0 345 108" preserveAspectRatio="none" role="img" aria-label={t(t("Illustrative class bookings over the :value0 days", { value0: t(period === 'week' ? 'last 7' : 'last 30') }))}>
            <defs><linearGradient id={gradientId} x1="0" y1="0" x2="0" y2="1"><stop stopColor="#2285ff" stopOpacity=".27" /><stop offset="1" stopColor="#2285ff" stopOpacity="0" /></linearGradient></defs>
            {[25, 60, 95].map(y => <path key={y} d={`M0 ${y}H345`} stroke="#edf3fb" />)}
            <path d={`${line}V108H0Z`} fill={`url(#${gradientId})`} /><path d={line} fill="none" stroke="#3488ff" strokeWidth="2.5" strokeLinejoin="round" strokeLinecap="round" />
        </svg>
        <div className="bx-chart-axis">{(period === 'week' ? ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] : ['1 May', '5 May', '10 May', '15 May', '20 May', '25 May', '30 May']).map(day => <span key={day}>{t(day)}</span>)}</div>
    </div>;
}

function BookingPhone({ featuresUrl }) {
    return <div className="ig-phone bx-phone" aria-label={t("Example mobile martial arts class confirmation")}>
        <div className="ig-phone-island" aria-hidden="true" />
        <div className="ig-phone-top" aria-hidden="true"><span>9:41</span><span>••• ▰</span></div>
        <div className="bx-phone-success"><Check large /></div>
        <strong>{t("Class booked!")}</strong><p>{t("You’re all set for")}<br />{t("Adult BJJ")}</p>
        <div className="bx-phone-details">
            <span><Icon name="calendar" />{t("Thu, 14 May")}</span><span><Icon name="clock" />18:00 – 19:00</span>
            <span><Icon name="pin" />{t("Main Studio")}</span><span><Icon name="users" />{t("Coach: Mark Wilson")}</span>
        </div>
        <a className="ig-phone-action" href={`${featuresUrl}#feat-website`} aria-label={t("Explore the member app")}>{t("View in app")}</a>
        <div className="ig-phone-nav" aria-hidden="true">{[['screen', 'Home'], ['calendar', 'Bookings'], ['users', 'Profile']].map(([icon, label]) => <span key={label}><Icon name={icon} /><small>{t(label)}</small></span>)}</div>
    </div>;
}

export function MartialArtsDashboard({ featuresUrl }) {
    return <figure className="ig-hero-visual bx-dashboard">
        <PreviewFrame title={t("Dashboard")} className="ig-dashboard-preview">
            <Stats items={[
                ['Active members', '248', '↑ 12%'], ['Classes today', '18', '↑ 28%'],
                ['Monthly revenue', '£5,960', '↑ 16%'], ['Bookings this week', '192', '↑ 24%'],
            ]} />
            <BookingChart />
            <div className="bx-upcoming">
                <div className="bx-preview-heading"><strong>{t("Upcoming classes")}</strong><a href="#operations">{t("View all →")}</a></div>
                {sessions.slice(0, 4).map((session, index) => <div className="bx-upcoming-row" key={session.time}>
                    <span className={`bx-mini-avatar bx-avatar-${index}`} aria-hidden="true">{t(session.instructor[0])}</span>
                    <span>{t(session.time)}</span><strong>{t(session.name)}</strong><span className="bx-instructor">{t(session.instructor)}</span><span className="bx-spots">{t(session.booked)} / {t(session.capacity)}</span>
                </div>)}
            </div>
        </PreviewFrame>
        <BookingPhone featuresUrl={featuresUrl} />
        <figcaption>{t("Illustrative product preview · sample data")}</figcaption>
    </figure>;
}

export function MartialArtsTimetable() {
    const [filter, setFilter] = useState('Today');
    const visibleSessions = filter === 'Today' ? sessions : filter === 'This week' ? [...sessions, ...laterSessions] : allSessions;

    return <figure className="bx-timetable">
        <PreviewFrame title={t("Classes")} className="bx-schedule-preview">
            <div className="bx-timetable-toolbar">
                <div className="bx-filters" role="group" aria-label={t("Class schedule period")}>{['Today', 'This week', 'All classes'].map(label => <button type="button" key={label} aria-pressed={filter === label} onClick={() => setFilter(label)}>{t(label)}</button>)}</div>
                <span>{t(filter === 'Today' ? 'Thu, 14 May' : filter === 'This week' ? '11 – 17 May' : 'All dates')}</span>
            </div>
            <div className="bx-table-scroll" tabIndex="0" role="region" aria-label={t("Example martial arts class schedule")}>
                <table className="bx-session-table">
                    <caption className="sr-only">{t("Example martial arts classes, instructors and booked places")}</caption>
                    <thead><tr><th scope="col">{t("Time")}</th><th scope="col">{t("Class")}</th><th scope="col">{t("Instructor")}</th><th scope="col">{t("Spots")}</th></tr></thead>
                    <tbody>{visibleSessions.map(session => <tr key={`${session.day || 'Thu'}-${session.time}`}><th scope="row">{t(filter !== 'Today' ? <small>{t(session.day || 'Thu')} </small> : null)}{t(session.time)}</th><td>{t(session.name)}</td><td>{t(session.instructor)}</td><td className="bx-spots">{t(session.booked)} / {t(session.capacity)}</td></tr>)}</tbody>
                </table>
            </div>
            <span className="sr-only" aria-live="polite">{t(visibleSessions.length)}{t(" classes shown")}</span>
        </PreviewFrame>
        <figcaption>{t("Explore a sample martial arts academy timetable")}</figcaption>
    </figure>;
}

export function MartialArtsBooking({ image }) {
    return <StudioBookingPreview image={image} height={1024} alt={t("A martial arts instructor welcoming a young student in a bright dojo")} confirmation={{
        title: 'Check-in successful!', name: 'Welcome back, Noah Carter', time: 'Kids Karate · 09:00', message: 'See you on the mats! 🥋',
    }} />;
}

export function MartialArtsMessages({ image }) {
    return <StudioMessagesPreview image={image} alt={t("A martial artist practising a controlled punch in a modern dojo")} caption={t("Example student notifications")} messages={[
        ['bell', 'Grading reminder', 'Kids BJJ grading in 2 weeks'],
        ['calendar', 'New class available', 'Women’s Self-Defence now open for booking'],
        ['trophy', 'Milestone achieved', 'You’ve reached Yellow Belt! Keep it up!'],
    ]} />;
}

const plans = [
    { title: 'Monthly Unlimited', price: '£79', period: '/ month', items: ['Unlimited classes', 'All martial arts styles', 'Member discounts', 'Cancel anytime'] },
    { title: '10 Class Pack', price: '£135', period: '/ 10 classes', items: ['Valid for 3 months', 'Any class type', 'Great value', 'Track your progress'] },
    { title: 'Single Class', price: '£18', period: '/ class', items: ['Any class', 'No commitment', 'Book instantly', 'All class types'] },
];

export function MartialArtsPlans({ featuresUrl }) {
    return <figure className="bx-plans" aria-label={t("Example martial arts academy membership prices")}>
        <div className="bx-preview-heading"><strong>{t("Memberships & training packages")}</strong></div>
        <div className="bx-plan-grid">{plans.map(plan => <div className="bx-plan" key={plan.title}>
            <strong className="bx-plan-title">{t(plan.title)}</strong><div className="bx-plan-price">{t(plan.price)}<small>{t(plan.period)}</small></div>
            <ul>{plan.items.map(item => <li key={item}><Check />{t(item)}</li>)}</ul>
            <a className="bx-plan-link" href={`${featuresUrl}#feat-members`} aria-label={t(t("Explore membership tools for :title", { title: t(plan.title) }))}>{t("Choose plan")}</a>
        </div>)}</div>
        <figcaption>{t("Example academy prices. Set your own plans, prices and class allowances.")}</figcaption>
    </figure>;
}
