import React from 'react';
import { CalendarDays, Clock, Mail, UserRound } from 'lucide-react';

import { Avatar, Rating, Specialties, StatusPill, WeekStrip } from './TrainerBits';

export default function TrainerCard({ trainer, onOpen }) {
    const { stats } = trainer;

    return (
        <article className="trn-card">
            <header className="trn-card-head">
                <Avatar trainer={trainer} />
                <div className="trn-card-who">
                    <button type="button" className="trn-card-name" onClick={() => onOpen(trainer)}>
                        {trainer.name}
                    </button>
                    <span className="trn-card-email">{trainer.email ?? 'No email address'}</span>
                </div>
                <StatusPill status={trainer.status} />
            </header>

            <div className="trn-card-tags">
                <Specialties items={trainer.specialties} />
            </div>

            <div className="trn-card-stats">
                <div>
                    <span className="trn-stat-value">{stats.upcoming}</span>
                    <span className="trn-stat-label">Upcoming</span>
                </div>
                <div>
                    <span className="trn-stat-value">{stats.this_week}</span>
                    <span className="trn-stat-label">This week</span>
                </div>
                <div>
                    <span className="trn-stat-value">{stats.members}</span>
                    <span className="trn-stat-label">Members</span>
                </div>
                <div>
                    <span className="trn-stat-value"><Rating rating={trainer.rating} /></span>
                    <span className="trn-stat-label">Rating</span>
                </div>
            </div>

            <p className="trn-card-next">
                <Clock size={13} aria-hidden="true" />
                {trainer.next
                    ? <span>Next: <strong>{trainer.next.name}</strong> · {trainer.next.when}</span>
                    : <span className="trn-faint">Nothing booked in</span>}
            </p>

            <WeekStrip days={trainer.week} />

            <footer className="trn-card-actions">
                <button type="button" className="trn-button" onClick={() => onOpen(trainer)}>
                    <UserRound size={13} aria-hidden="true" />
                    View profile
                </button>
                <a className="trn-button" href={trainer.urls.schedule}>
                    <CalendarDays size={13} aria-hidden="true" />
                    Schedule
                </a>
                {trainer.urls.email && (
                    <a className="trn-button" href={trainer.urls.email}>
                        <Mail size={13} aria-hidden="true" />
                        Email
                    </a>
                )}
            </footer>
        </article>
    );
}
