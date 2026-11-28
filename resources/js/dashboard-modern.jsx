import React, { useCallback, useEffect, useLayoutEffect, useMemo, useState } from 'react';
import { createRoot } from 'react-dom/client';
import {
    Area,
    CartesianGrid,
    ComposedChart,
    Line,
    ResponsiveContainer,
    Tooltip,
    XAxis,
    YAxis,
} from 'recharts';
import {
    ArrowDownRight,
    ArrowUpRight,
    CalendarClock,
    ChevronDown,
    ChevronRight,
    CreditCard,
    LifeBuoy,
    LogIn,
    Package,
    ShieldCheck,
    UserCheck,
    UserMinus,
    UserX,
    Users,
} from 'lucide-react';

import '../css/owner-dashboard.css';

const FALLBACK_STATS = {
    check_ins_today: 0,
    check_ins_yesterday: 0,
    check_ins_change: 0,
    active_members: 0,
    active_members_change: 0,
    new_members_this_month: 0,
    revenue_today: 0,
    revenue_yesterday: 0,
    revenue_change: 0,
    revenue_this_month: 0,
};

const FALLBACK_LIVE = {
    current_occupancy: 0,
    max_capacity: 0,
    percentage: 0,
    recent_check_ins: 0,
    recent_window_minutes: 15,
    quality_percentage: 100,
};

const RANGE_OPTIONS = [
    { key: 7, label: '7D' },
    { key: 30, label: '30D' },
    { key: 90, label: '90D' },
];

const EVENT_META = {
    check_in: { label: 'Checked in', tone: 'good', Icon: UserCheck },
    check_out: { label: 'Checked out', tone: 'muted', Icon: UserMinus },
    failed_check_in: { label: 'Failed', tone: 'risk', Icon: UserX },
};

const PULSE_ICONS = {
    payments: CreditCard,
    stock: Package,
    expiring: CalendarClock,
    class: CalendarClock,
    support: LifeBuoy,
};

const PULSE_TONES = {
    payments: 'amber',
    stock: 'orange',
    expiring: 'purple',
    class: 'purple',
    support: 'blue',
};

const LIVE_REFRESH_MS = 15000;
const CLASSES_SHOWN = 3;
const ACTIVITY_ROWS_COLLAPSED = 4;

const classNames = (...parts) => parts.filter(Boolean).join(' ');

const toNumber = (value) => {
    const normalized = Number(value);
    return Number.isFinite(normalized) ? normalized : 0;
};

const clamp = (value, min, max) => Math.min(max, Math.max(min, value));

const parseIsoDate = (value) => {
    if (!value) {
        return null;
    }

    const parsed = new Date(value);
    return Number.isNaN(parsed.getTime()) ? null : parsed;
};

const resolveTimeZone = (value) => {
    const candidate = String(value || '').trim();
    if (candidate === '') {
        return 'UTC';
    }

    try {
        new Intl.DateTimeFormat('en-US', { timeZone: candidate }).format(new Date());
        return candidate;
    } catch {
        return 'UTC';
    }
};

const getHourInTimeZone = (date, timeZone) => {
    try {
        const hourText = new Intl.DateTimeFormat('en-GB', {
            hour: '2-digit',
            hour12: false,
            timeZone,
        }).format(date);

        const hour = Number(hourText);
        return Number.isFinite(hour) ? hour : date.getHours();
    } catch {
        return date.getHours();
    }
};

/** 3.0 renders as "3", 3.6 stays "3.6" — trailing zeroes read as false precision. */
const formatPercent = (value) => {
    const normalized = toNumber(value);
    const rounded = Math.round(Math.abs(normalized) * 10) / 10;
    const sign = normalized < 0 ? '-' : '';

    return `${sign}${Number.isInteger(rounded) ? rounded : rounded.toFixed(1)}%`;
};

const ModernDashboard = ({ payload }) => {
    const locale = payload?.locale || 'en-GB';
    const currency = payload?.currency || 'GBP';
    const gymTimezone = useMemo(() => resolveTimeZone(payload?.timezone), [payload?.timezone]);

    const formatNumber = useCallback(
        (value) => new Intl.NumberFormat(locale).format(toNumber(value)),
        [locale],
    );

    const formatMoney = useCallback(
        (value) => new Intl.NumberFormat(locale, {
            style: 'currency',
            currency,
            maximumFractionDigits: 0,
        }).format(toNumber(value)),
        [currency, locale],
    );

    const currencySymbol = useMemo(() => {
        const parts = new Intl.NumberFormat(locale, { style: 'currency', currency })
            .formatToParts(0)
            .find((part) => part.type === 'currency');

        return parts?.value || currency;
    }, [currency, locale]);

    /** £0, £2K, £48K — chart axes have no room for full amounts. */
    const formatMoneyCompact = useCallback((value) => {
        const amount = toNumber(value);
        if (Math.abs(amount) >= 1000) {
            const thousands = amount / 1000;
            const rounded = Math.round(thousands * 10) / 10;
            return `${currencySymbol}${Number.isInteger(rounded) ? rounded : rounded.toFixed(1)}K`;
        }

        return `${currencySymbol}${Math.round(amount)}`;
    }, [currencySymbol]);

    const stats = { ...FALLBACK_STATS, ...(payload?.stats || {}) };
    // Staff without finance access (coaches) get no money figures from the
    // server, so the revenue tile and chart are left out rather than showing 0.
    const canViewFinance = payload?.canViewFinance !== false;

    const [now, setNow] = useState(() => parseIsoDate(payload?.dateIso) ?? new Date());
    const [live, setLive] = useState(() => ({ ...FALLBACK_LIVE, ...(payload?.live || {}) }));
    const [pulse, setPulse] = useState(() => payload?.pulse || []);
    const [attention, setAttention] = useState(() => payload?.attention || []);
    const [classesToday, setClassesToday] = useState(() => payload?.classesToday || []);
    const [activity, setActivity] = useState(() => payload?.liveActivity || []);
    const [activityExpanded, setActivityExpanded] = useState(false);
    const [revenueDays, setRevenueDays] = useState(() => toNumber(payload?.revenueMomentum?.days) || 7);
    const [momentum, setMomentum] = useState(() => payload?.revenueMomentum || null);
    const [mounted, setMounted] = useState(false);

    useLayoutEffect(() => {
        setMounted(true);
    }, []);

    // Only used for the greeting, so an hourly tick is plenty.
    useEffect(() => {
        const timer = setInterval(() => setNow(new Date()), 60000);
        return () => clearInterval(timer);
    }, []);

    const greeting = useMemo(() => {
        const hour = getHourInTimeZone(now, gymTimezone);
        if (hour < 12) {
            return 'morning';
        }
        if (hour < 18) {
            return 'afternoon';
        }
        return 'evening';
    }, [gymTimezone, now]);

    const occupancyPercent = useMemo(
        () => clamp((toNumber(live.current_occupancy) / Math.max(1, toNumber(live.max_capacity))) * 100, 0, 100),
        [live.current_occupancy, live.max_capacity],
    );

    // Live blocks: occupancy, the attention list and today's class fill all move during the day.
    useEffect(() => {
        const endpoint = payload?.routes?.pulse;
        if (!endpoint) {
            return undefined;
        }

        let alive = true;

        const refreshPulse = async () => {
            try {
                const response = await fetch(endpoint, { headers: { Accept: 'application/json' } });
                if (!response.ok) {
                    return;
                }

                const body = await response.json();
                if (!alive || !body?.success || !body?.data) {
                    return;
                }

                setLive((current) => ({ ...current, ...(body.data.live || {}) }));
                setAttention(body.data.attention || []);
                setClassesToday(body.data.classesToday || []);

                const counts = body.data.pulseCounts || {};
                setPulse((current) => current.map((item) => (
                    counts[item.key] === undefined ? item : { ...item, count: counts[item.key] }
                )));
            } catch {
                // Keep the last good figures when a poll fails.
            }
        };

        refreshPulse();
        const intervalId = setInterval(refreshPulse, LIVE_REFRESH_MS);

        let stopEcho = () => {};
        if (window.Echo && payload?.gymId) {
            const channel = window.Echo.private(`gym.${payload.gymId}`);
            channel.listen('MemberCheckedIn', refreshPulse);
            stopEcho = () => channel.stopListening('MemberCheckedIn');
        }

        return () => {
            alive = false;
            clearInterval(intervalId);
            stopEcho();
        };
    }, [payload?.gymId, payload?.routes?.pulse]);

    useEffect(() => {
        const endpoint = payload?.routes?.recentCheckIns;
        if (!endpoint) {
            return undefined;
        }

        const separator = endpoint.includes('?') ? '&' : '?';
        const url = `${endpoint}${separator}include_failed=1&include_checkouts=1`;
        let alive = true;

        const refreshActivity = async () => {
            try {
                const response = await fetch(url, { headers: { Accept: 'application/json' } });
                if (!response.ok) {
                    return;
                }

                const body = await response.json();
                if (!alive || !body?.success || !Array.isArray(body.data)) {
                    return;
                }

                setActivity(body.data);
            } catch {
                // Keep the current feed when a poll fails.
            }
        };

        refreshActivity();
        const intervalId = setInterval(refreshActivity, LIVE_REFRESH_MS);

        let stopEcho = () => {};
        if (window.Echo && payload?.gymId) {
            const channel = window.Echo.private(`gym.${payload.gymId}`);
            channel.listen('MemberCheckedIn', refreshActivity);
            channel.listen('ClassAttendanceRecorded', refreshActivity);
            stopEcho = () => {
                channel.stopListening('MemberCheckedIn');
                channel.stopListening('ClassAttendanceRecorded');
            };
        }

        return () => {
            alive = false;
            clearInterval(intervalId);
            stopEcho();
        };
    }, [payload?.gymId, payload?.routes?.recentCheckIns]);

    useEffect(() => {
        if (!canViewFinance) {
            return undefined;
        }

        if (revenueDays === toNumber(payload?.revenueMomentum?.days)) {
            setMomentum(payload?.revenueMomentum || null);
            return undefined;
        }

        let alive = true;

        const loadMomentum = async () => {
            try {
                const template = payload?.routes?.chartDataBase || '/dashboard/chart-data/__TYPE__';
                const base = template.replace('__TYPE__', 'revenue-momentum');
                const separator = base.includes('?') ? '&' : '?';

                const response = await fetch(`${base}${separator}days=${revenueDays}`, {
                    headers: { Accept: 'application/json' },
                });
                if (!response.ok) {
                    return;
                }

                const body = await response.json();
                if (!alive || !body?.success || !body?.data) {
                    return;
                }

                setMomentum(body.data);
            } catch {
                // Keep the chart on its current range when the fetch fails.
            }
        };

        loadMomentum();
        return () => {
            alive = false;
        };
    }, [canViewFinance, payload?.revenueMomentum, payload?.routes?.chartDataBase, revenueDays]);

    const momentumPoints = momentum?.points || [];
    const momentumDays = toNumber(momentum?.days) || revenueDays;
    const momentumChange = momentum?.change_percentage;
    // Per-day markers help on a week; across 90 days they turn the line into a smear.
    const showPointMarkers = momentumPoints.length <= 14;

    const visibleClasses = classesToday.slice(0, CLASSES_SHOWN);
    const hiddenClassCount = Math.max(0, classesToday.length - visibleClasses.length);

    const visibleActivity = activityExpanded ? activity : activity.slice(0, ACTIVITY_ROWS_COLLAPSED);

    const RevenueTooltip = useCallback(({ active, payload: points, label }) => {
        if (!active || !points || points.length === 0) {
            return null;
        }

        return (
            <div className="od-tooltip">
                <p className="od-tooltip-title">{label}</p>
                {points.map((point) => (
                    <p key={point.dataKey} className="od-tooltip-row">
                        <span className="od-tooltip-swatch" style={{ background: point.stroke }} />
                        <span>{point.dataKey === 'current' ? 'This period' : 'Previous period'}</span>
                        <strong>{formatMoney(point.value)}</strong>
                    </p>
                ))}
            </div>
        );
    }, [formatMoney]);

    return (
        <div className="owner-dashboard">
            <header className="od-head">
                <div>
                    <h1 className="od-title">
                        Good {greeting}, {payload?.gymName || 'there'} <span aria-hidden="true">👋</span>
                    </h1>
                    <p className="od-subtitle">Here's how your gym is performing today.</p>
                </div>
                <a href={payload?.routes?.members || '#'} className="od-head-action">
                    <Users size={17} />
                    <span>View members</span>
                    <ChevronRight size={16} />
                </a>
            </header>

            <PulseStrip items={pulse} formatNumber={formatNumber} />

            <section className={classNames('od-stat-grid', !canViewFinance && 'is-without-revenue')}>
                <DashboardMetricCard
                    accent
                    href={payload?.routes?.dashboardActivity}
                    icon={<Users size={20} />}
                    label="Gym occupancy"
                    trailing={(
                        <span className="od-live-badge">
                            <span className="od-live-dot" />
                            Live
                        </span>
                    )}
                    value={(
                        <>
                            {formatNumber(live.current_occupancy)}
                            <span className="od-stat-value-sub"> / {formatNumber(live.max_capacity)}</span>
                        </>
                    )}
                >
                    <div className="od-stat-progress">
                        <span style={{ width: `${occupancyPercent}%` }} />
                    </div>
                    <p className="od-stat-note">{formatPercent(occupancyPercent)} of capacity</p>
                </DashboardMetricCard>

                <DashboardMetricCard
                    href={payload?.routes?.checkInsToday}
                    icon={<UserCheck size={20} />}
                    iconTone="green"
                    label="Check-ins today"
                    value={formatNumber(stats.check_ins_today)}
                    note={(
                        <DeltaNote value={stats.check_ins_change} comparison="vs yesterday" />
                    )}
                />

                <DashboardMetricCard
                    href={payload?.routes?.activeMembers}
                    icon={<Users size={20} />}
                    iconTone="blue"
                    label="Active members"
                    value={formatNumber(stats.active_members)}
                    note={(
                        <DeltaNote value={stats.active_members_change} comparison="vs last 7 days" />
                    )}
                />

                {canViewFinance ? (
                    <DashboardMetricCard
                        href={payload?.routes?.revenue}
                        icon={<span className="od-currency-glyph">{currencySymbol}</span>}
                        iconTone="purple"
                        label="Revenue today"
                        value={formatMoney(stats.revenue_today)}
                        note={(
                            <DeltaNote value={stats.revenue_change} comparison="vs yesterday" />
                        )}
                    />
                ) : null}
            </section>

            <section className={classNames('od-main-grid', !canViewFinance && 'is-without-revenue')}>
                {canViewFinance ? (
                    <DashboardCard className="od-card-chart">
                        <DashboardCardHeader
                            title="Revenue momentum"
                            action={(
                                <div className="od-range-tabs" role="group" aria-label="Revenue range">
                                    {RANGE_OPTIONS.map((option) => (
                                        <button
                                            key={option.key}
                                            type="button"
                                            className={classNames('od-range-tab', revenueDays === option.key && 'is-active')}
                                            onClick={() => setRevenueDays(option.key)}
                                            aria-pressed={revenueDays === option.key}
                                        >
                                            {option.label}
                                        </button>
                                    ))}
                                </div>
                            )}
                        />

                        <div className="od-momentum-summary">
                            <div className="od-momentum-figure">
                                <strong>{formatMoney(momentum?.total)}</strong>
                                <span>This {momentumDays} days</span>
                            </div>
                            <div className="od-momentum-figure is-muted">
                                <strong>{formatMoney(momentum?.previous_total)}</strong>
                                <span>Previous {momentumDays} days</span>
                            </div>
                            {momentumChange === null || momentumChange === undefined ? null : (
                                <DeltaChip value={momentumChange} />
                            )}
                        </div>

                        <div className="od-chart-frame">
                            {mounted && (
                                <ResponsiveContainer width="100%" height="100%">
                                    <ComposedChart data={momentumPoints} margin={{ top: 8, right: 8, bottom: 0, left: 0 }}>
                                        <defs>
                                            <linearGradient id="odRevenueFill" x1="0" y1="0" x2="0" y2="1">
                                                <stop offset="0%" stopColor="rgba(0, 107, 255, 0.18)" />
                                                <stop offset="100%" stopColor="rgba(0, 107, 255, 0)" />
                                            </linearGradient>
                                        </defs>
                                        <CartesianGrid vertical={false} stroke="var(--od-grid)" strokeDasharray="4 6" />
                                        <XAxis
                                            dataKey="label"
                                            tickLine={false}
                                            axisLine={false}
                                            tick={{ fill: 'var(--od-faint)', fontSize: 12 }}
                                            dy={6}
                                            minTickGap={16}
                                        />
                                        <YAxis
                                            tickLine={false}
                                            axisLine={false}
                                            width={52}
                                            tick={{ fill: 'var(--od-faint)', fontSize: 12 }}
                                            tickFormatter={formatMoneyCompact}
                                        />
                                        <Tooltip content={<RevenueTooltip />} cursor={{ stroke: 'var(--od-grid-strong)', strokeDasharray: '4 4' }} />
                                        <Area
                                            type="linear"
                                            dataKey="current"
                                            stroke="none"
                                            fill="url(#odRevenueFill)"
                                            isAnimationActive={false}
                                        />
                                        <Line
                                            type="linear"
                                            dataKey="previous"
                                            stroke="var(--od-green)"
                                            strokeWidth={2}
                                            strokeDasharray="4 4"
                                            dot={showPointMarkers ? { r: 3, fill: 'var(--od-green)', strokeWidth: 0 } : false}
                                            activeDot={{ r: 5 }}
                                            isAnimationActive={false}
                                        />
                                        <Line
                                            type="linear"
                                            dataKey="current"
                                            stroke="var(--od-blue)"
                                            strokeWidth={2.5}
                                            dot={showPointMarkers ? { r: 3.5, fill: 'var(--od-blue)', strokeWidth: 0 } : false}
                                            activeDot={{ r: 6 }}
                                            isAnimationActive={false}
                                        />
                                    </ComposedChart>
                                </ResponsiveContainer>
                            )}
                        </div>

                        <div className="od-chart-legend">
                            <span className="od-legend-item">
                                <span className="od-legend-line is-current" />
                                This {momentumDays} days
                            </span>
                            <span className="od-legend-item">
                                <span className="od-legend-line is-previous" />
                                Previous {momentumDays} days
                            </span>
                        </div>
                    </DashboardCard>
                ) : null}

                <DashboardCard>
                    <DashboardCardHeader title="Right now" />

                    <div className="od-right-now">
                        <div className="od-gauge-block">
                            <p className="od-gauge-label">Live floor occupancy</p>
                            <OccupancyGauge
                                percent={occupancyPercent}
                                current={formatNumber(live.current_occupancy)}
                                max={formatNumber(live.max_capacity)}
                            />
                            <p className="od-gauge-caption">{formatPercent(occupancyPercent)} of capacity</p>
                        </div>

                        <div className="od-right-now-list">
                            <LiveStat
                                icon={<Users size={18} />}
                                tone="blue"
                                value={formatNumber(live.current_occupancy)}
                                label="Inside now"
                            />
                            <LiveStat
                                icon={<LogIn size={18} />}
                                tone="blue"
                                value={formatNumber(live.recent_check_ins)}
                                label={`Checked in (last ${toNumber(live.recent_window_minutes) || 15}m)`}
                            />
                            <LiveStat
                                icon={<ShieldCheck size={18} />}
                                tone="green"
                                value={formatPercent(live.quality_percentage)}
                                label="Check-in quality"
                            />
                        </div>
                    </div>
                </DashboardCard>

                <DashboardCard>
                    <DashboardCardHeader
                        title="Today's classes"
                        action={payload?.routes?.classesSchedule ? (
                            <a href={payload.routes.classesSchedule} className="od-card-link">
                                View schedule
                            </a>
                        ) : null}
                    />

                    {visibleClasses.length === 0 ? (
                        <p className="od-empty">No classes scheduled for today.</p>
                    ) : (
                        <ul className="od-class-list">
                            {visibleClasses.map((classItem) => (
                                <ClassRow
                                    key={classItem.id}
                                    classItem={classItem}
                                    formatNumber={formatNumber}
                                />
                            ))}
                        </ul>
                    )}

                    {hiddenClassCount > 0 ? (
                        payload?.routes?.classesSchedule ? (
                            <a href={payload.routes.classesSchedule} className="od-card-more">
                                + {hiddenClassCount} more {hiddenClassCount === 1 ? 'class' : 'classes'} today
                            </a>
                        ) : (
                            // No schedule link for staff who cannot open it,
                            // so this is plain text rather than a styled link.
                            <p className="od-empty">
                                + {hiddenClassCount} more {hiddenClassCount === 1 ? 'class' : 'classes'} today
                            </p>
                        )
                    ) : null}
                </DashboardCard>
            </section>

            <section className="od-lower-grid">
                <DashboardCard>
                    <DashboardCardHeader title="Needs your attention" />

                    {attention.length === 0 ? (
                        <p className="od-empty">Nothing needs your attention right now.</p>
                    ) : (
                        <ul className="od-attention-list">
                            {attention.map((item) => (
                                <AttentionRow
                                    key={item.key}
                                    item={item}
                                    formatNumber={formatNumber}
                                    formatMoney={formatMoney}
                                />
                            ))}
                        </ul>
                    )}
                </DashboardCard>

                <DashboardCard>
                    <DashboardCardHeader
                        title="Live activity"
                        action={(
                            <a href={payload?.routes?.dashboardActivity || '#'} className="od-card-link">
                                View all
                            </a>
                        )}
                    />

                    {activity.length === 0 ? (
                        <p className="od-empty">No check-ins yet today.</p>
                    ) : (
                        <>
                            <div className="od-table-scroll">
                                <table className="od-table">
                                    <thead>
                                        <tr>
                                            <th scope="col">Member</th>
                                            <th scope="col">Activity</th>
                                            <th scope="col">Time</th>
                                            <th scope="col">Entry</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {visibleActivity.map((item) => {
                                            const meta = EVENT_META[item.event_type] || EVENT_META.check_in;
                                            const Icon = meta.Icon;

                                            return (
                                                <tr key={item.id}>
                                                    <td>
                                                        <div className="od-member-cell">
                                                            <span className="od-avatar">{item.initials || '?'}</span>
                                                            <span className="od-member-name">{item.name}</span>
                                                        </div>
                                                    </td>
                                                    <td>
                                                        <span className={classNames('od-pill', `is-${meta.tone}`)}>
                                                            <Icon size={13} />
                                                            {meta.label}
                                                        </span>
                                                        {item.failure_reason ? (
                                                            <span className="od-cell-note">{item.failure_reason}</span>
                                                        ) : null}
                                                    </td>
                                                    <td className="od-cell-muted">{item.time || '—'}</td>
                                                    <td className="od-cell-muted">{item.entry || '—'}</td>
                                                </tr>
                                            );
                                        })}
                                    </tbody>
                                </table>
                            </div>

                            {activity.length > ACTIVITY_ROWS_COLLAPSED ? (
                                <button
                                    type="button"
                                    className="od-card-more is-button"
                                    onClick={() => setActivityExpanded((current) => !current)}
                                >
                                    {activityExpanded ? 'Show less' : 'Show more'}
                                    <ChevronDown size={15} className={activityExpanded ? 'od-chevron-up' : undefined} />
                                </button>
                            ) : null}
                        </>
                    )}
                </DashboardCard>
            </section>
        </div>
    );
};

const DashboardCard = ({ children, className = '' }) => (
    <article className={classNames('od-card', className)}>
        {children}
    </article>
);

const DashboardCardHeader = ({ title, action }) => (
    <header className="od-card-head">
        <h2 className="od-card-title">{title}</h2>
        {action}
    </header>
);

const DashboardMetricCard = ({
    href,
    icon,
    iconTone = 'blue',
    label,
    value,
    note,
    trailing,
    accent = false,
    children,
}) => (
    <a href={href || '#'} className={classNames('od-stat', accent && 'is-accent')}>
        <div className="od-stat-top">
            <span className={classNames('od-stat-icon', `is-${iconTone}`)}>{icon}</span>
            <div className="od-stat-copy">
                <div className="od-stat-label-row">
                    <p className="od-stat-label">{label}</p>
                    {trailing}
                </div>
                <p className="od-stat-value">{value}</p>
                {note ? <div className="od-stat-note">{note}</div> : null}
            </div>
        </div>
        {children}
    </a>
);

const DeltaChip = ({ value }) => {
    const positive = toNumber(value) >= 0;
    const Icon = positive ? ArrowUpRight : ArrowDownRight;

    return (
        <span className={classNames('od-delta-chip', positive ? 'is-up' : 'is-down')}>
            <Icon size={14} />
            {formatPercent(Math.abs(toNumber(value)))}
        </span>
    );
};

const DeltaNote = ({ value, comparison }) => {
    const amount = toNumber(value);
    const positive = amount >= 0;
    const Icon = positive ? ArrowUpRight : ArrowDownRight;

    return (
        <>
            <span className={classNames('od-delta', positive ? 'is-up' : 'is-down')}>
                <Icon size={14} />
                {formatPercent(Math.abs(amount))}
            </span>
            <span className="od-delta-comparison">{comparison}</span>
        </>
    );
};

const PulseStrip = ({ items, formatNumber }) => {
    if (!items || items.length === 0) {
        return null;
    }

    return (
        <section className="od-pulse">
            <h2 className="od-pulse-title">Owner pulse</h2>
            <div className="od-pulse-items">
                {items.map((item) => {
                    const Icon = PULSE_ICONS[item.icon] || CalendarClock;
                    const tone = PULSE_TONES[item.icon] || 'blue';
                    const content = (
                        <>
                            <span className={classNames('od-pulse-icon', `is-${tone}`)}>
                                <Icon size={19} />
                            </span>
                            <span className="od-pulse-copy">
                                <span className="od-pulse-line">
                                    <strong>{formatNumber(item.count)}</strong> {item.label}
                                </span>
                                <span className="od-pulse-detail">{item.detail}</span>
                            </span>
                        </>
                    );

                    // The server leaves url out when this staff member cannot
                    // open the page, so the figure shows without a dead link.
                    if (!item.url) {
                        return (
                            <div key={item.key} className="od-pulse-item">
                                {content}
                            </div>
                        );
                    }

                    return (
                        <a key={item.key} href={item.url} className="od-pulse-item">
                            {content}
                            <ChevronRight size={17} className="od-pulse-chevron" />
                        </a>
                    );
                })}
            </div>
        </section>
    );
};

const OccupancyGauge = ({ percent, current, max }) => {
    const radius = 52;
    const circumference = 2 * Math.PI * radius;
    const filled = (clamp(percent, 0, 100) / 100) * circumference;

    return (
        <div className="od-gauge">
            <svg viewBox="0 0 128 128" role="presentation">
                <circle
                    cx="64"
                    cy="64"
                    r={radius}
                    fill="none"
                    stroke="var(--od-gauge-track)"
                    strokeWidth="14"
                />
                <circle
                    cx="64"
                    cy="64"
                    r={radius}
                    fill="none"
                    stroke="var(--od-blue)"
                    strokeWidth="14"
                    strokeLinecap="round"
                    strokeDasharray={`${filled} ${circumference - filled}`}
                    transform="rotate(-90 64 64)"
                />
            </svg>
            <div className="od-gauge-centre">
                <strong>{current}</strong>
                <span>/ {max}</span>
            </div>
        </div>
    );
};

const LiveStat = ({ icon, tone, value, label }) => (
    <div className="od-live-stat">
        <span className={classNames('od-live-stat-icon', `is-${tone}`)}>{icon}</span>
        <div>
            <p className="od-live-stat-value">{value}</p>
            <p className="od-live-stat-label">{label}</p>
        </div>
    </div>
);

const ClassRow = ({ classItem, formatNumber }) => {
    const fill = clamp(toNumber(classItem.fill_percentage), 0, 100);
    const spots = toNumber(classItem.available_spots);

    const badge = spots === 0
        ? { label: 'Full', tone: 'risk' }
        : fill >= 90
            ? { label: 'Almost full', tone: 'warn' }
            : { label: 'Spaces', tone: 'good' };

    return (
        <li className="od-class-row">
            <div className="od-class-time">
                <strong>{classItem.time_label || '--:--'}</strong>
                {toNumber(classItem.duration_minutes) > 0 ? (
                    <span>{formatNumber(classItem.duration_minutes)} min</span>
                ) : null}
            </div>

            <div className="od-class-main">
                <p className="od-class-name">{classItem.name}</p>
                {classItem.trainer ? <p className="od-class-trainer">{classItem.trainer}</p> : null}
            </div>

            <div className="od-class-fill">
                <p className="od-class-count">
                    {formatNumber(classItem.booked_count)} / {formatNumber(classItem.max_capacity)}
                </p>
                <div className="od-class-bar">
                    <span style={{ width: `${fill}%` }} />
                </div>
            </div>

            <span className={classNames('od-pill', `is-${badge.tone}`)}>{badge.label}</span>
        </li>
    );
};

const AttentionRow = ({ item, formatNumber, formatMoney }) => {
    const Icon = PULSE_ICONS[item.icon] || CalendarClock;
    const tone = PULSE_TONES[item.icon] || 'blue';

    const detail = item.amount !== null && item.amount !== undefined
        ? `${formatMoney(item.amount)} ${item.amount_suffix || ''}`.trim()
        : item.detail;

    const content = (
        <>
            <span className={classNames('od-attention-icon', `is-${tone}`)}>
                <Icon size={19} />
            </span>
            <span className="od-attention-copy">
                <span className="od-attention-title">
                    {item.count === null || item.count === undefined
                        ? item.title
                        : <><strong>{formatNumber(item.count)}</strong> {item.title}</>}
                </span>
                {detail ? <span className="od-attention-detail">{detail}</span> : null}
            </span>
        </>
    );

    // No url means this staff member cannot open the page behind the item,
    // so it is shown as information rather than as a link that answers 403.
    if (!item.url) {
        return (
            <li>
                <div className="od-attention-row">{content}</div>
            </li>
        );
    }

    return (
        <li>
            <a href={item.url} className="od-attention-row">
                {content}
                <ChevronRight size={17} className="od-attention-chevron" />
            </a>
        </li>
    );
};

const readDashboardPayload = () => {
    const payloadNode = document.getElementById('modern-dashboard-data');
    if (!payloadNode) {
        return {};
    }

    try {
        return JSON.parse(payloadNode.textContent || '{}');
    } catch {
        return {};
    }
};

export const mountModernDashboard = (mountNode) => {
    if (!mountNode) {
        return;
    }

    if (!mountNode._modernDashboardRoot) {
        mountNode._modernDashboardRoot = createRoot(mountNode);
    }

    mountNode._modernDashboardRoot.render(<ModernDashboard payload={readDashboardPayload()} />);
};
