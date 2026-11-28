import { t } from '../marketing-i18n/translate';
import React from 'react';
import { BookingPhone, StudioDashboard, StudioTimetable, StudioBookingPreview, StudioMessagesPreview, StudioPlansPreview } from '../marketing-solutions/StudioPreviews';

const wellnessConfirmation = { title: 'Session booked!', body: 'You’re all set for Morning Yoga.', time: 'Today · 07:30–08:30', location: 'The Wellness Studio', instructor: 'With Sarah Mitchell', action: 'Enjoy your session' };

export function WellnessPhone() {
    return <BookingPhone content={wellnessConfirmation} />;
}

const sessions = [
    { time: '07:30', name: 'Morning Yoga', instructor: 'Sarah', booked: 12, capacity: 16 },
    { time: '09:00', name: 'Pilates', instructor: 'Emma', booked: 8, capacity: 14 },
    { time: '10:30', name: 'Breathwork', instructor: 'James', booked: 6, capacity: 12 },
    { time: '12:00', name: 'Sound Bath', instructor: 'Priya', booked: 10, capacity: 16 },
    { time: '16:00', name: 'Restorative Yoga', instructor: 'Anna', booked: 4, capacity: 12 },
    { time: '18:00', name: 'Meditation', instructor: 'Daniel', booked: 11, capacity: 18 },
    { time: '19:30', name: 'Yin Yoga', instructor: 'Sophie', booked: 8, capacity: 14 },
];

export function WellnessDashboard() {
    return <StudioDashboard sessions={sessions} content={{
        label: 'Illustrative wellness studio dashboard and session confirmation',
        subtitle: 'Good morning. A little space for your day.',
        stats: [
            ['Active members', '482', 'Your studio community'],
            ['Sessions today', String(sessions.length), 'On the timetable'],
            ['Monthly revenue', '£6,420', 'Memberships & sessions'],
            ['Bookings this week', '186', 'All in one place'],
        ],
        chartTitle: 'Studio bookings', upcomingTitle: 'Upcoming sessions', upcomingCount: 4,
        phone: wellnessConfirmation,
    }} />;
}

export function WellnessTimetable() {
    return <StudioTimetable sessions={sessions} content={{
        title: 'Sessions', subtitle: 'Your team and timetable, connected.', countLabel: 'scheduled sessions', sessionLabel: 'Session',
        description: 'Example wellness timetable showing session times, instructors and booked places', caption: 'Illustrative session timetable · sample data',
    }} />;
}

export function WellnessBookingPreview({ image }) {
    return <StudioBookingPreview image={image} height={2100} alt={t("A woman sitting cross-legged on a yoga mat with her eyes closed")} confirmation={{ title: 'Session booked!', name: 'Morning Yoga', time: 'Today · 07:30', message: 'Make a little time for you.' }} />;
}

export function ClientExperiencePreview({ image }) {
    return <StudioMessagesPreview image={image} alt={t("A woman relaxing on a sofa while holding her smartphone")} caption={t("Example client communications")} messages={[
        ['calendar', 'Session reminder', 'Your Pilates class starts in 2 hours.'],
        ['users', 'A new class to try', 'Restorative Yoga is now on the timetable.'],
        ['bolt', 'Your next visit', 'Find a little space in your week. Book your next session.'],
    ]} />;
}

export function WellnessPlansPreview() {
    return <StudioPlansPreview title={t("Memberships & sessions")} label={t("Illustrative wellness memberships and session prices")} caption={t("Illustrative prices. Set your own rates and class allowances.")} plans={[
        { title: 'Monthly wellness', price: '£79', period: 'per month', items: ['Unlimited studio classes', 'Build a regular routine', 'Monthly membership'] },
        { title: '4 classes a month', price: '£52', period: 'per month', items: ['4 classes each month', 'Make space for yourself', 'Monthly membership'] },
        { title: 'Single session', price: '£16', period: 'per class', items: ['One studio class', 'Drop in when it suits you', 'Pay for each visit'] },
    ]} />;
}
