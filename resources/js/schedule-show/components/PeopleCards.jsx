import React, { useState } from 'react';
import { UserRound, UsersRound } from 'lucide-react';
import { Avatar } from './bits';

const PREVIEW_COUNT = 5;

function PersonRow({ person, statusLabel, statusTone, checkedIn }) {
    return (
        <div className="ssd-person-row">
            <Avatar person={person} />
            <div className="ssd-person-main">
                <div className="ssd-person-name">{person?.name ?? 'Member removed'}</div>
                <div className="ssd-person-sub">
                    <span data-tone={statusTone}>{statusLabel}</span>
                    {checkedIn && (
                        <>
                            <span className="ssd-sub-dot" aria-hidden="true" />
                            <span data-tone="green">Checked in</span>
                        </>
                    )}
                </div>
            </div>
        </div>
    );
}

function PeopleCard({ icon: Icon, title, rows, emptyText, moreLabel }) {
    const [expanded, setExpanded] = useState(false);
    const visible = expanded ? rows : rows.slice(0, PREVIEW_COUNT);
    const hidden = rows.length - visible.length;

    return (
        <section className="ssd-card">
            <div className="ssd-card-head">
                <h2>
                    <Icon size={16} aria-hidden="true" />
                    {title} <span className="ssd-card-count">({rows.length})</span>
                </h2>
                {rows.length > PREVIEW_COUNT && (
                    <button type="button" className="ssd-link" onClick={() => setExpanded((value) => !value)}>
                        {expanded ? 'Show fewer' : 'View all'}
                    </button>
                )}
            </div>
            <div className="ssd-card-body">
                {rows.length === 0 ? (
                    <p className="ssd-empty-note">{emptyText}</p>
                ) : (
                    <div className="ssd-people">
                        {visible.map((row) => <PersonRow key={row.id} {...row} />)}
                        {hidden > 0 && <div className="ssd-more-note">+{hidden} {moreLabel}</div>}
                    </div>
                )}
            </div>
        </section>
    );
}

export function SubscribersCard({ bookings }) {
    const rows = bookings
        .filter((booking) => ['confirmed', 'attended', 'waitlisted'].includes(booking.status))
        .map((booking) => ({
            id: booking.id,
            person: booking.member,
            statusLabel: booking.statusLabel,
            statusTone: booking.statusTone,
            checkedIn: booking.checkedIn,
        }));

    return (
        <PeopleCard
            icon={UserRound}
            title="Subscribers"
            rows={rows}
            emptyText="No members are subscribed to this session."
            moreLabel="more members"
        />
    );
}

export function WaitlistCard({ bookings }) {
    const rows = bookings
        .filter((booking) => booking.status === 'waitlisted')
        .map((booking) => ({
            id: booking.id,
            person: booking.member,
            statusLabel: booking.waitlistPosition ? `Waitlisted #${booking.waitlistPosition}` : 'Waitlisted',
            statusTone: 'amber',
            checkedIn: false,
        }));

    return (
        <PeopleCard
            icon={UsersRound}
            title="Waitlist"
            rows={rows}
            emptyText="The waitlist is empty."
            moreLabel="more members"
        />
    );
}
