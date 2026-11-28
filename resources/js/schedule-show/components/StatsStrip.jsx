import React from 'react';
import { ArrowRight, ClipboardCheck, MapPin, TrendingUp, UserRound, Users, UsersRound } from 'lucide-react';
import { IconTile, fmtPercent } from './bits';

export default function StatsStrip({ trainer, isSubstitute, location, stats, urls }) {
    const tiles = [
        {
            key: 'trainer',
            icon: UserRound,
            tone: 'blue',
            label: 'Trainer',
            value: trainer?.name ?? 'Unassigned',
            sub: trainer
                ? (
                    <a href={urls.trainers}>
                        View profile
                        <ArrowRight size={11} aria-hidden="true" />
                    </a>
                )
                : null,
        },
        {
            key: 'location',
            icon: MapPin,
            tone: 'blue',
            label: 'Location',
            value: location || 'Not set',
            sub: null,
        },
        {
            key: 'capacity',
            icon: Users,
            tone: 'purple',
            label: 'Capacity',
            value: stats.capacity,
            sub: 'Spots',
        },
        {
            key: 'booked',
            icon: ClipboardCheck,
            tone: 'green',
            label: 'Booked',
            value: stats.booked,
            sub: fmtPercent(stats.bookedPercent),
        },
        {
            key: 'waitlist',
            icon: UsersRound,
            tone: 'orange',
            label: 'Waitlist',
            value: stats.waitlisted,
            sub: 'Members',
        },
        {
            key: 'attendance',
            icon: TrendingUp,
            tone: 'blue',
            label: 'Attendance',
            value: `${stats.checkedIn} / ${stats.booked}`,
            sub: stats.attendancePercent === null ? 'No check-ins yet' : `${stats.attendancePercent}% checked in`,
        },
    ];

    if (isSubstitute && trainer) {
        tiles[0].sub = 'Substitute trainer';
    }

    return (
        <section className="ssd-stat-strip" aria-label="Session stats">
            {tiles.map((tile) => (
                <div key={tile.key} className="ssd-stat">
                    <IconTile icon={tile.icon} tone={tile.tone} />
                    <div style={{ minWidth: 0 }}>
                        <div className="ssd-stat-label">{tile.label}</div>
                        <div className="ssd-stat-value">{tile.value}</div>
                        {tile.sub != null && <div className="ssd-stat-sub">{tile.sub}</div>}
                    </div>
                </div>
            ))}
        </section>
    );
}
