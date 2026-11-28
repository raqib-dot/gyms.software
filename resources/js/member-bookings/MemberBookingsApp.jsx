import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import Sidebar from '../member-dashboard/components/Sidebar';
import Topbar from '../member-dashboard/components/Topbar';
import Icon from '../member-dashboard/icons';
import { confirmLateCancel } from '../member-classes/lateCancel';
import { historyPeriodStart } from './historyPeriod';

const CATEGORY_TONES = ['blue', 'purple', 'teal', 'red', 'green', 'amber'];

const KNOWN_TONES = {
    hiit: 'blue',
    strength: 'indigo',
    yoga: 'purple',
    pilates: 'teal',
    spinning: 'teal',
    spin: 'teal',
    cardio: 'red',
    boxing: 'red',
    mobility: 'green',
    recovery: 'green',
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

/* Validated against the dataviz palette checks (CVD + normal-vision ΔE). */
const DONUT_COLORS = {
    attended: '#17a05e',
    late_cancel: '#e8a100',
    missed: '#dc3c42',
};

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
            className={`mbk-toast${toast.kind === 'error' ? ' is-error' : ''}`}
            role={toast.kind === 'error' ? 'alert' : 'status'}
            data-testid="member-bookings-toast"
        >
            <Icon name={toast.kind === 'error' ? 'close' : 'check'} size={17} />
            <span>{toast.text}</span>
            <button type="button" onClick={onClose} aria-label="×">
                <Icon name="close" size={15} />
            </button>
        </div>
    );
}

const STAT_TILES = [
    { key: 'upcoming', icon: 'calendar' },
    { key: 'attended', icon: 'badgeCheck' },
    { key: 'missed', icon: 'clock' },
    { key: 'total', icon: 'list' },
];

function StatTiles({ stats, t }) {
    const tiles = [
        {
            ...STAT_TILES[0],
            label: t.stats_upcoming,
            value: stats.upcoming.value,
            sub: stats.upcoming.next_label,
        },
        {
            ...STAT_TILES[1],
            label: t.stats_attended_month,
            value: stats.attended_month.value,
            sub: stats.attended_month.rate_label ?? t.stats_this_month,
        },
        {
            ...STAT_TILES[2],
            label: t.stats_missed,
            value: stats.missed_month.value,
            sub: t.stats_this_month,
        },
        {
            ...STAT_TILES[3],
            label: t.stats_total,
            value: stats.total.value,
            sub: t.stats_all_time,
        },
    ];

    return (
        <div className="mbk-stats" data-testid="member-bookings-stats">
            {tiles.map((tile) => (
                <div className={`mbk-stat is-${tile.key}`} key={tile.key}>
                    <span className="mbk-stat-icon" aria-hidden="true"><Icon name={tile.icon} size={20} /></span>
                    <div className="mbk-stat-copy">
                        <span className="mbk-stat-label">{tile.label}</span>
                        <strong className="mbk-stat-value">{tile.value}</strong>
                        {tile.sub && <span className="mbk-stat-sub">{tile.sub}</span>}
                    </div>
                </div>
            ))}
        </div>
    );
}

function DayStrip({ days, selectedDate, onSelect, page, onPage, t }) {
    const pageDays = days.slice(page * 7, page * 7 + 7);
    const lastPage = Math.max(0, Math.ceil(days.length / 7) - 1);

    return (
        <div className="mbk-daystrip">
            <button
                type="button"
                className="mpd-iconbtn"
                disabled={page === 0}
                onClick={() => onPage(page - 1)}
                aria-label={t.prev_days}
            >
                <Icon name="chevronLeft" size={16} />
            </button>
            <div className="mbk-days" data-testid="member-bookings-days">
                {pageDays.map((day) => (
                    <button
                        key={day.date}
                        type="button"
                        className={`mbk-day${day.date === selectedDate ? ' is-active' : ''}`}
                        aria-pressed={day.date === selectedDate}
                        onClick={() => onSelect(day.date === selectedDate ? null : day.date)}
                    >
                        <span className="mbk-day-name">{day.weekday_label}</span>
                        <span className="mbk-day-date">{day.day_label}</span>
                        <span className={`mbk-day-count${day.count > 0 ? ' has-some' : ''}`}>{day.count}</span>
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

function Pill({ tone, children }) {
    return <span className={`mbk-pill is-${tone}`}>{children}</span>;
}

function ClassCell({ row, t }) {
    return (
        <div className="mbk-cell-class">
            <span className={`mbk-class-icon is-${categoryTone(row.category)}`} aria-hidden="true">
                <Icon name="dumbbell" size={17} />
            </span>
            <span className="mbk-class-name">
                <strong>{row.class_name}</strong>
                {row.is_featured && <span className="mbk-badge">{t.popular}</span>}
            </span>
        </div>
    );
}

function TrainerCell({ trainer }) {
    if (!trainer) {
        return <span className="mbk-none">—</span>;
    }

    return (
        <span className="mbk-trainer">
            <span className="mbk-trainer-avatar" aria-hidden="true">{trainer.initials}</span>
            {trainer.name}
        </span>
    );
}

function UpcomingRow({ booking, busy, expanded, onToggle, onCancel, t }) {
    return (
        <>
            <div className="mbk-trow" data-testid="member-booking-row">
                <ClassCell row={booking} t={t} />
                <span className="mbk-cell-date" data-label={t.col_date}>{booking.date_label}</span>
                <span className="mbk-cell-time" data-label={t.col_time}>
                    <strong>{booking.time_label}</strong>
                    {booking.duration_label && <span>{booking.duration_label}</span>}
                </span>
                <span className="mbk-cell-trainer" data-label={t.col_trainer}><TrainerCell trainer={booking.trainer} /></span>
                <span className="mbk-cell-location" data-label={t.col_location}>{booking.location ?? '—'}</span>
                <span className="mbk-cell-type" data-label={t.col_type}>
                    {booking.category_label
                        ? <span className={`mbk-type is-${categoryTone(booking.category)}`}>{booking.category_label}</span>
                        : <span className="mbk-none">—</span>}
                </span>
                <span className="mbk-cell-status" data-label={t.col_status}>
                    <Pill tone={booking.status_tone}>{booking.status_label}</Pill>
                </span>
                <span className="mbk-cell-actions">
                    {booking.cancel_path && (
                        <button
                            type="button"
                            className="mbk-cancel"
                            disabled={busy}
                            onClick={() => onCancel(booking)}
                            data-testid="member-booking-cancel"
                        >
                            {busy ? t.cancelling : t.cancel_booking}
                        </button>
                    )}
                    <button
                        type="button"
                        className={`mpd-iconbtn mbk-expand${expanded ? ' is-open' : ''}`}
                        aria-expanded={expanded}
                        aria-label={t.details}
                        onClick={() => onToggle(booking.id)}
                        data-testid="member-booking-details-toggle"
                    >
                        <Icon name="chevronDown" size={15} />
                    </button>
                </span>
            </div>
            {expanded && (
                <div className="mbk-detail" data-testid="member-booking-details">
                    <span>{t.booking_ref}: <strong>{booking.reference}</strong></span>
                    {booking.booked_label && <span>{t.booked_on.replace(':date', booking.booked_label)}</span>}
                    {booking.waitlist_position != null && (
                        <span>{t.waitlist_position.replace(':position', String(booking.waitlist_position))}</span>
                    )}
                </div>
            )}
        </>
    );
}

function UpcomingCard({ data, busyId, onCancel, t }) {
    const [selectedDate, setSelectedDate] = useState(null);
    const [page, setPage] = useState(0);
    const [expandedId, setExpandedId] = useState(null);

    const rows = useMemo(
        () => (selectedDate ? data.upcoming.filter((row) => row.date === selectedDate) : data.upcoming),
        [data.upcoming, selectedDate]
    );

    const toggle = useCallback((id) => setExpandedId((current) => (current === id ? null : id)), []);

    return (
        <section className="mpd-card mbk-card" data-testid="member-bookings-upcoming">
            <div className="mbk-card-head">
                <h2><Icon name="calendar" size={18} /> {t.upcoming_title}</h2>
                {selectedDate && (
                    <button type="button" className="mbk-linkbtn" onClick={() => setSelectedDate(null)}>
                        {t.all_days}
                    </button>
                )}
            </div>

            <DayStrip
                days={data.days}
                selectedDate={selectedDate}
                onSelect={setSelectedDate}
                page={page}
                onPage={setPage}
                t={t}
            />

            {data.upcoming.length === 0 ? (
                <div className="mpd-empty" data-testid="member-bookings-empty">{t.no_upcoming}</div>
            ) : rows.length === 0 ? (
                <div className="mpd-empty">{t.no_matches}</div>
            ) : (
                <div className="mbk-table is-upcoming">
                    <div className="mbk-thead" aria-hidden="true">
                        <span>{t.col_class}</span>
                        <span>{t.col_date}</span>
                        <span>{t.col_time}</span>
                        <span>{t.col_trainer}</span>
                        <span>{t.col_location}</span>
                        <span>{t.col_type}</span>
                        <span>{t.col_status}</span>
                        <span />
                    </div>
                    {rows.map((booking) => (
                        <UpcomingRow
                            key={booking.id}
                            booking={booking}
                            busy={busyId === booking.id}
                            expanded={expandedId === booking.id}
                            onToggle={toggle}
                            onCancel={onCancel}
                            t={t}
                        />
                    ))}
                </div>
            )}
        </section>
    );
}

function buildCsv(rows, t) {
    const header = [t.col_class, t.col_date, t.col_time, t.col_trainer, t.col_location, t.col_type, t.col_outcome, t.col_notes];
    const escape = (value) => {
        const text = String(value ?? '');

        return /[",\n]/.test(text) ? `"${text.replace(/"/g, '""')}"` : text;
    };

    const lines = [header, ...rows.map((row) => [
        row.class_name,
        row.date,
        row.time_label,
        row.trainer?.name ?? '',
        row.location ?? '',
        row.category_label ?? '',
        row.outcome_label,
        row.notes ?? '',
    ])];

    return lines.map((line) => line.map(escape).join(',')).join('\r\n');
}

function HistoryCard({ data, t }) {
    const rows = data.history.rows;
    const pageSize = data.history.page_size;

    const [period, setPeriod] = useState('all');
    const [outcome, setOutcome] = useState('all');
    const [type, setType] = useState('all');
    const [trainer, setTrainer] = useState('all');
    const [search, setSearch] = useState('');
    const [visibleCount, setVisibleCount] = useState(pageSize);

    const outcomes = useMemo(() => {
        const seen = new Map();
        rows.forEach((row) => seen.set(row.outcome, row.outcome_label));

        return [...seen].map(([value, label]) => ({ value, label }));
    }, [rows]);

    const types = useMemo(() => {
        const seen = new Map();
        rows.forEach((row) => {
            if (row.category) {
                seen.set(row.category, row.category_label);
            }
        });

        return [...seen].map(([value, label]) => ({ value, label }));
    }, [rows]);

    const trainers = useMemo(() => {
        const seen = new Set();
        rows.forEach((row) => {
            if (row.trainer?.name) {
                seen.add(row.trainer.name);
            }
        });

        return [...seen].sort();
    }, [rows]);

    const filtered = useMemo(() => {
        const needle = search.trim().toLowerCase();
        const periodStart = historyPeriodStart(period, data.today);

        return rows.filter((row) => {
            if (periodStart && row.date < periodStart) {
                return false;
            }
            if (outcome !== 'all' && row.outcome !== outcome) {
                return false;
            }
            if (type !== 'all' && row.category !== type) {
                return false;
            }
            if (trainer !== 'all' && row.trainer?.name !== trainer) {
                return false;
            }
            if (needle !== '') {
                const haystack = [row.class_name, row.trainer?.name, row.category_label, row.location, row.notes]
                    .filter(Boolean).join(' ').toLowerCase();

                if (!haystack.includes(needle)) {
                    return false;
                }
            }

            return true;
        });
    }, [rows, period, outcome, type, trainer, search, data.today]);

    const visible = filtered.slice(0, visibleCount);
    const hasFilters = period !== 'all' || outcome !== 'all' || type !== 'all' || trainer !== 'all' || search !== '';

    const exportCsv = useCallback(() => {
        const blob = new Blob(['\ufeff' + buildCsv(filtered, t)], { type: 'text/csv;charset=utf-8' });
        const url = URL.createObjectURL(blob);
        const link = document.createElement('a');
        link.href = url;
        link.download = 'booking-history.csv';
        document.body.appendChild(link);
        link.click();
        link.remove();
        URL.revokeObjectURL(url);
    }, [filtered, t]);

    return (
        <section className="mpd-card mbk-card" data-testid="member-bookings-history">
            <div className="mbk-card-head">
                <h2><Icon name="clock" size={18} /> {t.history_title}</h2>
            </div>

            {rows.length === 0 ? (
                <div className="mpd-empty">{t.no_history}</div>
            ) : (
                <>
                    <div className="mbk-filters">
                        <select value={period} onChange={(event) => { setPeriod(event.target.value); setVisibleCount(pageSize); }} aria-label={t.period_all}>
                            <option value="all">{t.period_all}</option>
                            <option value="30">{t.period_30}</option>
                            <option value="90">{t.period_90}</option>
                            <option value="year">{t.period_year}</option>
                        </select>
                        <select value={outcome} onChange={(event) => { setOutcome(event.target.value); setVisibleCount(pageSize); }} aria-label={t.all_outcomes}>
                            <option value="all">{t.all_outcomes}</option>
                            {outcomes.map((option) => (
                                <option key={option.value} value={option.value}>{option.label}</option>
                            ))}
                        </select>
                        {types.length > 0 && (
                            <select value={type} onChange={(event) => { setType(event.target.value); setVisibleCount(pageSize); }} aria-label={t.all_types}>
                                <option value="all">{t.all_types}</option>
                                {types.map((option) => (
                                    <option key={option.value} value={option.value}>{option.label}</option>
                                ))}
                            </select>
                        )}
                        {trainers.length > 0 && (
                            <select value={trainer} onChange={(event) => { setTrainer(event.target.value); setVisibleCount(pageSize); }} aria-label={t.all_trainers}>
                                <option value="all">{t.all_trainers}</option>
                                {trainers.map((name) => (
                                    <option key={name} value={name}>{name}</option>
                                ))}
                            </select>
                        )}
                        <label className="mbk-search">
                            <Icon name="search" size={15} />
                            <input
                                type="search"
                                value={search}
                                placeholder={t.search_history}
                                onChange={(event) => { setSearch(event.target.value); setVisibleCount(pageSize); }}
                                data-testid="member-bookings-history-search"
                            />
                        </label>
                        <button type="button" className="mbk-btn mbk-export" onClick={exportCsv} disabled={filtered.length === 0} data-testid="member-bookings-export">
                            <Icon name="download" size={15} />
                            {t.export}
                        </button>
                    </div>

                    {filtered.length === 0 ? (
                        <div className="mpd-empty">
                            <p>{t.no_matches}</p>
                            {hasFilters && (
                                <button
                                    type="button"
                                    className="mbk-linkbtn"
                                    onClick={() => { setPeriod('all'); setOutcome('all'); setType('all'); setTrainer('all'); setSearch(''); }}
                                >
                                    {t.clear_filters}
                                </button>
                            )}
                        </div>
                    ) : (
                        <div className="mbk-table is-history">
                            <div className="mbk-thead" aria-hidden="true">
                                <span>{t.col_class}</span>
                                <span>{t.col_date}</span>
                                <span>{t.col_time}</span>
                                <span>{t.col_trainer}</span>
                                <span>{t.col_type}</span>
                                <span>{t.col_outcome}</span>
                                <span>{t.col_notes}</span>
                            </div>
                            {visible.map((row) => (
                                <div className="mbk-trow" key={row.id} data-testid="member-history-row">
                                    <ClassCell row={row} t={t} />
                                    <span className="mbk-cell-date" data-label={t.col_date}>{row.date_label}</span>
                                    <span className="mbk-cell-time" data-label={t.col_time}>
                                        <strong>{row.time_label}</strong>
                                        {row.duration_label && <span>{row.duration_label}</span>}
                                    </span>
                                    <span className="mbk-cell-trainer" data-label={t.col_trainer}><TrainerCell trainer={row.trainer} /></span>
                                    <span className="mbk-cell-type" data-label={t.col_type}>
                                        {row.category_label
                                            ? <span className={`mbk-type is-${categoryTone(row.category)}`}>{row.category_label}</span>
                                            : <span className="mbk-none">—</span>}
                                    </span>
                                    <span className="mbk-cell-status" data-label={t.col_outcome}>
                                        <Pill tone={row.outcome_tone}>{row.outcome_label}</Pill>
                                    </span>
                                    <span className="mbk-cell-notes" data-label={t.col_notes}>{row.notes ?? '—'}</span>
                                </div>
                            ))}
                        </div>
                    )}

                    {filtered.length > visibleCount && (
                        <div className="mbk-card-foot">
                            <button
                                type="button"
                                className="mbk-linkbtn"
                                onClick={() => setVisibleCount((count) => count + pageSize)}
                                data-testid="member-bookings-view-more"
                            >
                                {t.view_more}
                                <Icon name="chevronDown" size={14} />
                            </button>
                        </div>
                    )}
                </>
            )}
        </section>
    );
}

function Donut({ segments }) {
    const total = segments.reduce((sum, segment) => sum + segment.value, 0);
    const radius = 42;
    const circumference = 2 * Math.PI * radius;
    const gap = segments.filter((segment) => segment.value > 0).length > 1 ? 2.5 : 0;

    let offset = 0;
    const arcs = segments
        .filter((segment) => segment.value > 0)
        .map((segment) => {
            const fraction = segment.value / total;
            const length = Math.max(0, fraction * circumference - gap);
            const arc = { ...segment, length, offset };
            offset += fraction * circumference;

            return arc;
        });

    return (
        <svg viewBox="0 0 120 120" className="mbk-donut-svg" role="img" aria-hidden="true">
            <circle cx="60" cy="60" r={radius} fill="none" stroke="var(--mpd-line)" strokeWidth="14" />
            {arcs.map((arc) => (
                <circle
                    key={arc.key}
                    cx="60"
                    cy="60"
                    r={radius}
                    fill="none"
                    stroke={arc.color}
                    strokeWidth="14"
                    strokeLinecap={gap > 0 ? 'butt' : undefined}
                    strokeDasharray={`${arc.length} ${circumference - arc.length}`}
                    strokeDashoffset={-arc.offset}
                    transform="rotate(-90 60 60)"
                />
            ))}
        </svg>
    );
}

function AttendancePanel({ attendance, t }) {
    const segments = [
        { key: 'attended', label: t.outcome_attended, value: attendance.attended, color: DONUT_COLORS.attended },
        { key: 'late_cancel', label: t.outcome_late_cancel, value: attendance.late_cancel, color: DONUT_COLORS.late_cancel },
        { key: 'missed', label: t.outcome_missed, value: attendance.missed, color: DONUT_COLORS.missed },
    ];
    const total = segments.reduce((sum, segment) => sum + segment.value, 0);

    return (
        <section className="mpd-card mbk-panel" data-testid="member-bookings-attendance">
            <h2>{t.attendance_title}</h2>
            {total === 0 ? (
                <p className="mbk-panel-empty">{t.attendance_empty}</p>
            ) : (
                <>
                    <div className="mbk-donut">
                        <Donut segments={segments} />
                        <div className="mbk-legend">
                            {segments.map((segment) => (
                                <div className="mbk-legend-row" key={segment.key}>
                                    <span className="mbk-legend-dot" style={{ background: segment.color }} aria-hidden="true" />
                                    <span className="mbk-legend-label">{segment.label}</span>
                                    <strong>{segment.value}</strong>
                                    <span className="mbk-legend-pct">({Math.round((segment.value / total) * 100)}%)</span>
                                </div>
                            ))}
                        </div>
                    </div>
                    <div className="mbk-panel-foot">
                        <span>{t.stats_this_month}</span>
                        {attendance.rate_label && <strong>{attendance.rate_label}</strong>}
                    </div>
                </>
            )}
        </section>
    );
}

function FavouritesPanel({ favourites, t }) {
    if (favourites.length === 0) {
        return null;
    }

    return (
        <section className="mpd-card mbk-panel" data-testid="member-bookings-favourites">
            <h2><Icon name="flame" size={16} /> {t.fav_title}</h2>
            <div className="mbk-fav-list">
                {favourites.map((item) => (
                    <div className="mbk-fav" key={item.label}>
                        <span className={`mbk-fav-dot is-${categoryTone(item.label.toLowerCase())}`} aria-hidden="true" />
                        <span className="mbk-fav-label">{item.label}</span>
                        <strong>{item.count}</strong>
                    </div>
                ))}
            </div>
        </section>
    );
}

export default function MemberBookingsApp({ payload }) {
    const [menuOpen, setMenuOpen] = useState(false);
    const [toast, setToast] = useState(null);
    const [data, setData] = useState(() => (payload ? {
        today: payload.today,
        stats: payload.stats,
        days: payload.days,
        upcoming: payload.upcoming,
        history: payload.history,
        attendance: payload.attendance,
        favourites: payload.favourites,
    } : null));
    const [busyId, setBusyId] = useState(null);
    const logoutFormRef = useRef(null);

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

    const cancelBooking = useCallback(async (booking) => {
        if (!confirmLateCancel(booking)) {
            return;
        }

        setBusyId(booking.id);
        try {
            const response = await fetch(booking.cancel_path, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'X-CSRF-TOKEN': payload.csrf,
                    'X-Requested-With': 'XMLHttpRequest',
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                },
                body: JSON.stringify({ context: 'bookings' }),
            });

            const result = await response.json().catch(() => null);

            if (!response.ok) {
                setToast({ kind: 'error', text: result?.message ?? payload.t.error_generic });

                return;
            }

            if (result?.payload?.stats) {
                setData(result.payload);
            }
            setToast({ kind: 'success', text: result?.message ?? '' });
        } catch {
            setToast({ kind: 'error', text: payload.t.error_generic });
        } finally {
            setBusyId(null);
        }
    }, [payload]);

    if (!payload || !data) {
        return null;
    }

    const { hero, links, footer, t } = payload;

    return (
        <div className="mpd-app">
            <Sidebar payload={payload} open={menuOpen} onClose={closeMenu} onLogout={logout} />
            {menuOpen && <button type="button" className="mpd-scrim" onClick={closeMenu} aria-label={t.close_menu} />}

            <div className="mpd-main">
                <Topbar payload={payload} onOpenMenu={() => setMenuOpen(true)} onLogout={logout} />

                <main className="mpd-content">
                    <Toast toast={toast} onClose={closeToast} />

                    <div className="mbk-stack">
                        <section className="mbk-hero">
                            <div className="mbk-hero-copy">
                                <h1>{hero.title}</h1>
                                <p>{hero.copy}</p>
                            </div>
                            <span className="mbk-hero-art" aria-hidden="true"><Icon name="dumbbell" size={110} strokeWidth={1} /></span>
                        </section>

                        <StatTiles stats={data.stats} t={t} />

                        <div className="mbk-layout">
                            <div className="mbk-main-col">
                                <UpcomingCard data={data} busyId={busyId} onCancel={cancelBooking} t={t} />
                                <HistoryCard data={data} t={t} />
                            </div>

                            <div className="mbk-rail">
                                <AttendancePanel attendance={data.attendance} t={t} />
                                <FavouritesPanel favourites={data.favourites} t={t} />

                                {links.support && (
                                    <section className="mpd-card mbk-panel" data-testid="member-bookings-help">
                                        <div className="mbk-cta">
                                            <span className="mbk-cta-icon" aria-hidden="true"><Icon name="headset" size={19} /></span>
                                            <div className="mbk-cta-copy">
                                                <h2>{t.help_title}</h2>
                                                <p>{t.help_copy}</p>
                                            </div>
                                        </div>
                                        <a className="mbk-btn" href={links.support}>
                                            <Icon name="headset" size={15} />
                                            {t.help_cta}
                                        </a>
                                    </section>
                                )}

                                {links.classes && (
                                    <section className="mpd-card mbk-panel" data-testid="member-bookings-book">
                                        <div className="mbk-cta">
                                            <span className="mbk-cta-icon is-blue" aria-hidden="true"><Icon name="calendarPlus" size={19} /></span>
                                            <div className="mbk-cta-copy">
                                                <h2>{t.book_title}</h2>
                                                <p>{t.book_copy}</p>
                                            </div>
                                        </div>
                                        <a className="mbk-btn is-primary" href={links.classes} data-testid="member-bookings-book-link">
                                            {t.book_a_class}
                                            <Icon name="chevronRight" size={15} />
                                        </a>
                                    </section>
                                )}
                            </div>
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

            <form ref={logoutFormRef} method="POST" action={payload.routes.logout} style={{ display: 'none' }}>
                <input type="hidden" name="_token" value={payload.csrf} />
            </form>
        </div>
    );
}
