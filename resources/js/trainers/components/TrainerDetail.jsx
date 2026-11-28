import React, { useEffect, useRef } from 'react';
import { CalendarDays, Mail, Phone, X } from 'lucide-react';

import { Avatar, Rating, Specialties, StatusPill, WeekStrip } from './TrainerBits';

export default function TrainerDetail({ trainer, onClose }) {
    const panelRef = useRef(null);

    useEffect(() => {
        const onKeyDown = (event) => {
            if (event.key === 'Escape') {
                onClose();
            }
        };

        document.addEventListener('keydown', onKeyDown);
        panelRef.current?.focus();

        return () => document.removeEventListener('keydown', onKeyDown);
    }, [onClose]);

    if (!trainer) {
        return null;
    }

    const { stats } = trainer;

    return (
        <div className="trn-overlay" role="presentation" onClick={onClose}>
            <aside
                className="trn-drawer"
                role="dialog"
                aria-modal="true"
                aria-label={`${trainer.name} profile`}
                tabIndex={-1}
                ref={panelRef}
                onClick={(event) => event.stopPropagation()}
            >
                <header className="trn-drawer-head">
                    <Avatar trainer={trainer} size={52} />
                    <div className="trn-drawer-who">
                        <h2>{trainer.name}</h2>
                        <StatusPill status={trainer.status} />
                    </div>
                    <button type="button" className="trn-icon-button" aria-label="Close profile" onClick={onClose}>
                        <X size={16} aria-hidden="true" />
                    </button>
                </header>

                <div className="trn-drawer-body">
                    <dl className="trn-facts">
                        <div>
                            <dt>Email</dt>
                            <dd>{trainer.email
                                ? <a href={trainer.urls.email}><Mail size={12} aria-hidden="true" />{trainer.email}</a>
                                : <span className="trn-faint">Not set</span>}
                            </dd>
                        </div>
                        <div>
                            <dt>Phone</dt>
                            <dd>{trainer.phone
                                ? <a href={`tel:${trainer.phone}`}><Phone size={12} aria-hidden="true" />{trainer.phone}</a>
                                : <span className="trn-faint">Not set</span>}
                            </dd>
                        </div>
                        <div>
                            <dt>Joined</dt>
                            <dd>{trainer.joined ?? '—'}</dd>
                        </div>
                        <div>
                            <dt>Last signed in</dt>
                            <dd>{trainer.last_active}</dd>
                        </div>
                    </dl>

                    <section className="trn-drawer-section">
                        <h3>Specialties</h3>
                        <Specialties items={trainer.specialties} limit={12} />
                    </section>

                    {trainer.bio && (
                        <section className="trn-drawer-section">
                            <h3>Bio</h3>
                            <p className="trn-drawer-text">{trainer.bio}</p>
                        </section>
                    )}

                    <section className="trn-drawer-section">
                        <h3>This week</h3>
                        <WeekStrip days={trainer.week} />
                        <div className="trn-card-stats trn-card-stats-flat">
                            <div>
                                <span className="trn-stat-value">{stats.this_week}</span>
                                <span className="trn-stat-label">Sessions</span>
                            </div>
                            <div>
                                <span className="trn-stat-value">
                                    {stats.occupancy === null ? '—' : `${stats.occupancy}%`}
                                </span>
                                <span className="trn-stat-label">Occupancy</span>
                            </div>
                            <div>
                                <span className="trn-stat-value">{stats.members}</span>
                                <span className="trn-stat-label">Members taught</span>
                            </div>
                            <div>
                                <span className="trn-stat-value"><Rating rating={trainer.rating} /></span>
                                <span className="trn-stat-label">
                                    {trainer.rating.reviews === 1 ? '1 rating' : `${trainer.rating.reviews} ratings`}
                                </span>
                            </div>
                        </div>
                    </section>

                    <section className="trn-drawer-section">
                        <h3>Next up</h3>
                        {trainer.upcoming_sessions.length === 0
                            ? <p className="trn-faint">Nothing booked in.</p>
                            : (
                                <ul className="trn-session-list">
                                    {trainer.upcoming_sessions.map((session) => (
                                        <li key={session.id}>
                                            <a href={session.url}>
                                                <span className="trn-session-name">
                                                    {session.name}
                                                    {session.is_cover && <span className="trn-tag">Cover</span>}
                                                </span>
                                                <span className="trn-session-meta">
                                                    {session.when}
                                                    {session.location ? ` · ${session.location}` : ''}
                                                    {session.capacity > 0 ? ` · ${session.booked}/${session.capacity} booked` : ''}
                                                </span>
                                            </a>
                                        </li>
                                    ))}
                                </ul>
                            )}
                    </section>

                    {trainer.classes.length > 0 && (
                        <section className="trn-drawer-section">
                            <h3>Classes they take</h3>
                            <Specialties items={trainer.classes} limit={12} />
                        </section>
                    )}
                </div>

                <footer className="trn-drawer-foot">
                    <a className="trn-button" href={trainer.urls.schedule}>
                        <CalendarDays size={13} aria-hidden="true" />
                        Open their schedule
                    </a>
                    {trainer.urls.email && (
                        <a className="trn-button" href={trainer.urls.email}>
                            <Mail size={13} aria-hidden="true" />
                            Email {trainer.name.split(' ')[0]}
                        </a>
                    )}
                </footer>
            </aside>
        </div>
    );
}
