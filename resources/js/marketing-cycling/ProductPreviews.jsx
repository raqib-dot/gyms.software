import { t } from '../marketing-i18n/translate';
import React from 'react';
import { BookingPhone, StudioDashboard, StudioTimetable, StudioBookingPreview, StudioMessagesPreview, StudioPlansPreview } from '../marketing-solutions/StudioPreviews';

const rideConfirmation = { title: 'Ride booked!', body: 'You’re all set for Power Sprint.', time: 'Today · 12:00–12:45', location: 'Ride Studio', instructor: 'With James Carter', action: 'See you on the bike' };

export function RidePhone() {
    return <BookingPhone content={rideConfirmation} />;
}

const rides = [
    { time: '07:00', name: 'Sunrise Ride', instructor: 'Amy', booked: 22, capacity: 24 },
    { time: '09:00', name: 'Morning Ride', instructor: 'Sarah', booked: 25, capacity: 28 },
    { time: '12:00', name: 'Power Sprint', instructor: 'James', booked: 23, capacity: 28 },
    { time: '17:30', name: 'Climb & Burn', instructor: 'Alex', booked: 16, capacity: 24 },
    { time: '18:30', name: 'Endurance Ride', instructor: 'Emma', booked: 22, capacity: 24 },
    { time: '20:00', name: 'Chill Ride', instructor: 'Chris', booked: 14, capacity: 24 },
];

export function RideDashboard() {
    return <StudioDashboard sessions={rides} content={{
        label: 'Illustrative cycling studio dashboard and ride confirmation',
        subtitle: 'Good morning. Let’s get your studio moving.',
        stats: [
            ['Active riders', '482', 'Your studio community'],
            ['Rides today', String(rides.length), 'On the timetable'],
            ['Monthly revenue', '£6,420', 'Memberships & rides'],
            ['Bookings this week', '328', 'All in one place'],
        ],
        chartTitle: 'Class bookings', upcomingTitle: 'Upcoming rides',
        phone: rideConfirmation,
    }} />;
}

export function RideTimetable() {
    return <StudioTimetable sessions={rides} content={{
        title: 'Classes', subtitle: 'Your studio’s rhythm, all in one place.', countLabel: 'scheduled rides', sessionLabel: 'Ride',
        description: 'Example cycling timetable showing times, rides, instructors and booked places', caption: 'Illustrative ride timetable · sample data',
    }} />;
}

export function RideBookingPreview({ image }) {
    return <StudioBookingPreview image={image} height={934} alt={t("Indoor cycling bikes beside the reception desk in a sunlit studio")} confirmation={{ title: 'Ride booked!', name: 'Power Sprint', time: 'Today · 12:00', message: 'See you on the bike.' }} />;
}

export function RiderExperiencePreview({ image }) {
    return <StudioMessagesPreview image={image} alt={t("Two riders encouraging each other while exercising on stationary bikes")} caption={t("Example rider communications")} messages={[
        ['calendar', 'Ride reminder', 'Your Endurance Ride starts in 2 hours.'],
        ['users', 'A new ride to try', 'Climb & Burn is now on the timetable.'],
        ['bolt', 'Keep your rhythm', 'Ready for another ride? Find your next class.'],
    ]} />;
}

export function RidePlansPreview() {
    return <StudioPlansPreview title={t("Memberships & rides")} label={t("Illustrative cycling membership and single-ride prices")} caption={t("Illustrative prices. Set your own rates and ride allowances.")} plans={[
        { title: 'Monthly unlimited', price: '£79', period: 'per month', items: ['Unlimited studio rides', 'A regular riding routine', 'Monthly membership'] },
        { title: '4 rides a month', price: '£52', period: 'per month', items: ['4 classes each month', 'Make time for your ride', 'Monthly membership'] },
        { title: 'Single ride', price: '£16', period: 'per class', items: ['One studio class', 'Drop in when it suits you', 'Pay for each visit'] },
    ]} />;
}
