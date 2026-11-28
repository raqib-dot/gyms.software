import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import Sidebar from '../member-dashboard/components/Sidebar';
import Topbar from '../member-dashboard/components/Topbar';
import Icon from '../member-dashboard/icons';

const statIcons = {
    total: 'calendar',
    streak: 'flame',
    month: 'chart',
    avg: 'clock',
};

const methodIcons = {
    qr_code: 'qr',
    pin: 'keypad',
    biometric: 'fingerprint',
    card: 'card',
    manual: 'user',
    guest: 'user',
};

function StatTiles({ stats }) {
    return (
        <div className="mpv-stats" data-testid="member-visits-stats">
            {stats.map((stat) => (
                <div className={`mpv-stat is-${stat.key}`} key={stat.key}>
                    <span className="mpv-stat-icon"><Icon name={statIcons[stat.key] ?? 'chart'} size={20} /></span>
                    <div className="mpv-stat-copy">
                        <span className="mpv-stat-label">{stat.label}</span>
                        <strong className="mpv-stat-value">{stat.value}</strong>
                        <span className="mpv-stat-sub">{stat.sub}</span>
                    </div>
                </div>
            ))}
        </div>
    );
}

function ActivityChart({ activity, t }) {
    const [viewKey, setViewKey] = useState(activity.views[0]?.key);
    const view = activity.views.find((candidate) => candidate.key === viewKey) ?? activity.views[0];

    const { axisMax, ticks } = useMemo(() => {
        const max = Math.max(1, ...(view?.bars ?? []).map((bar) => bar.count));
        const step = Math.ceil(max / 4);
        const top = step * 4;

        return {
            axisMax: top,
            ticks: [4, 3, 2, 1, 0].map((index) => index * step),
        };
    }, [view]);

    if (!view) {
        return null;
    }

    const hasData = view.bars.some((bar) => bar.count > 0);

    return (
        <section className="mpd-card mpv-activity">
            <div className="mpd-card-head">
                <div>
                    <h2 className="mpd-card-title">{activity.title}</h2>
                    <p className="mpv-card-subtitle">{view.subtitle}</p>
                </div>
                <div className="mpv-range" role="tablist" aria-label={activity.title}>
                    {activity.views.map((candidate) => (
                        <button
                            key={candidate.key}
                            type="button"
                            role="tab"
                            aria-selected={candidate.key === view.key}
                            className={`mpv-range-btn${candidate.key === view.key ? ' is-active' : ''}`}
                            onClick={() => setViewKey(candidate.key)}
                        >
                            {candidate.label}
                        </button>
                    ))}
                </div>
            </div>

            {hasData ? (
                <div className="mpv-chart" data-testid="member-visits-chart">
                    <div className="mpv-chart-axis" aria-hidden="true">
                        {ticks.map((tick) => <span key={tick}>{tick}</span>)}
                    </div>
                    <div className="mpv-chart-plot">
                        <div className="mpv-chart-grid" aria-hidden="true">
                            {ticks.map((tick) => <span key={tick} />)}
                        </div>
                        <div className="mpv-chart-bars">
                            {view.bars.map((bar, index) => (
                                <div className="mpv-chart-col" key={index}>
                                    <div className="mpv-chart-bar-track">
                                        <div
                                            className="mpv-chart-bar"
                                            style={{ height: `${(bar.count / axisMax) * 100}%` }}
                                            title={`${bar.label}: ${bar.count}`}
                                        />
                                    </div>
                                    <span className="mpv-chart-label">{bar.label}</span>
                                </div>
                            ))}
                        </div>
                    </div>
                </div>
            ) : (
                <div className="mpd-empty">{t.activity_empty}</div>
            )}
        </section>
    );
}

function VisitPhoto({ row, t }) {
    const [failed, setFailed] = useState(false);

    if (!row.photo_url || failed) {
        return (
            <span className="mpv-photo mpv-photo-empty" title={t.no_photo}>
                <Icon name="camera" size={16} />
            </span>
        );
    }

    return (
        <img
            className="mpv-photo"
            src={row.photo_url}
            alt={t.photo_alt}
            loading="lazy"
            onError={() => setFailed(true)}
        />
    );
}

function VisitRow({ row, t, expanded, onToggle }) {
    return (
        <div className={`mpv-row-group${expanded ? ' is-expanded' : ''}`}>
            <button
                type="button"
                className="mpv-row"
                onClick={onToggle}
                aria-expanded={expanded}
                data-testid="member-visits-row"
            >
                <span className="mpv-cell mpv-cell-date">
                    <span className="mpv-cell-icon"><Icon name="calendar" size={16} /></span>
                    <span className="mpv-cell-copy">
                        <strong>{row.date_label}</strong>
                        <span>{row.time_label}</span>
                    </span>
                </span>
                <span className="mpv-cell mpv-cell-location">
                    <span className="mpv-cell-icon"><Icon name="globe" size={16} /></span>
                    <span className="mpv-cell-copy">
                        <strong>{row.location}</strong>
                        {row.location_sub && <span>{row.location_sub}</span>}
                    </span>
                </span>
                <span className="mpv-cell mpv-cell-method">
                    <span className="mpv-cell-icon"><Icon name={methodIcons[row.method] ?? 'badgeCheck'} size={16} /></span>
                    <span className="mpv-cell-copy">
                        <strong>{row.method_label}</strong>
                        <span className={`mpv-badge${row.ok ? '' : ' is-failed'}`}>{row.status_label}</span>
                    </span>
                </span>
                <span className="mpv-cell mpv-cell-duration">
                    <span className="mpv-cell-icon"><Icon name="clock" size={16} /></span>
                    <span className="mpv-cell-copy">
                        <strong>{row.duration_label ?? '—'}</strong>
                    </span>
                </span>
                <span className="mpv-cell mpv-cell-photo">
                    <VisitPhoto row={row} t={t} />
                </span>
                <span className="mpv-cell mpv-cell-chevron" aria-hidden="true">
                    <Icon name="chevronRight" size={16} />
                </span>
            </button>

            {expanded && (
                <div className="mpv-row-detail" data-testid="member-visits-row-detail">
                    <span>
                        {t.detail_out}: <strong>{row.checked_out_label ?? t.detail_not_checked_out}</strong>
                    </span>
                    {row.note && <span className="mpv-row-note">{row.note}</span>}
                </div>
            )}
        </div>
    );
}

function RecentVisits({ recent, t }) {
    const [rows, setRows] = useState(recent.rows);
    const [page, setPage] = useState(recent.page);
    const [lastPage, setLastPage] = useState(recent.last_page);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState(false);
    const [expandedId, setExpandedId] = useState(null);

    const loadMore = useCallback(async () => {
        setLoading(true);
        setError(false);

        try {
            const response = await fetch(`${recent.data_path}?page=${page + 1}`, {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
            });

            if (!response.ok) {
                throw new Error(`HTTP ${response.status}`);
            }

            const data = await response.json();
            setRows((current) => [...current, ...data.rows]);
            setPage(data.page);
            setLastPage(data.last_page);
        } catch {
            setError(true);
        } finally {
            setLoading(false);
        }
    }, [recent.data_path, page]);

    const hasMore = recent.data_path && page < lastPage;

    return (
        <section className="mpd-card mpv-recent">
            <div className="mpd-card-head">
                <div>
                    <h2 className="mpd-card-title">{recent.title}</h2>
                    <p className="mpv-card-subtitle">{recent.subtitle}</p>
                </div>
                {hasMore && (
                    <button
                        type="button"
                        className="mpv-viewall"
                        onClick={loadMore}
                        disabled={loading}
                        data-testid="member-visits-load-more"
                    >
                        {loading ? t.loading : (rows.length > recent.rows.length ? t.load_more : t.view_all)}
                    </button>
                )}
            </div>

            {rows.length === 0 ? (
                <div className="mpd-empty" data-testid="member-visits-empty">{t.empty}</div>
            ) : (
                <div className="mpv-table" data-testid="member-visits-table">
                    <div className="mpv-table-head" aria-hidden="true">
                        <span className="mpv-cell-date">{t.col_date}</span>
                        <span className="mpv-cell-location">{t.col_location}</span>
                        <span className="mpv-cell-method">{t.col_method}</span>
                        <span className="mpv-cell-duration">{t.col_duration}</span>
                        <span className="mpv-cell-photo">{t.col_photo}</span>
                        <span className="mpv-cell-chevron" />
                    </div>
                    {rows.map((row) => (
                        <VisitRow
                            key={row.id}
                            row={row}
                            t={t}
                            expanded={expandedId === row.id}
                            onToggle={() => setExpandedId((current) => (current === row.id ? null : row.id))}
                        />
                    ))}
                </div>
            )}

            {error && <p className="mpv-load-error" role="alert">{t.load_error}</p>}
        </section>
    );
}

function monthParts(monthKey) {
    const [year, month] = monthKey.split('-').map(Number);

    return { year, month };
}

function shiftMonth(monthKey, delta) {
    const { year, month } = monthParts(monthKey);
    const date = new Date(year, month - 1 + delta, 1);

    return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}`;
}

function Calendar({ calendar, t }) {
    const [monthKey, setMonthKey] = useState(calendar.current_month);
    const { year, month } = monthParts(monthKey);

    const days = calendar.days ?? {};
    const minKey = calendar.min_month <= calendar.current_month ? calendar.min_month : calendar.current_month;
    const canGoPrev = monthKey > minKey;
    const canGoNext = monthKey < calendar.current_month;

    const firstWeekday = (new Date(year, month - 1, 1).getDay() + 6) % 7; // Monday-first
    const daysInMonth = new Date(year, month, 0).getDate();

    const cells = [];
    for (let blank = 0; blank < firstWeekday; blank++) {
        cells.push(null);
    }
    for (let day = 1; day <= daysInMonth; day++) {
        cells.push(day);
    }

    return (
        <section className="mpd-card mpv-calendar" data-testid="member-visits-calendar">
            <div className="mpv-cal-head">
                <strong>{calendar.month_names[month - 1]} {year}</strong>
                <div className="mpv-cal-nav">
                    <button
                        type="button"
                        className="mpd-iconbtn"
                        onClick={() => setMonthKey((current) => shiftMonth(current, -1))}
                        disabled={!canGoPrev}
                        aria-label={t.prev_month}
                    >
                        <Icon name="chevronLeft" size={16} />
                    </button>
                    <button
                        type="button"
                        className="mpd-iconbtn"
                        onClick={() => setMonthKey((current) => shiftMonth(current, 1))}
                        disabled={!canGoNext}
                        aria-label={t.next_month}
                    >
                        <Icon name="chevronRight" size={16} />
                    </button>
                </div>
            </div>

            <div className="mpv-cal-grid">
                {calendar.weekday_labels.map((label) => (
                    <span className="mpv-cal-weekday" key={label}>{label}</span>
                ))}
                {cells.map((day, index) => {
                    if (day === null) {
                        return <span className="mpv-cal-day is-blank" key={`blank-${index}`} />;
                    }

                    const dateKey = `${monthKey}-${String(day).padStart(2, '0')}`;
                    const visitCount = days[dateKey] ?? 0;
                    const isToday = dateKey === calendar.today;
                    const className = [
                        'mpv-cal-day',
                        visitCount > 0 ? 'is-visit' : '',
                        isToday ? 'is-today' : '',
                    ].filter(Boolean).join(' ');

                    return (
                        <span
                            className={className}
                            key={dateKey}
                            title={visitCount > 0 ? t.calendar_visits.replace(':count', String(visitCount)) : undefined}
                        >
                            {day}
                        </span>
                    );
                })}
            </div>
        </section>
    );
}

function StreakCard({ streak }) {
    return (
        <section className="mpd-card mpv-streak" data-testid="member-visits-streak">
            <div className="mpv-streak-row">
                <span className={`mpv-streak-flame${streak.active ? ' is-active' : ''}`}>
                    <Icon name="flame" size={24} />
                </span>
                <div className="mpv-streak-copy">
                    <span>{streak.title}</span>
                    <strong>{streak.value}</strong>
                </div>
            </div>
            <p className="mpv-streak-note">{streak.copy}</p>
        </section>
    );
}

function VisitStats({ visitStats }) {
    if (visitStats.rows.length === 0) {
        return null;
    }

    return (
        <section className="mpd-card mpv-visit-stats" data-testid="member-visits-visit-stats">
            <h2 className="mpd-card-title">{visitStats.title}</h2>
            <div className="mpv-stat-rows">
                {visitStats.rows.map((row) => (
                    <div className="mpv-stat-row" key={row.key}>
                        <span className={`mpv-stat-row-icon is-${row.key}`}><Icon name={row.icon} size={17} /></span>
                        <span className="mpv-stat-row-label">{row.label}</span>
                        <span className="mpv-stat-row-value">
                            <strong>{row.value}</strong>
                            {row.sub && <span>{row.sub}</span>}
                        </span>
                    </div>
                ))}
            </div>
        </section>
    );
}

function QuoteCard({ quote }) {
    return (
        <section className="mpv-quote">
            <span className="mpv-quote-mark" aria-hidden="true">“</span>
            <p>“{quote.text}”</p>
            <span className="mpv-quote-attribution">— {quote.attribution}</span>
        </section>
    );
}

export default function MemberVisitsApp({ payload }) {
    const [menuOpen, setMenuOpen] = useState(false);
    const logoutFormRef = useRef(null);

    const closeMenu = useCallback(() => setMenuOpen(false), []);
    const logout = useCallback(() => logoutFormRef.current?.submit(), []);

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

    if (!payload) {
        return null;
    }

    const { hero, footer, routes, t } = payload;

    return (
        <div className="mpd-app">
            <Sidebar payload={payload} open={menuOpen} onClose={closeMenu} onLogout={logout} />
            {menuOpen && <button type="button" className="mpd-scrim" onClick={closeMenu} aria-label={t.close_menu} />}

            <div className="mpd-main">
                <Topbar payload={payload} onOpenMenu={() => setMenuOpen(true)} onLogout={logout} />

                <main className="mpd-content">
                    <div className="mpv-header">
                        <div>
                            <p className="mpv-eyebrow">{hero.eyebrow}</p>
                            <h1 className="mpv-title">{hero.title}</h1>
                            <p className="mpv-subtitle">{hero.copy}</p>
                        </div>
                        {hero.card_button.href && (
                            <a className="mpv-card-btn" href={hero.card_button.href} data-testid="member-visits-card-button">
                                <Icon name="card" size={17} />
                                {hero.card_button.label}
                            </a>
                        )}
                    </div>

                    <div className="mpv-layout">
                        <div className="mpv-main-col">
                            <StatTiles stats={payload.stats} />
                            <ActivityChart activity={payload.activity} t={t} />
                            <RecentVisits recent={payload.recent} t={t} />
                        </div>
                        <div className="mpv-rail">
                            <Calendar calendar={payload.calendar} t={t} />
                            <StreakCard streak={payload.streak} />
                            <VisitStats visitStats={payload.visit_stats} />
                            <QuoteCard quote={payload.quote} />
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
