import { t } from '../marketing-i18n/translate';
import React, { useId, useState } from 'react';
import { Icon } from '../marketing-home/ProductPreviews';
import { Check, PreviewFrame, Stats } from '../marketing-gyms/ProductPreviews';
import { StudioBookingPreview, StudioMessagesPreview } from '../marketing-solutions/StudioPreviews';

const sessions = [
    { time: '08:00', name: 'Mat Pilates', instructor: 'Sarah Mitchell', booked: 12, capacity: 16 },
    { time: '09:00', name: 'Reformer Pilates', instructor: 'Emma Wilson', booked: 8, capacity: 12 },
    { time: '10:00', name: 'Beginners Pilates', instructor: 'James Carter', booked: 6, capacity: 12 },
    { time: '12:00', name: 'Core & Stretch', instructor: 'Priya Shah', booked: 10, capacity: 14 },
    { time: '17:00', name: 'Reformer Pilates', instructor: 'Anna Roberts', booked: 4, capacity: 12 },
    { time: '18:00', name: 'Mat Pilates', instructor: 'Daniel Lee', booked: 11, capacity: 16 },
    { time: '19:00', name: 'Restorative Pilates', instructor: 'Sophie Green', booked: 8, capacity: 14 },
];
const laterSessions = [
    { day: 'Wed', time: '09:00', name: 'Reformer Flow', instructor: 'Sarah Mitchell', booked: 7, capacity: 12 },
    { day: 'Thu', time: '10:00', name: 'Pregnancy Pilates', instructor: 'Emma Wilson', booked: 5, capacity: 10 },
    { day: 'Fri', time: '12:00', name: 'Core & Stretch', instructor: 'Priya Shah', booked: 9, capacity: 14 },
];
const allSessions = [...sessions, ...laterSessions,
    { day: 'Mon', time: '08:00', name: 'Morning Mobility', instructor: 'Anna Roberts', booked: 6, capacity: 14 },
    { day: 'Mon', time: '18:00', name: 'Reformer Foundations', instructor: 'James Carter', booked: 8, capacity: 12 },
];

function BookingChart() {
    const [period, setPeriod] = useState('week');
    const gradientId = useId();
    const line = period === 'week'
        ? 'M0 81 32 70 63 73 94 54 125 66 156 52 188 54 220 30 251 53 282 37 313 35 345 18'
        : 'M0 91 32 85 63 63 94 73 125 59 156 40 188 46 220 28 251 34 282 18 313 23 345 5';
    return <div className="pl-chart">
        <div className="pl-preview-heading"><strong>{t("Class bookings")}</strong><select value={period} onChange={event => setPeriod(event.target.value)} aria-label={t("Booking chart period")}><option value="week">{t("Last 7 days")}</option><option value="month">{t("Last 30 days")}</option></select></div>
        <svg viewBox="0 0 345 108" preserveAspectRatio="none" role="img" aria-label={t(t("Illustrative class bookings over the :value0 days", { value0: t(period === 'week' ? 'last 7' : 'last 30') }))}>
            <defs><linearGradient id={gradientId} x1="0" y1="0" x2="0" y2="1"><stop stopColor="#2285ff" stopOpacity=".27" /><stop offset="1" stopColor="#2285ff" stopOpacity="0" /></linearGradient></defs>
            {[25, 60, 95].map(y => <path key={y} d={`M0 ${y}H345`} stroke="#edf3fb" />)}
            <path d={`${line}V108H0Z`} fill={`url(#${gradientId})`} /><path d={line} fill="none" stroke="#3488ff" strokeWidth="2.5" strokeLinejoin="round" strokeLinecap="round" />
        </svg>
        <div className="pl-chart-axis">{(period === 'week' ? ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] : ['1 May', '5 May', '10 May', '15 May', '20 May', '25 May', '30 May']).map(day => <span key={day}>{t(day)}</span>)}</div>
    </div>;
}

function BookingPhone() {
    return <div className="ig-phone pl-phone" aria-label={t("Example mobile class confirmation")}>
        <div className="ig-phone-island" aria-hidden="true" />
        <div className="ig-phone-top" aria-hidden="true"><span>9:41</span><span>••• ▰</span></div>
        <div className="pl-phone-success"><Check large /></div>
        <strong>{t("Class booked!")}</strong><p>{t("You’re all set for")}<br />{t("Reformer Pilates")}</p>
        <div className="pl-phone-details">
            <span><Icon name="calendar" />{t("Tue, 14 May")}</span><span><Icon name="clock" />10:00 – 11:00</span>
            <span><Icon name="pin" />{t("The Pilates Room")}</span><span><Icon name="users" />{t("Sarah Mitchell")}</span>
        </div>
        <a className="ig-phone-action" href="#bookings">{t("View booking")}<Icon name="arrow" /></a>
        <div className="ig-phone-nav" aria-hidden="true">{[['screen', 'Home'], ['calendar', 'Bookings'], ['users', 'Profile']].map(([icon, label]) => <span key={label}><Icon name={icon} /><small>{t(label)}</small></span>)}</div>
    </div>;
}

export function PilatesDashboard() {
    return <figure className="ig-hero-visual pl-dashboard">
        <PreviewFrame title={t("Dashboard")} subtitle={t("Good morning, Alex ☀")} className="ig-dashboard-preview">
            <Stats items={[
                ['Active members', '264', '↑ +12%'], ['Classes today', '14', '↑ +8%'],
                ['Monthly revenue', '£6,420', '↑ +18%'], ['Bookings this week', '192', '↑ +28%'],
            ]} />
            <BookingChart />
            <div className="pl-upcoming">
                <div className="pl-preview-heading"><strong>{t("Upcoming classes")}</strong><a href="#operations">{t("View all →")}</a></div>
                {sessions.slice(0, 4).map((session, index) => <div className="pl-upcoming-row" key={session.time}>
                    <span className={`pl-mini-avatar pl-avatar-${index}`} aria-hidden="true">{t(session.instructor[0])}</span>
                    <span>{t(session.time)}</span><strong>{t(session.name)}</strong><span className="pl-instructor">{t(session.instructor)}</span><span className="pl-spots">{t(session.booked)} / {t(session.capacity)}</span>
                </div>)}
            </div>
        </PreviewFrame>
        <BookingPhone />
        <figcaption>{t("Illustrative product preview · sample data")}</figcaption>
    </figure>;
}

export function PilatesTimetable() {
    const [filter, setFilter] = useState('Today');
    const visibleSessions = filter === 'Today' ? sessions : filter === 'This week' ? [...sessions, ...laterSessions] : allSessions;
    return <figure className="pl-timetable">
        <PreviewFrame title={t("Classes")} className="pl-schedule-preview">
            <div className="pl-timetable-toolbar">
                <div className="pl-filters" role="group" aria-label={t("Class schedule period")}>{['Today', 'This week', 'All classes'].map(label => <button type="button" key={label} aria-pressed={filter === label} onClick={() => setFilter(label)}>{t(label)}</button>)}</div>
                <span>{t(filter === 'Today' ? 'Tue, 14 May' : filter === 'This week' ? '13 – 19 May' : 'All dates')}</span>
            </div>
            <div className="pl-table-scroll" tabIndex="0" role="region" aria-label={t("Example Pilates class schedule")}>
                <table className="pl-session-table">
                    <caption className="sr-only">{t("Example Pilates classes, instructors and booked places")}</caption>
                    <thead><tr><th scope="col">{t("Time")}</th><th scope="col">{t("Class")}</th><th scope="col">{t("Instructor")}</th><th scope="col">{t("Spots")}</th></tr></thead>
                    <tbody>{visibleSessions.map(session => <tr key={`${session.day || 'Tue'}-${session.time}`}><th scope="row">{t(filter !== 'Today' ? <small>{t(session.day || 'Tue')} </small> : null)}{t(session.time)}</th><td>{t(session.name)}</td><td>{t(session.instructor)}</td><td className="pl-spots">{t(session.booked)} / {t(session.capacity)}</td></tr>)}</tbody>
                </table>
            </div>
            <span className="sr-only" aria-live="polite">{t(visibleSessions.length)}{t(" classes shown")}</span>
        </PreviewFrame>
        <figcaption>{t("Explore a sample studio timetable")}</figcaption>
    </figure>;
}

export function PilatesBooking({ image }) {
    return <StudioBookingPreview image={image} height={1024} alt={t("A woman stretching on a Reformer in a bright Pilates studio")} confirmation={{
        title: 'Check-in successful!', name: 'Welcome back, Emily Carter', time: 'Tue, 14 May · 10:00', message: 'Enjoy your class! 🙌',
    }} />;
}

export function PilatesMessages({ image }) {
    return <StudioMessagesPreview image={image} alt={t("A Pilates client smiling as she checks her next class on her phone")} caption={t("Example client notifications")} messages={[
        ['bell', 'Session reminder', 'Reformer Pilates starts in 2 hours.'],
        ['calendar', 'New class available', 'Pregnancy Pilates. Now open for booking!'],
        ['trophy', 'Milestone achieved', 'You’ve attended 10 classes this month! Keep it up!'],
    ]} />;
}

const plans = [
    { title: 'Monthly Unlimited', price: '£79', period: '/ month', items: ['Unlimited classes', 'Mat & Reformer', 'All studio locations', 'Cancel anytime'] },
    { title: '5 Class Pack', price: '£85', period: '/ 5 classes', items: ['Valid for 3 months', 'Any class type', 'Flexible scheduling', 'Great value'] },
    { title: 'Single Class', price: '£18', period: '/ class', items: ['Mat or Reformer', 'Valid for 1 month', 'No commitment', 'Book instantly'] },
];

export function PilatesPlans({ featuresUrl }) {
    return <figure className="pl-plans" aria-label={t("Example Pilates studio membership prices")}>
        <div className="pl-preview-heading"><strong>{t("Memberships & class passes")}</strong><a href={`${featuresUrl}#feat-members`}>{t("View all →")}</a></div>
        <div className="pl-plan-grid">{plans.map(plan => <div className="pl-plan" key={plan.title}>
            <strong className="pl-plan-title">{t(plan.title)}</strong><div className="pl-plan-price">{t(plan.price)}<small>{t(plan.period)}</small></div>
            <ul>{plan.items.map(item => <li key={item}><Check />{t(item)}</li>)}</ul>
            <a className="pl-plan-link" href={`${featuresUrl}#feat-members`} aria-label={t(t("Explore membership tools for :title", { title: t(plan.title) }))}>{t("Choose plan")}</a>
        </div>)}</div>
        <figcaption>{t("Example studio prices. Set your own plans, prices and class allowances.")}</figcaption>
    </figure>;
}
