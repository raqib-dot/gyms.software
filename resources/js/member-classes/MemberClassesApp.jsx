import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import Sidebar from '../member-dashboard/components/Sidebar';
import Topbar from '../member-dashboard/components/Topbar';
import Icon from '../member-dashboard/icons';
import { confirmLateCancel } from './lateCancel';

const CATEGORY_TONES = ['blue', 'purple', 'teal', 'red', 'green', 'amber'];

const KNOWN_TONES = {
    hiit: 'blue',
    strength: 'indigo',
    yoga: 'purple',
    pilates: 'teal',
    spinning: 'teal',
    cardio: 'red',
    boxing: 'red',
    mobility: 'green',
};

function categoryTone(category) {
    if (!category) {
        return 'blue';
    }
    if (KNOWN_TONES[category]) {
        return KNOWN_TONES[category];
    }

    let hash = 0;
    for (let i = 0; i < category.length; i++) {
        hash = (hash * 31 + category.charCodeAt(i)) % 997;
    }

    return CATEGORY_TONES[hash % CATEGORY_TONES.length];
}

function Toast({ toast, onClose }) {
    useEffect(() => {
        if (!toast) {
            return undefined;
        }
        const timer = setTimeout(onClose, 6000);

        return () => clearTimeout(timer);
    }, [toast, onClose]);

    if (!toast) {
        return null;
    }

    return (
        <div
            className={`mcl-toast${toast.kind === 'error' ? ' is-error' : ''}`}
            role={toast.kind === 'error' ? 'alert' : 'status'}
            data-testid="member-classes-toast"
        >
            <Icon name={toast.kind === 'error' ? 'close' : 'check'} size={17} />
            <span>{toast.text}</span>
            <button type="button" onClick={onClose} aria-label="×">
                <Icon name="close" size={15} />
            </button>
        </div>
    );
}

function FilterChips({ label, options, value, onChange, allLabel }) {
    return (
        <div className="mcl-chip-group">
            <span className="mcl-chip-label">{label}</span>
            <div className="mcl-chips" role="group" aria-label={label}>
                <button
                    type="button"
                    className={`mcl-chip${value === 'all' ? ' is-active' : ''}`}
                    onClick={() => onChange('all')}
                >
                    {allLabel}
                </button>
                {options.map((option) => (
                    <button
                        key={option.value}
                        type="button"
                        className={`mcl-chip${value === option.value ? ' is-active' : ''}`}
                        onClick={() => onChange(option.value)}
                    >
                        {option.label}
                    </button>
                ))}
            </div>
        </div>
    );
}

function DayStrip({ days, selectedDate, view, onSelect, page, onPage, t }) {
    const pageDays = days.slice(page * 7, page * 7 + 7);
    const lastPage = Math.max(0, Math.ceil(days.length / 7) - 1);

    return (
        <div className="mcl-daystrip">
            <button
                type="button"
                className="mpd-iconbtn"
                disabled={page === 0}
                onClick={() => onPage(page - 1)}
                aria-label={t.prev_days}
            >
                <Icon name="chevronLeft" size={16} />
            </button>
            <div className="mcl-days" data-testid="member-classes-days">
                {pageDays.map((day) => (
                    <button
                        key={day.date}
                        type="button"
                        className={`mcl-day${view === 'day' && day.date === selectedDate ? ' is-active' : ''}`}
                        onClick={() => onSelect(day.date)}
                    >
                        <span className="mcl-day-name">{day.weekday_label}</span>
                        <span className="mcl-day-date">{day.day_label}</span>
                    </button>
                ))}
            </div>
            <button
                type="button"
                className="mpd-iconbtn"
                disabled={page >= lastPage}
                onClick={() => onPage(page + 1)}
                aria-label={t.next_days}
            >
                <Icon name="chevronRight" size={16} />
            </button>
        </div>
    );
}

function SessionAction({ session, busy, onBook, onCancel, t }) {
    if (session.state === 'booked' || session.state === 'waitlisted') {
        return (
            <div className="mcl-action">
                <span className={`mcl-pill ${session.state === 'booked' ? 'is-green' : 'is-amber'}`}>
                    {session.state === 'booked' ? t.booked : t.waitlisted}
                </span>
                {session.cancel_path && (
                    <button
                        type="button"
                        className="mcl-cancel-link"
                        disabled={busy}
                        onClick={() => onCancel(session)}
                        data-testid="member-class-cancel"
                    >
                        {busy ? t.cancelling : t.cancel_booking}
                    </button>
                )}
            </div>
        );
    }

    if (session.state === 'book' || session.state === 'waitlist') {
        return (
            <div className="mcl-action">
                <button
                    type="button"
                    className={`mcl-book-btn${session.state === 'waitlist' ? ' is-waitlist' : ''}`}
                    disabled={busy}
                    onClick={() => onBook(session)}
                    data-testid={session.state === 'waitlist' ? 'member-class-waitlist' : 'member-class-book'}
                >
                    {busy ? t.booking_busy : (session.state === 'waitlist' ? t.join_waitlist : t.book_now)}
                </button>
            </div>
        );
    }

    const label = {
        opens_later: session.opens_label,
        closed: t.booking_closed,
        full: t.full,
        unavailable: session.state_note,
    }[session.state];

    return (
        <div className="mcl-action">
            <span className="mcl-state-note">{label}</span>
        </div>
    );
}

function SessionRow({ session, busy, onBook, onCancel, t }) {
    const tone = categoryTone(session.category);

    return (
        <article className="mcl-row" data-testid="member-class-row">
            <div className={`mcl-row-icon is-${tone}`} aria-hidden="true">
                <Icon name="dumbbell" size={20} />
            </div>

            <div className="mcl-cell mcl-cell-time">
                <strong>{session.time_label}</strong>
                {session.duration_label && <span>{session.duration_label}</span>}
            </div>

            <div className="mcl-cell mcl-cell-name">
                <div className="mcl-name-line">
                    <strong>{session.name}</strong>
                    {session.is_featured && <span className="mcl-badge is-green">{t.popular}</span>}
                    {session.level === 'beginner' && <span className="mcl-badge is-blue">{t.beginner_friendly}</span>}
                    {session.few_spots && <span className="mcl-badge is-amber">{t.few_spots_left}</span>}
                </div>
                {session.description && <span className="mcl-desc">{session.description}</span>}
            </div>

            <div className="mcl-cell mcl-cell-trainer">
                {session.trainer && (
                    <>
                        <span className="mcl-trainer-avatar" aria-hidden="true">{session.trainer.initials}</span>
                        <span className="mcl-trainer-name">{session.trainer.name}</span>
                    </>
                )}
            </div>

            <div className="mcl-cell mcl-cell-meta">
                {session.category_label && (
                    <span><Icon name="chart" size={14} /> {session.category_label}</span>
                )}
                {session.level_label && (
                    <span><Icon name="levels" size={14} /> {session.level_label}</span>
                )}
            </div>

            <div className="mcl-cell mcl-cell-location">
                {session.location && (
                    <span><Icon name="pin" size={15} /> {session.location}</span>
                )}
            </div>

            <div className="mcl-cell mcl-cell-spots">
                <strong className={session.few_spots ? 'is-few' : ''}>
                    {session.spots_available} / {session.capacity}
                </strong>
                <span>{t.spots_left_short}</span>
            </div>

            <SessionAction session={session} busy={busy} onBook={onBook} onCancel={onCancel} t={t} />
        </article>
    );
}

function BookingsPanel({ rail, busyId, onCancel, t }) {
    const bookings = rail.bookings;

    return (
        <section className="mpd-card mcl-panel" data-testid="member-classes-rail-bookings">
            <div className="mcl-panel-head">
                <h2>{t.upcoming_title}</h2>
                {bookings.manage_href && bookings.items.length > 0 && (
                    <a href={bookings.manage_href}>{t.manage_bookings}</a>
                )}
            </div>

            {bookings.items.length === 0 ? (
                <p className="mcl-panel-empty">{t.no_upcoming}</p>
            ) : (
                <div className="mcl-booking-list">
                    {bookings.items.map((booking) => (
                        <div className="mcl-booking" key={booking.id}>
                            <span className="mcl-booking-icon" aria-hidden="true">
                                <Icon name="calendar" size={16} />
                            </span>
                            <div className="mcl-booking-copy">
                                <strong>{booking.class_name}</strong>
                                <span>{booking.when_label}</span>
                                {booking.location && <span>{booking.location}</span>}
                            </div>
                            <div className="mcl-booking-side">
                                <span className={`mcl-pill ${booking.status === 'confirmed' ? 'is-green' : 'is-amber'}`}>
                                    {booking.status_label}
                                </span>
                                {booking.cancel_path && (
                                    <button
                                        type="button"
                                        className="mcl-cancel-link"
                                        disabled={busyId === `booking-${booking.id}`}
                                        onClick={() => onCancel(booking)}
                                        data-testid="member-classes-rail-cancel"
                                    >
                                        {busyId === `booking-${booking.id}` ? t.cancelling : t.cancel_booking}
                                    </button>
                                )}
                            </div>
                        </div>
                    ))}
                </div>
            )}
        </section>
    );
}

function CreditsPanel({ credits, t }) {
    if (!credits.show) {
        return null;
    }

    return (
        <section className="mpd-card mcl-panel" data-testid="member-classes-rail-credits">
            <div className="mcl-panel-head">
                <h2>{t.credits_title}</h2>
            </div>
            <div className="mcl-credits">
                <span className="mcl-credits-icon" aria-hidden="true"><Icon name="dumbbell" size={20} /></span>
                <div className="mcl-credits-copy">
                    <strong>{credits.headline}</strong>
                    {!credits.unlimited && credits.used_label && <span>{credits.used_label}</span>}
                </div>
            </div>
            {credits.renews_label && <p className="mcl-credits-renews">{credits.renews_label}</p>}
        </section>
    );
}

function FavouritesPanel({ favourites, t }) {
    if (!favourites.show) {
        return null;
    }

    return (
        <section className="mpd-card mcl-panel" data-testid="member-classes-rail-favourites">
            <div className="mcl-panel-head">
                <h2>{t.most_booked_title}</h2>
            </div>
            <div className="mcl-fav-list">
                {favourites.items.map((item) => (
                    <div className="mcl-fav" key={item.label}>
                        <span className="mcl-fav-icon" aria-hidden="true"><Icon name="flame" size={15} /></span>
                        <strong>{item.label}</strong>
                        <span>{item.count_label}</span>
                    </div>
                ))}
            </div>
        </section>
    );
}

export default function MemberClassesApp({ payload }) {
    const [menuOpen, setMenuOpen] = useState(false);
    const logoutFormRef = useRef(null);

    const [browse, setBrowse] = useState(payload?.browse);
    const [rail, setRail] = useState(payload?.rail);
    const [toast, setToast] = useState(null);
    const [busyId, setBusyId] = useState(null);

    const [search, setSearch] = useState('');
    const [category, setCategory] = useState('all');
    const [period, setPeriod] = useState('all');
    const [location, setLocation] = useState('all');
    const [trainer, setTrainer] = useState('all');
    const [view, setView] = useState('day');
    const [selectedDate, setSelectedDate] = useState(() => {
        const days = payload?.browse?.days ?? [];

        return (days.find((day) => day.count > 0) ?? days[0])?.date ?? payload?.browse?.today;
    });
    const [dayPage, setDayPage] = useState(() => {
        const days = payload?.browse?.days ?? [];
        const index = days.findIndex((day) => day.count > 0);

        return index > 0 ? Math.floor(index / 7) : 0;
    });
    const [visibleCount, setVisibleCount] = useState(payload?.browse?.page_size ?? 8);

    const closeMenu = useCallback(() => setMenuOpen(false), []);
    const logout = useCallback(() => logoutFormRef.current?.submit(), []);
    const closeToast = useCallback(() => setToast(null), []);

    useEffect(() => {
        if (menuOpen) {
            document.body.setAttribute('data-mpd-lock', 'true');
        } else {
            document.body.removeAttribute('data-mpd-lock');
        }
    }, [menuOpen]);

    useEffect(() => {
        const onResize = () => {
            if (window.matchMedia('(min-width: 921px)').matches) {
                setMenuOpen(false);
            }
        };
        window.addEventListener('resize', onResize);

        return () => window.removeEventListener('resize', onResize);
    }, []);

    const hasFilters = search !== '' || category !== 'all' || period !== 'all'
        || location !== 'all' || trainer !== 'all';

    const clearFilters = useCallback(() => {
        setSearch('');
        setCategory('all');
        setPeriod('all');
        setLocation('all');
        setTrainer('all');
    }, []);

    const filtered = useMemo(() => {
        if (!browse) {
            return [];
        }

        const needle = search.trim().toLowerCase();
        const weekEnd = browse.days[6]?.date ?? browse.today;

        return browse.sessions.filter((session) => {
            if (view === 'day' && session.date !== selectedDate) {
                return false;
            }
            if (view === 'week' && (session.date < browse.today || session.date > weekEnd)) {
                return false;
            }
            if (category !== 'all' && session.category !== category) {
                return false;
            }
            if (period !== 'all' && session.period !== period) {
                return false;
            }
            if (location !== 'all' && session.location !== location) {
                return false;
            }
            if (trainer !== 'all' && session.trainer?.name !== trainer) {
                return false;
            }
            if (needle !== '') {
                const haystack = [
                    session.name,
                    session.description,
                    session.trainer?.name,
                    session.category_label,
                    session.location,
                ].filter(Boolean).join(' ').toLowerCase();

                if (!haystack.includes(needle)) {
                    return false;
                }
            }

            return true;
        });
    }, [browse, view, selectedDate, category, period, location, trainer, search]);

    const visible = filtered.slice(0, visibleCount);

    const dayLabel = useCallback((date) => {
        const day = browse?.days.find((candidate) => candidate.date === date);

        return day ? `${day.weekday_label}, ${day.day_label}` : date;
    }, [browse]);

    const grouped = useMemo(() => {
        if (view !== 'week') {
            return null;
        }

        const groups = [];
        visible.forEach((session) => {
            const last = groups[groups.length - 1];
            if (last && last.date === session.date) {
                last.sessions.push(session);
            } else {
                groups.push({ date: session.date, sessions: [session] });
            }
        });

        return groups;
    }, [view, visible]);

    const act = useCallback(async (path, busyKey) => {
        setBusyId(busyKey);
        try {
            const response = await fetch(path, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'X-CSRF-TOKEN': payload.csrf,
                    'X-Requested-With': 'XMLHttpRequest',
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                },
                body: '{}',
            });

            const data = await response.json().catch(() => null);

            if (!response.ok) {
                setToast({ kind: 'error', text: data?.message ?? payload.t.error_generic });

                return;
            }

            if (data?.payload?.browse) {
                setBrowse(data.payload.browse);
            }
            if (data?.payload?.rail) {
                setRail(data.payload.rail);
            }
            setToast({ kind: 'success', text: data?.message ?? '' });
        } catch {
            setToast({ kind: 'error', text: payload.t.error_generic });
        } finally {
            setBusyId(null);
        }
    }, [payload]);

    const bookSession = useCallback(
        (session) => act(session.book_path, `session-${session.id}`),
        [act]
    );
    const cancelSession = useCallback(
        (session) => {
            if (confirmLateCancel(session)) {
                act(session.cancel_path, `session-${session.id}`);
            }
        },
        [act]
    );
    const cancelBooking = useCallback(
        (booking) => {
            if (confirmLateCancel(booking)) {
                act(booking.cancel_path, `booking-${booking.id}`);
            }
        },
        [act]
    );

    if (!payload) {
        return null;
    }

    const { hero, footer, routes, t } = payload;
    const filters = browse.filters;

    const selectDay = (date) => {
        setView('day');
        setSelectedDate(date);
        setVisibleCount(browse.page_size);
    };

    return (
        <div className="mpd-app">
            <Sidebar payload={payload} open={menuOpen} onClose={closeMenu} onLogout={logout} />
            {menuOpen && <button type="button" className="mpd-scrim" onClick={closeMenu} aria-label={t.close_menu} />}

            <div className="mpd-main">
                <Topbar payload={payload} onOpenMenu={() => setMenuOpen(true)} onLogout={logout} />

                <main className="mpd-content">
                    <Toast toast={toast} onClose={closeToast} />

                    <div className="mcl-hero">
                        <div className="mcl-hero-copy">
                            <h1>{hero.title}</h1>
                            <p>{hero.copy}</p>
                        </div>
                        <span className="mcl-hero-art" aria-hidden="true"><Icon name="dumbbell" size={120} strokeWidth={1} /></span>
                    </div>

                    <div className="mcl-layout">
                        <div className="mcl-main-col">
                            <section className="mpd-card mcl-filters">
                                <div className="mcl-filter-row">
                                    <label className="mcl-search">
                                        <Icon name="search" size={17} />
                                        <input
                                            type="search"
                                            value={search}
                                            placeholder={t.search_placeholder}
                                            onChange={(event) => setSearch(event.target.value)}
                                            data-testid="member-classes-search"
                                        />
                                    </label>
                                    {filters.locations.length > 0 && (
                                        <label className="mcl-select">
                                            <Icon name="pin" size={15} />
                                            <select value={location} onChange={(event) => setLocation(event.target.value)} aria-label={t.all_locations}>
                                                <option value="all">{t.all_locations}</option>
                                                {filters.locations.map((option) => (
                                                    <option key={option.value} value={option.value}>{option.label}</option>
                                                ))}
                                            </select>
                                        </label>
                                    )}
                                    {filters.trainers.length > 0 && (
                                        <label className="mcl-select">
                                            <Icon name="user" size={15} />
                                            <select value={trainer} onChange={(event) => setTrainer(event.target.value)} aria-label={t.all_trainers}>
                                                <option value="all">{t.all_trainers}</option>
                                                {filters.trainers.map((option) => (
                                                    <option key={option.value} value={option.value}>{option.label}</option>
                                                ))}
                                            </select>
                                        </label>
                                    )}
                                </div>

                                <div className="mcl-filter-row mcl-filter-row-chips">
                                    {filters.categories.length > 0 && (
                                        <FilterChips
                                            label={t.class_type}
                                            options={filters.categories}
                                            value={category}
                                            onChange={setCategory}
                                            allLabel={t.all}
                                        />
                                    )}
                                    <FilterChips
                                        label={t.time_of_day}
                                        options={filters.periods}
                                        value={period}
                                        onChange={setPeriod}
                                        allLabel={t.all}
                                    />
                                </div>
                            </section>

                            <section className="mpd-card mcl-list-card">
                                <div className="mcl-list-head">
                                    <DayStrip
                                        days={browse.days}
                                        selectedDate={selectedDate}
                                        view={view}
                                        onSelect={selectDay}
                                        page={dayPage}
                                        onPage={setDayPage}
                                        t={t}
                                    />
                                    <div className="mcl-view-toggle" role="tablist" aria-label={t.time_of_day}>
                                        <button
                                            type="button"
                                            role="tab"
                                            aria-selected={view === 'day' && selectedDate === browse.today}
                                            className={`mcl-view-btn${view === 'day' && selectedDate === browse.today ? ' is-active' : ''}`}
                                            onClick={() => { selectDay(browse.today); setDayPage(0); }}
                                        >
                                            {t.todays_classes}
                                        </button>
                                        <button
                                            type="button"
                                            role="tab"
                                            aria-selected={view === 'week'}
                                            className={`mcl-view-btn${view === 'week' ? ' is-active' : ''}`}
                                            onClick={() => { setView('week'); setVisibleCount(browse.page_size); }}
                                            data-testid="member-classes-week-toggle"
                                        >
                                            {t.this_week}
                                        </button>
                                    </div>
                                </div>

                                {view === 'day' && (
                                    <p className="mcl-list-date">{dayLabel(selectedDate)}</p>
                                )}

                                {browse.sessions.length === 0 ? (
                                    <div className="mpd-empty" data-testid="member-classes-empty">{t.empty}</div>
                                ) : filtered.length === 0 ? (
                                    <div className="mpd-empty" data-testid="member-classes-no-matches">
                                        <p>{hasFilters ? t.no_matches : t.no_sessions_day}</p>
                                        {hasFilters && (
                                            <button type="button" className="mcl-clear-btn" onClick={clearFilters}>
                                                {t.clear_filters}
                                            </button>
                                        )}
                                    </div>
                                ) : view === 'week' ? (
                                    <div className="mcl-list">
                                        {grouped.map((group) => (
                                            <React.Fragment key={group.date}>
                                                <p className="mcl-group-date">{dayLabel(group.date)}</p>
                                                {group.sessions.map((session) => (
                                                    <SessionRow
                                                        key={session.id}
                                                        session={session}
                                                        busy={busyId === `session-${session.id}`}
                                                        onBook={bookSession}
                                                        onCancel={cancelSession}
                                                        t={t}
                                                    />
                                                ))}
                                            </React.Fragment>
                                        ))}
                                    </div>
                                ) : (
                                    <div className="mcl-list">
                                        {visible.map((session) => (
                                            <SessionRow
                                                key={session.id}
                                                session={session}
                                                busy={busyId === `session-${session.id}`}
                                                onBook={bookSession}
                                                onCancel={cancelSession}
                                                t={t}
                                            />
                                        ))}
                                    </div>
                                )}

                                {filtered.length > 0 && (
                                    <div className="mcl-list-foot">
                                        <span>
                                            {t.showing
                                                .replace(':shown', String(Math.min(visibleCount, filtered.length)))
                                                .replace(':total', String(filtered.length))}
                                        </span>
                                        {filtered.length > visibleCount && (
                                            <button
                                                type="button"
                                                className="mcl-loadmore"
                                                onClick={() => setVisibleCount((count) => count + browse.page_size)}
                                                data-testid="member-classes-load-more"
                                            >
                                                {t.load_more}
                                                <Icon name="chevronDown" size={15} />
                                            </button>
                                        )}
                                    </div>
                                )}
                            </section>
                        </div>

                        <div className="mcl-rail">
                            <BookingsPanel rail={rail} busyId={busyId} onCancel={cancelBooking} t={t} />
                            <CreditsPanel credits={rail.credits} t={t} />
                            <FavouritesPanel favourites={rail.favourites} t={t} />
                        </div>
                    </div>

                    <footer className="mpd-footer">
                        <span>{footer.line}</span>
                        <span className="mpd-footer-brand">
                            {t.powered_by}
                            {footer.platform_logo_url
                                ? <img src={footer.platform_logo_url} alt="gyms.software" />
                                : 'gyms.software'}
                        </span>
                    </footer>
                </main>
            </div>

            <form ref={logoutFormRef} method="POST" action={routes.logout} style={{ display: 'none' }}>
                <input type="hidden" name="_token" value={payload.csrf} />
            </form>
        </div>
    );
}
