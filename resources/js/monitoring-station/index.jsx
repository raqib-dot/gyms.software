import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { createRoot } from 'react-dom/client';
import {
    AlertTriangle,
    ArrowLeftRight,
    Ban,
    CalendarClock,
    Camera,
    ChevronRight,
    Clock,
    CreditCard,
    Fingerprint,
    Filter,
    Hand,
    KeyRound,
    ListChecks,
    Monitor,
    Printer,
    QrCode,
    RefreshCw,
    Search,
    ShieldAlert,
    ShieldCheck,
    Siren,
    Tv,
    User,
    UserCheck,
    Users,
    X,
} from 'lucide-react';

import '../../css/monitoring-station.css';

// ─── Constants ───────────────────────────────────────────────────────────────

const POLL_INTERVAL_MS = 15000;
const INSIDE_GRID_LIMIT = 16;
const RECENT_ARRIVALS_LIMIT = 5;

const FEED_FILTERS = [
    { key: 'all', label: 'All' },
    { key: 'granted', label: 'Granted' },
    { key: 'held', label: 'On hold' },
    { key: 'passback', label: 'Already in' },
    { key: 'failed', label: 'Failed' },
];

const OUTCOME_META = {
    granted: { label: 'Granted', tone: 'good' },
    // A sign-in the desk stopped on purpose — never labelled a failure.
    held: { label: 'ON HOLD CANNOT EXIT', tone: 'warn' },
    released: { label: 'HOLD RELEASED', tone: 'release' },
    // Nothing is wrong with the membership — somebody used a PIN that is
    // already inside — so this never wears the failure red.
    passback: { label: 'ALREADY SIGNED IN — ENTRY DENIED', tone: 'passback' },
    failed: { label: 'Failed', tone: 'risk' },
    checked_out: { label: 'Signed out', tone: 'muted' },
};

const METHOD_ICONS = {
    fingerprint: Fingerprint,
    biometric: Fingerprint,
    pin: KeyRound,
    'qr code': QrCode,
    qr: QrCode,
    card: CreditCard,
    rfid: CreditCard,
    nfc: CreditCard,
};

// ─── Helpers ─────────────────────────────────────────────────────────────────

const readPayload = () => {
    const node = document.getElementById('monitoring-station-data');
    if (!node) return {};

    try {
        return JSON.parse(node.textContent || '{}');
    } catch {
        return {};
    }
};

const csrfToken = () =>
    document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';

const methodIcon = (method) => {
    if (!method) return null;

    return METHOD_ICONS[method.toLowerCase()] ?? null;
};

const formatClock = (date) =>
    [date.getHours(), date.getMinutes(), date.getSeconds()]
        .map((part) => String(part).padStart(2, '0'))
        .join(':');

// ─── Shared pieces ───────────────────────────────────────────────────────────

function Avatar({ name, initials, photoUrl, size = 'md' }) {
    const [failed, setFailed] = useState(false);
    const showPhoto = Boolean(photoUrl) && !failed;

    return (
        <span className={`ms-avatar ms-avatar-${size}`}>
            {showPhoto ? (
                <img src={photoUrl} alt={name} onError={() => setFailed(true)} />
            ) : (
                <span className="ms-avatar-initials">{initials || '?'}</span>
            )}
        </span>
    );
}

function OutcomeBadge({ outcome }) {
    const meta = OUTCOME_META[outcome] ?? OUTCOME_META.granted;

    return <span className={`ms-badge ms-badge-${meta.tone}`}>{meta.label}</span>;
}

/**
 * What a site visitor signed in as, next to a name the desk has never seen.
 * Emergency services carry the amber the rest do not: an ambulance crew in the
 * building is the one arrival nobody should have to scroll to find.
 */
function VisitorBadge({ category }) {
    if (!category?.label) {
        return null;
    }

    return (
        <span className={`ms-badge ms-badge-${category.key === 'emergency' ? 'warn' : 'muted'}`}>
            {category.label}
        </span>
    );
}

// ─── Station bar ─────────────────────────────────────────────────────────────

function StationBar({ gymName, clock, devicesOnline, autoRefresh, onToggleRefresh, stationMode, onToggleStationMode }) {
    return (
        <div className="ms-bar">
            <h1 className="ms-bar-title">Front desk monitoring station</h1>

            <span className="ms-live">
                <span className="ms-live-dot" />
                Live
            </span>

            <span className="ms-bar-gym">{gymName}</span>

            <span className="ms-bar-sep" />

            <span className="ms-bar-item">
                <Clock size={15} />
                <span className="ms-clock">{clock}</span>
            </span>

            <button
                type="button"
                className={`ms-bar-toggle${autoRefresh ? ' is-on' : ''}`}
                onClick={onToggleRefresh}
                aria-pressed={autoRefresh}
            >
                <span className="ms-bar-toggle-dot" />
                {autoRefresh ? 'Auto-refresh on' : 'Auto-refresh off'}
            </button>

            <span className="ms-bar-item">
                <Camera size={15} />
                {devicesOnline} {devicesOnline === 1 ? 'device' : 'devices'} online
            </span>

            <button type="button" className="ms-btn ms-btn-outline ms-bar-action" onClick={onToggleStationMode}>
                <Tv size={15} />
                {stationMode ? 'Exit station mode' : 'Station mode'}
            </button>
        </div>
    );
}

// ─── Stat tiles ──────────────────────────────────────────────────────────────

function StatTiles({ stats }) {
    const capacity = stats.capacity ?? 0;
    const percent = stats.capacity_percent ?? 0;

    return (
        <div className="ms-tiles">
            <div className="ms-tile">
                <span className="ms-tile-icon is-blue"><Users size={20} /></span>
                <div>
                    <div className="ms-tile-value">{stats.inside_now ?? 0}</div>
                    <div className="ms-tile-label">Inside now</div>
                </div>
            </div>

            <div className="ms-tile">
                <span className="ms-tile-icon is-green"><UserCheck size={20} /></span>
                <div>
                    <div className="ms-tile-value">{stats.check_ins_today ?? 0}</div>
                    <div className="ms-tile-label">Check-ins today</div>
                </div>
            </div>

            <div className="ms-tile">
                <span className="ms-tile-icon is-amber"><Hand size={20} /></span>
                <div>
                    <div className="ms-tile-value">{stats.on_hold ?? 0}</div>
                    <div className="ms-tile-label">On hold</div>
                </div>
            </div>

            <div className="ms-tile ms-tile-wide">
                <span className="ms-tile-icon is-violet"><Users size={20} /></span>
                <div>
                    <div className="ms-tile-value">{capacity}</div>
                    <div className="ms-tile-label">Capacity</div>
                </div>
                <div className="ms-tile-meter">
                    <div className="ms-meter">
                        <span style={{ width: `${percent}%` }} />
                    </div>
                    <div className="ms-tile-meter-label">
                        {stats.inside_now ?? 0} / {capacity} ({percent}%)
                    </div>
                </div>
            </div>
        </div>
    );
}

// ─── Live entry feed ─────────────────────────────────────────────────────────

function EntryFeed({ entries, filter, onFilterChange, selectedId, onSelect, activityUrl }) {
    const visible = useMemo(() => {
        if (filter === 'all') return entries;

        return entries.filter((entry) => entry.outcome === filter);
    }, [entries, filter]);

    return (
        <section className="ms-card ms-feed">
            <header className="ms-card-head">
                <h2 className="ms-card-title">Live entry feed</h2>
                <Filter size={16} className="ms-card-head-icon" />
            </header>

            <div className="ms-pills">
                {FEED_FILTERS.map((option) => (
                    <button
                        key={option.key}
                        type="button"
                        className={`ms-pill ms-pill-${option.key}${filter === option.key ? ' is-active' : ''}`}
                        onClick={() => onFilterChange(option.key)}
                    >
                        {option.label}
                    </button>
                ))}
            </div>

            <div className="ms-feed-list">
                {visible.length === 0 ? (
                    <p className="ms-empty">Nothing here yet today.</p>
                ) : (
                    visible.map((entry) => (
                        <button
                            key={entry.id}
                            type="button"
                            className={`ms-feed-row${entry.id === selectedId ? ' is-selected' : ''}`}
                            onClick={() => onSelect(entry.id)}
                        >
                            <Avatar
                                name={entry.name}
                                initials={entry.initials}
                                photoUrl={entry.photo_url}
                                size="lg"
                            />
                            <span className="ms-feed-body">
                                <span className="ms-feed-name">{entry.name}</span>
                                <VisitorBadge category={entry.visitor_category} />
                                <OutcomeBadge outcome={entry.outcome} />
                                {entry.hold_note ? (
                                    <span className="ms-feed-note">{entry.hold_note}</span>
                                ) : null}
                            </span>
                            <span className="ms-feed-meta">
                                <span className="ms-feed-time">{entry.time}</span>
                                <span className={`ms-dot ms-dot-${OUTCOME_META[entry.outcome]?.tone ?? 'good'}`} />
                            </span>
                        </button>
                    ))
                )}
            </div>

            <a className="ms-feed-link" href={activityUrl}>
                View full entry log
                <ChevronRight size={15} />
            </a>
        </section>
    );
}

// ─── Focus panel ─────────────────────────────────────────────────────────────

function PhotoPane({ label, sublabel, url, fallbackInitials, missingText }) {
    const [failed, setFailed] = useState(false);

    useEffect(() => {
        setFailed(false);
    }, [url]);

    return (
        <div className="ms-photo">
            <div className="ms-photo-label">{label}</div>
            {sublabel ? <div className="ms-photo-sublabel">{sublabel}</div> : null}
            <div className="ms-photo-frame">
                {url && !failed ? (
                    <img src={url} alt={label} onError={() => setFailed(true)} />
                ) : (
                    <div className="ms-photo-missing">
                        <span className="ms-photo-missing-initials">{fallbackInitials || <User size={26} />}</span>
                        <span>{missingText}</span>
                    </div>
                )}
            </div>
        </div>
    );
}

function MetaCell({ icon: Icon, label, value, tone }) {
    return (
        <div className="ms-meta-cell">
            <Icon size={16} className={`ms-meta-icon${tone ? ` is-${tone}` : ''}`} />
            <div>
                <div className="ms-meta-label">{label}</div>
                <div className={`ms-meta-value${tone ? ` is-${tone}` : ''}`}>{value}</div>
            </div>
        </div>
    );
}

function FocusPanel({ entry, canReview, onDecide, pendingDecision }) {
    const [swapped, setSwapped] = useState(false);
    const [holdFormOpen, setHoldFormOpen] = useState(false);
    const [holdNote, setHoldNote] = useState('');

    useEffect(() => {
        setSwapped(false);
        setHoldFormOpen(false);
        setHoldNote('');
    }, [entry?.id]);

    if (!entry) {
        return (
            <section className="ms-card ms-focus">
                <p className="ms-empty ms-empty-tall">
                    Pick an entry from the feed to see the member and their check-in photo.
                </p>
            </section>
        );
    }

    const MethodIcon = methodIcon(entry.method) ?? ShieldCheck;
    const outcome = OUTCOME_META[entry.outcome] ?? OUTCOME_META.granted;

    const heading = entry.event_type === 'check_out'
        ? 'Just signed out'
        : entry.outcome === 'held'
            ? 'Stopped at the kiosk'
            : entry.outcome === 'passback'
                ? 'Turned away — already signed in'
                : entry.event_type === 'failed_check_in'
                    ? 'Entry attempt failed'
                    : 'Just checked in';

    const signupPane = (
        <PhotoPane
            label="Signup photo"
            sublabel={entry.member_since ? `Joined ${entry.member_since}` : null}
            url={entry.photo_url}
            fallbackInitials={entry.initials}
            missingText="No signup photo"
        />
    );

    const capturePane = (
        <PhotoPane
            label="Live check-in capture"
            sublabel={entry.capture?.terminal ?? entry.location}
            url={entry.capture?.url}
            fallbackInitials={null}
            missingText="No camera capture for this entry"
        />
    );

    const note = entry.hold_note ?? entry.failure_reason;

    return (
        <section className="ms-card ms-focus">
            <header className="ms-focus-head">
                <span className="ms-focus-kicker">{heading}</span>
                <span className="ms-focus-time">{entry.time_label}</span>
            </header>

            <div className="ms-focus-name-row">
                <h2 className="ms-focus-name">{entry.name}</h2>
                <VisitorBadge category={entry.visitor_category} />
                {entry.member_held ? (
                    <span className="ms-status ms-status-warn">
                        <Hand size={15} />
                        Held at desk
                    </span>
                ) : (
                    <span className={`ms-status ms-status-${outcome.tone}`}>
                        {entry.outcome === 'failed' || entry.outcome === 'passback'
                            ? <Ban size={15} />
                            : <ShieldCheck size={15} />}
                        {entry.outcome === 'failed'
                            ? 'Access denied'
                            : entry.outcome === 'passback'
                                ? 'Already signed in — entry denied'
                                : entry.outcome === 'held'
                                    ? 'On hold — cannot exit'
                                    : entry.outcome === 'released'
                                        ? 'Hold released'
                                        : entry.outcome === 'checked_out'
                                            ? 'Signed out'
                                            : 'Access granted'}
                    </span>
                )}
            </div>

            {entry.member_held ? (
                <p className="ms-hold-banner">
                    <Hand size={15} />
                    <span>
                        Stopped at the sign-in and sign-out kiosks
                        {entry.hold?.since ? ` since ${entry.hold.since}` : ''}
                        {entry.hold?.by ? ` by ${entry.hold.by}` : ''}
                        {entry.hold?.reason ? `: ${entry.hold.reason}` : '.'}
                        {' '}Release the hold and ask them to sign in again.
                    </span>
                </p>
            ) : null}

            <div className="ms-photos">
                {swapped ? capturePane : signupPane}
                <button
                    type="button"
                    className="ms-swap"
                    onClick={() => setSwapped((value) => !value)}
                    aria-label="Swap photo order"
                >
                    <ArrowLeftRight size={17} />
                </button>
                {swapped ? signupPane : capturePane}
            </div>

            <div className="ms-meta">
                <MetaCell
                    icon={CreditCard}
                    label="Membership"
                    value={entry.membership
                        ? `${entry.membership.plan} · ${entry.membership.status}`
                        : entry.is_guest ? 'Guest visit' : 'No active membership'}
                />
                <MetaCell
                    icon={MethodIcon}
                    label="Access method"
                    value={entry.method ?? 'Front desk'}
                />
                <MetaCell
                    icon={CalendarClock}
                    label="Last visit"
                    value={entry.last_visit ?? 'First visit'}
                />
                <MetaCell
                    icon={ShieldAlert}
                    label="Note"
                    value={note ?? 'Nothing flagged'}
                    tone={note ? 'risk' : undefined}
                />
            </div>

            {entry.decision ? (
                <p className="ms-decision">
                    {entry.decision.note}
                    {entry.decision.by ? ` — ${entry.decision.by}` : ''}
                </p>
            ) : null}

            {holdFormOpen ? (
                <div className="ms-hold-form">
                    <label className="ms-hold-form-label" htmlFor="ms-hold-note">Why are they being held?</label>
                    <textarea
                        id="ms-hold-note"
                        className="ms-hold-form-input"
                        rows={2}
                        value={holdNote}
                        placeholder="The member never sees this — it is for whoever is on the desk."
                        onChange={(event) => setHoldNote(event.target.value)}
                    />
                    <div className="ms-hold-form-actions">
                        <button
                            type="button"
                            className="ms-btn ms-btn-hold"
                            disabled={Boolean(pendingDecision)}
                            onClick={() => {
                                onDecide(entry, 'held', holdNote);
                                setHoldFormOpen(false);
                                setHoldNote('');
                            }}
                        >
                            <Hand size={17} />
                            Hold at desk
                        </button>
                        <button type="button" className="ms-btn ms-btn-outline" onClick={() => setHoldFormOpen(false)}>
                            Cancel
                        </button>
                    </div>
                </div>
            ) : null}

            <div className="ms-actions">
                {entry.member_held ? (
                    <button
                        type="button"
                        className="ms-btn ms-btn-release"
                        disabled={!canReview || Boolean(pendingDecision)}
                        onClick={() => onDecide(entry, 'released')}
                    >
                        <Hand size={17} />
                        Release hold
                    </button>
                ) : (
                    <button
                        type="button"
                        className="ms-btn ms-btn-hold"
                        disabled={!canReview || Boolean(pendingDecision) || entry.is_guest || holdFormOpen}
                        onClick={() => setHoldFormOpen(true)}
                        title={entry.is_guest ? 'Guest entries have no member account to hold' : undefined}
                    >
                        <Hand size={17} />
                        Hold at desk
                    </button>
                )}
                {entry.member_url ? (
                    <a className="ms-btn ms-btn-outline" href={entry.member_url}>
                        <User size={17} />
                        View member
                    </a>
                ) : (
                    <span className="ms-btn ms-btn-outline is-disabled">
                        <User size={17} />
                        View member
                    </span>
                )}
            </div>
        </section>
    );
}

// ─── Inside now ──────────────────────────────────────────────────────────────

function InsideNow({ people, onRefresh, refreshing, membersUrl, onRollCall }) {
    const [query, setQuery] = useState('');

    const matches = useMemo(() => {
        const needle = query.trim().toLowerCase();
        if (!needle) return people;

        return people.filter((person) => person.name.toLowerCase().includes(needle));
    }, [people, query]);

    const grid = matches.slice(0, INSIDE_GRID_LIMIT);
    const overflow = matches.length - grid.length;

    return (
        <section className="ms-card">
            <header className="ms-card-head">
                <h2 className="ms-card-title">Inside now</h2>
                <button
                    type="button"
                    className="ms-icon-btn"
                    onClick={onRefresh}
                    aria-label="Refresh who is inside"
                >
                    <RefreshCw size={16} className={refreshing ? 'ms-spin' : undefined} />
                </button>
            </header>

            <label className="ms-search">
                <Search size={15} />
                <input
                    type="search"
                    value={query}
                    placeholder="Search members inside..."
                    onChange={(event) => setQuery(event.target.value)}
                />
            </label>

            {matches.length === 0 ? (
                <p className="ms-empty">
                    {people.length === 0 ? 'Nobody is in the gym right now.' : 'No match for that name.'}
                </p>
            ) : (
                <>
                    <div className="ms-face-grid">
                        {grid.map((person) => (
                            <span key={person.id} title={`${person.name} · in since ${person.since ?? '—'}`}>
                                <Avatar
                                    name={person.name}
                                    initials={person.initials}
                                    photoUrl={person.photo_url}
                                />
                            </span>
                        ))}
                        {overflow > 0 ? <span className="ms-face-more">+{overflow}</span> : null}
                    </div>

                    <p className="ms-inside-count">
                        <strong>{people.length}</strong> {people.length === 1 ? 'member' : 'members'} currently in the gym
                    </p>
                </>
            )}

            <div className="ms-inside-actions">
                <a className="ms-btn ms-btn-outline" href={membersUrl}>
                    <Users size={16} />
                    View all
                </a>
                <button type="button" className="ms-btn ms-btn-alarm" onClick={onRollCall}>
                    <Siren size={16} />
                    Emergency roll call
                </button>
            </div>
        </section>
    );
}

// ─── Attention required ──────────────────────────────────────────────────────

function AttentionList({ items, onSelectEntry, onReleaseHold, releasingMemberId, onResetPresence, resettingMemberId }) {
    return (
        <section className="ms-card">
            <header className="ms-card-head">
                <span className="ms-head-icon is-risk"><AlertTriangle size={15} /></span>
                <h2 className="ms-card-title">Attention required</h2>
            </header>

            {items.length === 0 ? (
                <p className="ms-empty">Nothing needs attention.</p>
            ) : (
                <ul className="ms-attention">
                    {items.map((item) => (
                        <li key={item.id}>
                            <div className="ms-attention-line">
                                <button
                                    type="button"
                                    className={`ms-attention-row is-${item.kind}`}
                                    onClick={() => onSelectEntry(item.check_in_id)}
                                    disabled={!item.check_in_id}
                                >
                                    {item.kind === 'hold'
                                        ? <Hand size={16} className="ms-attention-icon" />
                                        : <AlertTriangle size={16} className="ms-attention-icon" />}
                                    <span className="ms-attention-body">
                                        <span className="ms-attention-title">{item.title}</span>
                                        <span className="ms-attention-meta">{item.meta}</span>
                                    </span>
                                    <span className="ms-attention-time">{item.time}</span>
                                    <ChevronRight size={15} className="ms-attention-chevron" />
                                </button>
                                {item.kind === 'hold' && item.member_id ? (
                                    <button
                                        type="button"
                                        className="ms-attention-release"
                                        onClick={() => onReleaseHold(item.member_id)}
                                        disabled={releasingMemberId === item.member_id}
                                    >
                                        Release
                                    </button>
                                ) : null}

                                {item.kind === 'passback' && item.member_id ? (
                                    <button
                                        type="button"
                                        className="ms-attention-release"
                                        onClick={() => onResetPresence(item.member_id)}
                                        disabled={resettingMemberId === item.member_id}
                                    >
                                        Sign out
                                    </button>
                                ) : null}
                            </div>
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}

// ─── Station health ──────────────────────────────────────────────────────────

/**
 * Closing the day by hand, because a 24-hour gym has no midnight to lean on.
 *
 * Nothing is deleted: the board simply starts reading from the moment this
 * runs. Anyone still on the roster has to be signed off by typing confirm,
 * since some of them may really be on the floor and a silent sweep would
 * record a departure that never happened.
 */
function EndOfDayCard({ endOfDay, insideNow, onRun, running, error }) {
    const [open, setOpen] = useState(false);
    const [typed, setTyped] = useState('');

    const stillInside = insideNow.length;
    const needsConfirmation = stillInside > 0;
    const ready = !needsConfirmation || typed.trim().toLowerCase() === 'confirm';

    const close = () => {
        setOpen(false);
        setTyped('');
    };

    const run = async () => {
        const done = await onRun(typed);
        if (done) close();
    };

    return (
        <section className="ms-card ms-eod">
            <header className="ms-card-head">
                <span className="ms-head-icon"><CalendarClock size={15} /></span>
                <h2 className="ms-card-title">End of day</h2>
                {endOfDay?.last_run_label ? (
                    <span className="ms-eod-last">
                        Last run {endOfDay.last_run_label}
                        {endOfDay.last_run_by ? ` by ${endOfDay.last_run_by}` : ''}
                    </span>
                ) : null}
            </header>

            <p className="ms-eod-copy">
                Starts the board fresh from now. Every entry is kept — reports, visit counts
                and entry photos all still read them.
            </p>

            {open ? (
                <div className="ms-eod-panel">
                    {needsConfirmation ? (
                        <>
                            <p className="ms-eod-warn">
                                {stillInside === 1
                                    ? '1 member is still listed as inside the gym.'
                                    : `${stillInside} members are still listed as inside the gym.`}
                                {' '}Walk the floor first. Signing them out closes their visit at this time.
                            </p>

                            <ul className="ms-eod-list">
                                {insideNow.map((person) => (
                                    <li key={person.id}>
                                        <span className="ms-eod-name">{person.name}</span>
                                        {person.since ? <span className="ms-eod-since">since {person.since}</span> : null}
                                    </li>
                                ))}
                            </ul>

                            <label className="ms-eod-label" htmlFor="ms-eod-confirm">
                                Type <strong>confirm</strong> to verify they have left
                            </label>
                            <input
                                id="ms-eod-confirm"
                                className="ms-eod-input"
                                value={typed}
                                onChange={(event) => setTyped(event.target.value)}
                                placeholder="confirm"
                                autoComplete="off"
                                spellCheck={false}
                            />
                        </>
                    ) : (
                        <p className="ms-eod-warn">
                            Nobody is on the roster, so this only clears the board.
                        </p>
                    )}

                    {error ? <p className="ms-eod-error">{error}</p> : null}

                    <div className="ms-eod-actions">
                        <button type="button" className="ms-eod-cancel" onClick={close} disabled={running}>
                            Cancel
                        </button>
                        <button type="button" className="ms-eod-run" onClick={run} disabled={!ready || running}>
                            {running ? 'Closing the day...' : 'End the day'}
                        </button>
                    </div>
                </div>
            ) : (
                <button type="button" className="ms-eod-open" onClick={() => setOpen(true)}>
                    Run end of day
                </button>
            )}
        </section>
    );
}

const DEVICE_ICONS = {
    kiosk: Monitor,
    biometric_scanner: Fingerprint,
    'biometric scanner': Fingerprint,
    card_reader: CreditCard,
    'card reader': CreditCard,
    turnstile_controller: ShieldCheck,
    'turnstile controller': ShieldCheck,
};

function StationHealth({ devices }) {
    return (
        <section className="ms-card">
            <header className="ms-card-head">
                <span className="ms-head-icon is-blue"><ListChecks size={15} /></span>
                <h2 className="ms-card-title">Station health</h2>
            </header>

            {devices.length === 0 ? (
                <p className="ms-empty">No devices set up for this gym yet.</p>
            ) : (
                <ul className="ms-devices">
                    {devices.map((device) => {
                        const Icon = DEVICE_ICONS[device.type] ?? Monitor;
                        const tone = device.state === 'online'
                            ? 'good'
                            : device.state === 'stale' || device.state === 'maintenance'
                                ? 'warn'
                                : 'risk';

                        return (
                            <li key={device.id} className="ms-device">
                                <Icon size={16} className="ms-device-icon" />
                                <span className="ms-device-name">
                                    {device.name}
                                    {device.location ? <em>{device.location}</em> : null}
                                </span>
                                <span className={`ms-device-state is-${tone}`}>
                                    <span className={`ms-dot ms-dot-${tone}`} />
                                    {device.label}
                                </span>
                            </li>
                        );
                    })}
                </ul>
            )}
        </section>
    );
}

// ─── Recent arrivals ─────────────────────────────────────────────────────────

function RecentArrivals({ entries, selectedId, onSelect }) {
    const arrivals = entries
        .filter((entry) => entry.event_type !== 'check_out')
        .slice(0, RECENT_ARRIVALS_LIMIT);

    return (
        <section className="ms-card ms-arrivals">
            <header className="ms-card-head">
                <h2 className="ms-card-title">Recent arrivals</h2>
            </header>

            {arrivals.length === 0 ? (
                <p className="ms-empty">Nobody has arrived yet today.</p>
            ) : (
                <div className="ms-arrival-row">
                    {arrivals.map((entry) => (
                        <button
                            key={entry.id}
                            type="button"
                            className={`ms-arrival${entry.id === selectedId ? ' is-selected' : ''}`}
                            onClick={() => onSelect(entry.id)}
                        >
                            <Avatar
                                name={entry.name}
                                initials={entry.initials}
                                photoUrl={entry.photo_url}
                                size="lg"
                            />
                            <span className="ms-arrival-body">
                                <span className="ms-arrival-name">{entry.name}</span>
                                <span className="ms-arrival-time">{entry.relative}</span>
                                <OutcomeBadge outcome={entry.outcome} />
                            </span>
                        </button>
                    ))}
                </div>
            )}
        </section>
    );
}

// ─── Hourly chart ────────────────────────────────────────────────────────────

function HourlyChart({ buckets }) {
    const counts = buckets.map((bucket) => bucket.count);
    const total = counts.reduce((sum, value) => sum + value, 0);
    const peak = Math.max(1, ...counts);
    const ceiling = Math.ceil(peak / 5) * 5 || 5;

    return (
        <section className="ms-card ms-chart">
            <header className="ms-card-head">
                <h2 className="ms-card-title">Check-ins (last 12 hours)</h2>
                <div className="ms-chart-total">
                    <span>Total</span>
                    <strong>{total}</strong>
                </div>
            </header>

            <div className="ms-chart-body">
                <div className="ms-chart-axis">
                    <span>{ceiling}</span>
                    <span>{Math.round(ceiling / 2)}</span>
                    <span>0</span>
                </div>
                <div className="ms-chart-plot">
                    {buckets.map((bucket, index) => (
                        <div className="ms-chart-col" key={`${bucket.label}-${index}`}>
                            <div className="ms-chart-bar-track">
                                <span
                                    className={`ms-chart-bar${bucket.count === peak && bucket.count > 0 ? ' is-peak' : ''}`}
                                    style={{ height: `${(bucket.count / ceiling) * 100}%` }}
                                    title={`${bucket.count} at ${bucket.label}:00`}
                                />
                            </div>
                            <span className="ms-chart-label">{bucket.label}</span>
                        </div>
                    ))}
                </div>
            </div>
        </section>
    );
}

// ─── Roll call ───────────────────────────────────────────────────────────────

function RollCall({ people, gymName, clock, onClose }) {
    const [checked, setChecked] = useState(() => new Set());

    useEffect(() => {
        const onKey = (event) => {
            if (event.key === 'Escape') onClose();
        };

        document.addEventListener('keydown', onKey);

        return () => document.removeEventListener('keydown', onKey);
    }, [onClose]);

    const toggle = (id) => {
        setChecked((current) => {
            const next = new Set(current);
            if (next.has(id)) {
                next.delete(id);
            } else {
                next.add(id);
            }

            return next;
        });
    };

    return (
        <div className="ms-modal-backdrop" role="dialog" aria-modal="true" aria-label="Emergency roll call">
            <div className="ms-modal">
                <header className="ms-modal-head">
                    <div>
                        <h2>Emergency roll call</h2>
                        <p>
                            {gymName} · {people.length} {people.length === 1 ? 'person' : 'people'} inside at {clock}
                        </p>
                    </div>
                    <div className="ms-modal-head-actions">
                        <button type="button" className="ms-btn ms-btn-outline" onClick={() => window.print()}>
                            <Printer size={16} />
                            Print
                        </button>
                        <button type="button" className="ms-icon-btn" onClick={onClose} aria-label="Close roll call">
                            <X size={18} />
                        </button>
                    </div>
                </header>

                <div className="ms-modal-body">
                    {people.length === 0 ? (
                        <p className="ms-empty">Nobody is in the gym right now.</p>
                    ) : (
                        <ol className="ms-rollcall">
                            {people.map((person) => (
                                <li key={person.id}>
                                    <label className="ms-rollcall-row">
                                        <input
                                            type="checkbox"
                                            checked={checked.has(person.id)}
                                            onChange={() => toggle(person.id)}
                                        />
                                        <Avatar
                                            name={person.name}
                                            initials={person.initials}
                                            photoUrl={person.photo_url}
                                        />
                                        <span className="ms-rollcall-name">{person.name}</span>
                                        <span className="ms-rollcall-since">
                                            in since {person.since ?? '—'}
                                            {person.duration ? ` · ${person.duration}` : ''}
                                        </span>
                                    </label>
                                </li>
                            ))}
                        </ol>
                    )}
                </div>

                <footer className="ms-modal-foot">
                    <span>
                        {checked.size} of {people.length} accounted for
                    </span>
                    <button type="button" className="ms-btn ms-btn-outline" onClick={onClose}>
                        Close
                    </button>
                </footer>
            </div>
        </div>
    );
}

// ─── Page ────────────────────────────────────────────────────────────────────

function MonitoringStation({ payload }) {
    const routes = payload.routes ?? {};

    const [data, setData] = useState({
        stats: payload.stats ?? {},
        entries: payload.entries ?? [],
        insideNow: payload.insideNow ?? [],
        attention: payload.attention ?? [],
        devices: payload.devices ?? [],
        hourly: payload.hourly ?? [],
        endOfDay: payload.endOfDay ?? null,
    });

    const [filter, setFilter] = useState('all');
    const [selectedId, setSelectedId] = useState(payload.entries?.[0]?.id ?? null);
    const [autoRefresh, setAutoRefresh] = useState(true);
    const [refreshing, setRefreshing] = useState(false);
    const [stationMode, setStationMode] = useState(false);
    const [rollCallOpen, setRollCallOpen] = useState(false);
    const [pendingDecision, setPendingDecision] = useState(null);
    const [releasingMemberId, setReleasingMemberId] = useState(null);
    const [resettingMemberId, setResettingMemberId] = useState(null);
    const [endOfDayRunning, setEndOfDayRunning] = useState(false);
    const [endOfDayError, setEndOfDayError] = useState(null);
    const [error, setError] = useState(null);

    // The wall clock runs off the server's time, so a desk machine with a
    // skewed clock still shows the same minute as the check-in records.
    const skewRef = useRef(
        payload.serverTime ? new Date(payload.serverTime).getTime() - Date.now() : 0
    );
    const [clock, setClock] = useState(() => formatClock(new Date(Date.now() + skewRef.current)));

    useEffect(() => {
        const id = setInterval(() => {
            setClock(formatClock(new Date(Date.now() + skewRef.current)));
        }, 1000);

        return () => clearInterval(id);
    }, []);

    const refresh = useCallback(async () => {
        if (!routes.feed) return;

        setRefreshing(true);

        try {
            const response = await fetch(routes.feed, { headers: { Accept: 'application/json' } });
            if (!response.ok) throw new Error(`Feed responded ${response.status}`);

            const body = await response.json();
            if (!body?.success || !body?.data) throw new Error('Feed returned no data');

            if (body.data.serverTime) {
                skewRef.current = new Date(body.data.serverTime).getTime() - Date.now();
            }

            setData({
                stats: body.data.stats ?? {},
                entries: body.data.entries ?? [],
                insideNow: body.data.insideNow ?? [],
                attention: body.data.attention ?? [],
                devices: body.data.devices ?? [],
                hourly: body.data.hourly ?? [],
                endOfDay: body.data.endOfDay ?? null,
            });
            setError(null);
        } catch (cause) {
            setError(cause instanceof Error ? cause.message : 'Could not reach the feed');
        } finally {
            setRefreshing(false);
        }
    }, [routes.feed]);

    useEffect(() => {
        if (!autoRefresh) return undefined;

        const id = setInterval(refresh, POLL_INTERVAL_MS);

        return () => clearInterval(id);
    }, [autoRefresh, refresh]);

    // Keep the focus panel pointed at something real as the feed rolls over.
    useEffect(() => {
        if (data.entries.length === 0) {
            setSelectedId(null);

            return;
        }

        if (!data.entries.some((entry) => entry.id === selectedId)) {
            setSelectedId(data.entries[0].id);
        }
    }, [data.entries, selectedId]);

    useEffect(() => {
        const onFullscreenChange = () => setStationMode(Boolean(document.fullscreenElement));

        document.addEventListener('fullscreenchange', onFullscreenChange);

        return () => document.removeEventListener('fullscreenchange', onFullscreenChange);
    }, []);

    const toggleStationMode = () => {
        if (document.fullscreenElement) {
            document.exitFullscreen?.();

            return;
        }

        document.documentElement.requestFullscreen?.().catch(() => setStationMode(false));
    };

    const selectByCheckInId = (checkInId) => {
        if (!checkInId) return;

        const match = data.entries.find((entry) => entry.check_in_id === checkInId);
        if (match) setSelectedId(match.id);
    };

    const releaseHold = async (memberId) => {
        if (!routes.release || !memberId) return;

        setReleasingMemberId(memberId);
        setError(null);

        try {
            const response = await fetch(routes.release.replace('__ID__', String(memberId)), {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrfToken(),
                },
            });

            if (!response.ok) throw new Error(`Release responded ${response.status}`);

            await refresh();
        } catch (cause) {
            setError(cause instanceof Error ? cause.message : 'Could not clear that hold');
        } finally {
            setReleasingMemberId(null);
        }
    };

    // Signs the member out of the visit they never closed, which is the only
    // thing standing between them and the next sign-in. It opens no barrier:
    // they are outside, and the record is what is being corrected.
    const resetPresence = async (memberId) => {
        if (!routes.reset || !memberId) return;

        setResettingMemberId(memberId);
        setError(null);

        try {
            const response = await fetch(routes.reset.replace('__ID__', String(memberId)), {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrfToken(),
                },
            });

            if (!response.ok) throw new Error(`Reset responded ${response.status}`);

            await refresh();
        } catch (cause) {
            setError(cause instanceof Error ? cause.message : 'Could not sign that member out');
        } finally {
            setResettingMemberId(null);
        }
    };

    // Resolves true when the day actually closed, so the panel knows to shut.
    const runEndOfDay = async (confirmation) => {
        if (!routes.endOfDay) return false;

        setEndOfDayRunning(true);
        setEndOfDayError(null);

        try {
            const response = await fetch(routes.endOfDay, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrfToken(),
                },
                body: JSON.stringify({ confirm: confirmation ?? '' }),
            });

            const body = await response.json().catch(() => ({}));

            if (!response.ok) {
                throw new Error(body.message || `End of day responded ${response.status}`);
            }

            await refresh();

            return true;
        } catch (cause) {
            setEndOfDayError(cause instanceof Error ? cause.message : 'Could not close the day');

            return false;
        } finally {
            setEndOfDayRunning(false);
        }
    };

    const decide = async (entry, decision, note = '') => {
        if (!routes.review || !entry?.check_in_id) return;

        setPendingDecision(decision);
        setError(null);

        try {
            const response = await fetch(routes.review.replace('__ID__', String(entry.check_in_id)), {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrfToken(),
                },
                body: JSON.stringify(note.trim() !== '' ? { decision, note: note.trim() } : { decision }),
            });

            if (!response.ok) throw new Error(`Review responded ${response.status}`);

            await refresh();
        } catch (cause) {
            setError(cause instanceof Error ? cause.message : 'Could not save that decision');
        } finally {
            setPendingDecision(null);
        }
    };

    const selectedEntry = useMemo(
        () => data.entries.find((entry) => entry.id === selectedId) ?? null,
        [data.entries, selectedId]
    );

    const devicesOnline = data.devices.filter((device) => device.state === 'online').length;

    return (
        <div className={`ms-station${stationMode ? ' is-station-mode' : ''}`}>
            <StationBar
                gymName={payload.gymName ?? 'Gym'}
                clock={clock}
                devicesOnline={devicesOnline}
                autoRefresh={autoRefresh}
                onToggleRefresh={() => setAutoRefresh((value) => !value)}
                stationMode={stationMode}
                onToggleStationMode={toggleStationMode}
            />

            {error ? (
                <p className="ms-error" role="status">
                    {error} — showing the last figures that loaded.
                </p>
            ) : null}

            <StatTiles stats={data.stats} />

            <div className="ms-main">
                <EntryFeed
                    entries={data.entries}
                    filter={filter}
                    onFilterChange={setFilter}
                    selectedId={selectedId}
                    onSelect={setSelectedId}
                    activityUrl={routes.activity ?? '#'}
                />

                <FocusPanel
                    entry={selectedEntry}
                    canReview={Boolean(payload.canReview)}
                    onDecide={decide}
                    pendingDecision={pendingDecision}
                />

                <div className="ms-side">
                    <InsideNow
                        people={data.insideNow}
                        onRefresh={refresh}
                        refreshing={refreshing}
                        membersUrl={routes.members ?? '#'}
                        onRollCall={() => setRollCallOpen(true)}
                    />
                    <AttentionList
                        items={data.attention}
                        onSelectEntry={selectByCheckInId}
                        onReleaseHold={releaseHold}
                        releasingMemberId={releasingMemberId}
                        onResetPresence={resetPresence}
                        resettingMemberId={resettingMemberId}
                    />
                </div>
            </div>

            <div className="ms-bottom">
                <RecentArrivals
                    entries={data.entries}
                    selectedId={selectedId}
                    onSelect={setSelectedId}
                />
                <StationHealth devices={data.devices} />
                <HourlyChart buckets={data.hourly} />
            </div>

            {payload.canReview ? (
                <EndOfDayCard
                    endOfDay={data.endOfDay}
                    insideNow={data.insideNow}
                    onRun={runEndOfDay}
                    running={endOfDayRunning}
                    error={endOfDayError}
                />
            ) : null}

            {rollCallOpen ? (
                <RollCall
                    people={data.insideNow}
                    gymName={payload.gymName ?? 'Gym'}
                    clock={clock}
                    onClose={() => setRollCallOpen(false)}
                />
            ) : null}
        </div>
    );
}

// ─── Mount ───────────────────────────────────────────────────────────────────

export const mountMonitoringStation = (mountNode) => {
    if (!mountNode) return;

    if (!mountNode._monitoringRoot) {
        mountNode._monitoringRoot = createRoot(mountNode);
    }

    mountNode._monitoringRoot.render(<MonitoringStation payload={readPayload()} />);
};
