import { t } from '../marketing-i18n/translate';
import React from 'react';
import { StudioDashboard, StudioTimetable, StudioBookingPreview, StudioMessagesPreview } from '../marketing-solutions/StudioPreviews';
import { Check } from '../marketing-gyms/ProductPreviews';

const sessions = [
    { time: '07:00', name: 'Morning Bootcamp', instructor: 'Sarah Mitchell', booked: 14, capacity: 18 },
    { time: '09:00', name: 'Functional Fit', instructor: 'James Carter', booked: 10, capacity: 14 },
    { time: '11:00', name: 'Strength Lab', instructor: 'Alex Rivera', booked: 8, capacity: 12 },
    { time: '12:30', name: 'Cardio Burn', instructor: 'Priya Shah', booked: 12, capacity: 16 },
    { time: '18:00', name: 'Conditioning', instructor: 'Emma Wilson', booked: 16, capacity: 20 },
    { time: '19:30', name: 'Mobility Recovery', instructor: 'Chris Taylor', booked: 6, capacity: 12 },
];

export function FitnessDashboard() {
    return <StudioDashboard sessions={sessions} content={{
        label: 'Example fitness studio dashboard and mobile class booking', subtitle: 'Your studio at a glance',
        stats: [['Active members', '482', '↑ 12%'], ['Classes today', '6', 'On your timetable'], ['Monthly revenue', '£6,420', '↑ 18%'], ['Bookings this week', '328', '↑ 28%']],
        chartTitle: 'Studio bookings', upcomingTitle: 'Upcoming classes', upcomingCount: 4,
        phone: { title: 'Class booked!', body: 'You’re all set for HIIT Blast', time: 'Tue, 14 May · 07:00–08:00', location: 'FitStudio', instructor: 'Sarah Mitchell', action: 'See you in class' },
    }} />;
}

export function FitnessTimetable() {
    return <StudioTimetable sessions={sessions} content={{
        title: 'Classes', subtitle: 'Tue, 14 May', countLabel: 'scheduled classes', sessionLabel: 'Class',
        description: 'Example class schedule with times, trainers and available places', caption: 'Illustrative class timetable · sample data',
    }} />;
}

export function FitnessBooking({ image }) {
    return <StudioBookingPreview image={image} height={1024} alt={t("A member arriving for a group workout in a bright fitness studio")} confirmation={{
        title: 'Check-in successful!', name: 'Welcome to Morning Bootcamp', time: 'Tue, 14 May · 07:00', message: 'See you in the studio!',
    }} />;
}

export function FitnessMessages({ image }) {
    return <StudioMessagesPreview image={image} alt={t("A smiling fitness studio member checking her class bookings on her phone")} caption={t("Example member messages")} messages={[
        ['bell', 'Workout reminder', 'Your Strength Circuit class starts in 2 hours.'],
        ['calendar', 'New class available', 'Functional Fit — now open for booking!'],
        ['trophy', 'See you again soon', 'Your next great workout is waiting. Book your spot.'],
    ]} />;
}

const plans = [
    { title: 'Monthly Unlimited', price: '£79', period: '/ month', items: ['Unlimited classes', 'Full studio access', 'Member community', 'Monthly membership'] },
    { title: '10 Classes Monthly', price: '£135', period: '/ month', items: ['10 classes each month', 'Any class type', 'Flexible scheduling', 'Monthly membership'] },
    { title: 'Single Class', price: '£16', period: '/ class', items: ['Any class type', 'Pay per visit', 'Book online', 'Ideal for new visitors'] },
];

export function FitnessPlans({ featuresUrl }) {
    return <figure className="studio-plans fs-plans" aria-label={t("Example fitness studio membership prices")}>
        <div className="studio-plans-heading"><strong>{t("Memberships & training passes")}</strong></div>
        <div className="studio-plan-grid">{plans.map(plan => <div className="studio-plan" key={plan.title}>
            <strong className="studio-plan-title">{t(plan.title)}</strong>
            <div className="studio-plan-price">{t(plan.price)}<small>{t(plan.period)}</small></div>
            <ul>{plan.items.map(item => <li key={item}><Check />{t(item)}</li>)}</ul>
            <a className="fs-plan-link" href={`${featuresUrl}#feat-members`} aria-label={t(t("Explore membership tools for :title", { title: t(plan.title) }))}>{t("Explore plan")}</a>
        </div>)}</div>
        <figcaption>{t("Example studio prices. Set your own rates and class allowances.")}</figcaption>
    </figure>;
}
