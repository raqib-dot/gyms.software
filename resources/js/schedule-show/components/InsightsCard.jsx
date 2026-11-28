import React from 'react';
import { fmtPercent } from './bits';

export default function InsightsCard({ stats }) {
    const tiles = [
        {
            key: 'confirmed',
            tone: 'green',
            label: 'Confirmed',
            value: stats.booked,
            sub: fmtPercent(stats.bookedPercent),
        },
        {
            key: 'waitlisted',
            tone: 'amber',
            label: 'Waitlisted',
            value: stats.waitlisted,
            sub: fmtPercent(stats.waitlistedPercent),
        },
        {
            key: 'checkedIn',
            tone: 'blue',
            label: 'Checked in',
            value: stats.checkedIn,
            sub: stats.attendancePercent === null ? 'of confirmed' : `${stats.attendancePercent}% of confirmed`,
        },
        {
            key: 'available',
            tone: 'gray',
            label: 'Available spots',
            value: stats.available,
            sub: fmtPercent(stats.availablePercent),
        },
    ];

    return (
        <section className="ssd-card">
            <div className="ssd-card-head">
                <h2>Bookings insights</h2>
            </div>
            <div className="ssd-card-body">
                <div className="ssd-insights">
                    {tiles.map((tile) => (
                        <div key={tile.key} className="ssd-insight" data-tone={tile.tone}>
                            <div className="ssd-insight-label">{tile.label}</div>
                            <div className="ssd-insight-value">{tile.value}</div>
                            <div className="ssd-insight-sub">{tile.sub}</div>
                        </div>
                    ))}
                </div>
            </div>
        </section>
    );
}
