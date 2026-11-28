import React, { useEffect, useMemo, useRef, useState } from 'react';
import { createRoot } from 'react-dom/client';
import {
    ArrowLeft,
    Building2,
    Calendar,
    CalendarCheck,
    CalendarDays,
    CheckCircle2,
    Clock,
    Copy,
    Edit3,
    Eye,
    EyeOff,
    KeyRound,
    LogIn,
    Mail,
    MailCheck,
    Maximize2,
    MoreHorizontal,
    Phone,
    QrCode,
    RefreshCcw,
    ShieldCheck,
    Star,
    Tag,
    Trash2,
    UserRound,
    UserCog,
    X,
} from 'lucide-react';
import '../../css/member-view.css';

const readPayload = () => {
    const payloadNode = document.getElementById('member-view-props');
    if (!payloadNode?.textContent) {
        return {};
    }

    try {
        return JSON.parse(payloadNode.textContent);
    } catch {
        return {};
    }
};

const asArray = (value) => (Array.isArray(value) ? value : []);

const csrfToken = (payload) =>
    payload?.csrf
    || document.querySelector('meta[name="csrf-token"]')?.getAttribute('content')
    || '';

const showToast = (message, tone = 'success') => {
    const host = document.getElementById('toast-container') || document.body;
    const node = document.createElement('div');
    node.className = `mv-toast is-${tone}`;
    node.setAttribute('role', 'status');
    node.textContent = message;
    host.appendChild(node);
    window.setTimeout(() => node.remove(), 4200);
};

const postAction = async (url, payload, body = {}) => {
    const response = await fetch(url, {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-CSRF-TOKEN': csrfToken(payload),
        },
        body: JSON.stringify(body),
    });

    let data = {};
    try {
        data = await response.json();
    } catch {
        data = {};
    }

    if (!response.ok || data.success === false) {
        const errors = data.errors ? Object.values(data.errors).flat() : [];
        throw new Error(errors[0] || data.message || 'The request failed. Try again.');
    }

    return data;
};

const submitHiddenForm = (url, method, payload, fields = {}) => {
    const form = document.createElement('form');
    form.method = 'POST';
    form.action = url;
    form.style.display = 'none';

    const append = (name, value) => {
        const input = document.createElement('input');
        input.type = 'hidden';
        input.name = name;
        input.value = value;
        form.appendChild(input);
    };

    append('_token', csrfToken(payload));
    if (method && method !== 'POST') {
        append('_method', method);
    }
    Object.entries(fields).forEach(([name, value]) => append(name, value));

    document.body.appendChild(form);
    form.submit();
};

const copyText = (text) => {
    if (navigator.clipboard?.writeText) {
        navigator.clipboard.writeText(text).then(
            () => showToast('Copied to clipboard.'),
            () => showToast('Copy failed. Select the text and copy it manually.', 'error'),
        );
        return;
    }
    showToast('Copy failed. Select the text and copy it manually.', 'error');
};

function Pill({ tone = 'gray', children }) {
    return <span className={`mv-pill is-${tone}`}>{children}</span>;
}

function BoolPill({ value, yes = 'Yes', no = 'No' }) {
    return <Pill tone={value ? 'green' : 'gray'}>{value ? yes : no}</Pill>;
}

function Card({ icon: Icon, title, action, children, className = '' }) {
    return (
        <section className={`mv-card ${className}`}>
            <header className="mv-card-head">
                <div className="mv-card-title">
                    {Icon ? <span className="mv-card-icon"><Icon size={16} aria-hidden="true" /></span> : null}
                    <h2>{title}</h2>
                </div>
                {action || null}
            </header>
            <div className="mv-card-body">{children}</div>
        </section>
    );
}

function Field({ label, value, extra }) {
    const text = value === null || value === undefined || String(value).trim() === '' ? null : String(value);

    return (
        <div className="mv-field">
            <span className="mv-field-label">{label}</span>
            <span className="mv-field-value">
                {text ? <strong>{text}</strong> : null}
                {!text && !extra ? <em>Not set</em> : null}
                {extra || null}
            </span>
        </div>
    );
}

function Modal({ title, onClose, children, wide = false }) {
    useEffect(() => {
        const onKey = (event) => {
            if (event.key === 'Escape') {
                onClose();
            }
        };
        document.addEventListener('keydown', onKey);
        return () => document.removeEventListener('keydown', onKey);
    }, [onClose]);

    return (
        <div className="mv-modal-overlay" role="presentation" onMouseDown={(event) => {
            if (event.target === event.currentTarget) {
                onClose();
            }
        }}>
            <div className={`mv-modal ${wide ? 'is-wide' : ''}`} role="dialog" aria-modal="true" aria-label={title}>
                <header className="mv-modal-head">
                    <h3>{title}</h3>
                    <button type="button" onClick={onClose} aria-label="Close">
                        <X size={18} aria-hidden="true" />
                    </button>
                </header>
                <div className="mv-modal-body">{children}</div>
            </div>
        </div>
    );
}

function MoreActionsMenu({ items, onRun }) {
    const [open, setOpen] = useState(false);
    const ref = useRef(null);

    useEffect(() => {
        if (!open) {
            return undefined;
        }
        const onClick = (event) => {
            if (ref.current && !ref.current.contains(event.target)) {
                setOpen(false);
            }
        };
        document.addEventListener('mousedown', onClick);
        return () => document.removeEventListener('mousedown', onClick);
    }, [open]);

    if (items.length === 0) {
        return null;
    }

    return (
        <div className="mv-menu" ref={ref}>
            <button type="button" className="mv-btn" onClick={() => setOpen((value) => !value)} aria-haspopup="true" aria-expanded={open}>
                <MoreHorizontal size={16} aria-hidden="true" />
                <span>More Actions</span>
            </button>
            {open ? (
                <div className="mv-menu-list" role="menu">
                    {items.map((item) => item.type === 'link' ? (
                        <a key={item.key} role="menuitem" href={item.url}>{item.label}</a>
                    ) : (
                        <button
                            key={item.key}
                            type="button"
                            role="menuitem"
                            onClick={() => {
                                setOpen(false);
                                onRun(item);
                            }}
                        >
                            {item.label}
                        </button>
                    ))}
                </div>
            ) : null}
        </div>
    );
}

function HeaderCard({ payload, onRun }) {
    const member = payload.member || {};
    const urls = payload.urls || {};
    const status = member.status || {};
    const editLabel = payload.context === 'gym' ? 'Edit Member' : 'Edit User';

    return (
        <section className="mv-card mv-header">
            <div className="mv-header-media">
                {member.photoUrl ? (
                    <img src={member.photoUrl} alt={member.name || 'Member photo'} />
                ) : (
                    <span className="mv-header-initials" aria-hidden="true">{member.initials || 'M'}</span>
                )}
                {urls.photoFull ? (
                    <a className="mv-btn mv-btn-ghost mv-header-full" href={urls.photoFull} target="_blank" rel="noreferrer">
                        <Maximize2 size={14} aria-hidden="true" />
                        <span>View Full Size</span>
                    </a>
                ) : null}
            </div>
            <div className="mv-header-main">
                <div className="mv-header-title">
                    <h1>{member.name || 'Member'}</h1>
                    <Pill tone={status.tone || 'gray'}>{status.label || 'Active'}</Pill>
                </div>
                <div className="mv-header-meta">
                    <span><strong>{member.idLabel || 'Member ID'}:</strong> {member.memberId}</span>
                    <span className="mv-dot" aria-hidden="true" />
                    <span><strong>Member Since:</strong> {member.memberSince || 'Unknown'}</span>
                    <span className="mv-dot" aria-hidden="true" />
                    <span><strong>Last Login:</strong> {member.lastLogin || 'Never'}</span>
                </div>
            </div>
            <div className="mv-header-actions">
                {urls.edit ? (
                    <a className="mv-btn mv-btn-primary" href={urls.edit}>
                        <Edit3 size={16} aria-hidden="true" />
                        <span>{editLabel}</span>
                    </a>
                ) : null}
                <MoreActionsMenu items={asArray(payload.moreActions)} onRun={onRun} />
            </div>
        </section>
    );
}

function Notice({ notice }) {
    if (!notice) {
        return null;
    }

    return (
        <div className="mv-notice" role="status">
            <div>
                <strong>{notice.title}</strong>
                {asArray(notice.lines).map((line) => <span key={line}>{line}</span>)}
            </div>
            {notice.actionUrl && notice.actionLabel ? (
                <a className="mv-btn" href={notice.actionUrl}>{notice.actionLabel}</a>
            ) : null}
        </div>
    );
}

function GeneratedPinBanner({ pin }) {
    const [visible, setVisible] = useState(Boolean(pin));
    if (!pin || !visible) {
        return null;
    }

    return (
        <div className="mv-pin-banner" role="status">
            <div>
                <strong>Member PIN</strong>
                <code>{pin}</code>
                <span>Copy this now, or use the Show PIN toggle whenever you need to reveal it.</span>
            </div>
            <div className="mv-pin-banner-actions">
                <button type="button" className="mv-btn" onClick={() => copyText(pin)}>Copy</button>
                <button type="button" className="mv-btn mv-btn-ghost" onClick={() => setVisible(false)} aria-label="Dismiss">
                    <X size={16} aria-hidden="true" />
                </button>
            </div>
        </div>
    );
}

function PersonalCard({ personal }) {
    return (
        <Card icon={UserRound} title="Personal Information">
            <Field label="Full Name" value={personal.fullName} />
            <Field
                label="Email"
                value={personal.email}
                extra={personal.email ? <Pill tone={personal.emailVerified ? 'green' : 'gray'}>{personal.emailVerified ? 'Verified' : 'Unverified'}</Pill> : null}
            />
            <Field
                label="Phone"
                value={personal.phone}
                extra={personal.phone && personal.phoneVerified ? <Pill tone="green">Verified</Pill> : null}
            />
            <Field label="Date of Birth" value={personal.dateOfBirth} />
            <Field label="Gender" value={personal.gender} />
            <Field label="Address" value={personal.address} />
            <Field label="Emergency Contact" value={personal.emergencyContact} />
        </Card>
    );
}

function PinRow({ credentials }) {
    const [revealed, setRevealed] = useState(false);
    const pin = credentials.pin;

    let display = 'Not set';
    if (pin) {
        display = revealed ? pin : '●●●●';
    } else if (credentials.hasPin) {
        display = revealed ? 'Hidden (legacy PIN — reset to view)' : '●●●●';
    }

    return (
        <div className="mv-pin-row">
            <span className="mv-field-label">PIN</span>
            <div className="mv-pin-box">
                <code className={revealed && pin ? 'is-revealed' : ''}>{display}</code>
                {credentials.hasPin ? (
                    <button
                        type="button"
                        onClick={() => setRevealed((value) => !value)}
                        aria-label={revealed ? 'Hide PIN' : 'Show PIN'}
                    >
                        {revealed ? <EyeOff size={16} aria-hidden="true" /> : <Eye size={16} aria-hidden="true" />}
                    </button>
                ) : null}
            </div>
        </div>
    );
}

function CredentialsCard({ credentials }) {
    const accountStatus = credentials.accountStatus || {};

    return (
        <Card icon={ShieldCheck} title="Account Credentials">
            <PinRow credentials={credentials} />
            <Field label="Email Verified" value=" " extra={<BoolPill value={credentials.emailVerified} />} />
            <Field label="Two-Factor Authentication" value=" " extra={<BoolPill value={credentials.twoFactor} />} />
            <Field label="Account Status" value=" " extra={<Pill tone={accountStatus.tone || 'gray'}>{accountStatus.label || 'Active'}</Pill>} />
            <Field label="Role" value=" " extra={<Pill tone="blue">{credentials.role || 'Member'}</Pill>} />
        </Card>
    );
}

function GymCard({ gym }) {
    if (!gym) {
        return null;
    }
    const access = gym.accessStatus || {};

    return (
        <Card icon={Building2} title="Gym Information">
            <Field label="Gym Name" value={gym.name} />
            {gym.isPrimary ? <Field label="Primary Gym" value=" " extra={<Pill tone="blue">Primary</Pill>} /> : null}
            <Field label="Access Status" value=" " extra={<Pill tone={access.tone || 'gray'}>{access.label || 'Approved'}</Pill>} />
            <Field label="Access Since" value={gym.accessSince} />
            {gym.viewUrl ? (
                <a className="mv-btn mv-btn-outline mv-card-cta" href={gym.viewUrl}>
                    <Eye size={15} aria-hidden="true" />
                    <span>View Gym Details</span>
                </a>
            ) : null}
        </Card>
    );
}

function OwnerCard({ owner }) {
    if (!owner) {
        return null;
    }
    const tel = owner.mobile ? 'tel:' + owner.mobile.replace(/[^0-9+]/g, '') : null;

    return (
        <Card icon={UserCog} title="Gym Owner">
            <Field label="Owner Name" value={owner.name} />
            <Field label="Email" value={owner.email} />
            <div className="mv-field">
                <span className="mv-field-label">Mobile</span>
                <span className="mv-field-value mv-owner-mobile">
                    {owner.mobile ? <strong>{owner.mobile}</strong> : <em>Not set</em>}
                    {tel ? (
                        <a className="mv-icon-btn" href={tel} aria-label={'Call ' + owner.name}>
                            <Phone size={15} aria-hidden="true" />
                        </a>
                    ) : null}
                </span>
            </div>
        </Card>
    );
}

const CHART_RANGES = [
    { value: 7, label: 'Last 7 Days' },
    { value: 30, label: 'Last 30 Days' },
    { value: 90, label: 'Last 90 Days' },
];

function ActivityChart({ series }) {
    const [range, setRange] = useState(30);
    const [hover, setHover] = useState(null);
    const wrapRef = useRef(null);

    const points = useMemo(() => asArray(series).slice(-range), [series, range]);

    const width = 640;
    const height = 210;
    const pad = { top: 14, right: 14, bottom: 30, left: 34 };
    const plotW = width - pad.left - pad.right;
    const plotH = height - pad.top - pad.bottom;
    const maxValue = Math.max(1, ...points.map((point) => point.count));
    const yMax = maxValue <= 4 ? maxValue : Math.ceil(maxValue / 2) * 2;
    const stepX = points.length > 1 ? plotW / (points.length - 1) : 0;
    const x = (index) => pad.left + index * stepX;
    const y = (value) => pad.top + plotH - (value / yMax) * plotH;

    const linePath = points.map((point, index) => `${index === 0 ? 'M' : 'L'}${x(index).toFixed(1)},${y(point.count).toFixed(1)}`).join(' ');
    const areaPath = points.length > 0
        ? `${linePath} L${x(points.length - 1).toFixed(1)},${(pad.top + plotH).toFixed(1)} L${pad.left.toFixed(1)},${(pad.top + plotH).toFixed(1)} Z`
        : '';

    const yTicks = yMax <= 4
        ? Array.from({ length: yMax + 1 }, (_, index) => index)
        : [0, yMax / 2, yMax];
    const xTickEvery = Math.max(1, Math.round(points.length / 6));
    const xTicks = points
        .map((point, index) => ({ point, index }))
        .filter(({ index }) => index % xTickEvery === 0 || index === points.length - 1);

    const onMove = (event) => {
        const wrap = wrapRef.current;
        if (!wrap || points.length === 0) {
            return;
        }
        const rect = wrap.getBoundingClientRect();
        const fx = (event.clientX - rect.left) / rect.width;
        const px = fx * width;
        const index = Math.min(points.length - 1, Math.max(0, Math.round((px - pad.left) / (stepX || 1))));
        setHover({ index, left: ((x(index) / width) * 100).toFixed(2) });
    };

    return (
        <div className="mv-chart-card">
            <div className="mv-chart-head">
                <h3>Check-in Activity</h3>
                <select
                    value={range}
                    onChange={(event) => {
                        setRange(Number(event.target.value));
                        setHover(null);
                    }}
                    aria-label="Chart range"
                >
                    {CHART_RANGES.map((option) => (
                        <option key={option.value} value={option.value}>{option.label}</option>
                    ))}
                </select>
            </div>
            <div
                className="mv-chart-wrap"
                ref={wrapRef}
                onMouseMove={onMove}
                onMouseLeave={() => setHover(null)}
            >
                <svg viewBox={`0 0 ${width} ${height}`} role="img" aria-label={`Check-ins per day, last ${range} days`}>
                    {yTicks.map((tick) => (
                        <g key={tick}>
                            <line className="mv-chart-grid" x1={pad.left} x2={width - pad.right} y1={y(tick)} y2={y(tick)} />
                            <text className="mv-chart-tick" x={pad.left - 8} y={y(tick) + 4} textAnchor="end">{tick}</text>
                        </g>
                    ))}
                    {areaPath ? <path className="mv-chart-area" d={areaPath} /> : null}
                    {linePath ? <path className="mv-chart-line" d={linePath} /> : null}
                    {range <= 30 ? points.map((point, index) => (
                        <circle
                            key={point.date}
                            className="mv-chart-dot"
                            cx={x(index)}
                            cy={y(point.count)}
                            r={hover?.index === index ? 4.5 : 2.5}
                        />
                    )) : null}
                    {hover !== null ? (
                        <line
                            className="mv-chart-cursor"
                            x1={x(hover.index)}
                            x2={x(hover.index)}
                            y1={pad.top}
                            y2={pad.top + plotH}
                        />
                    ) : null}
                    {xTicks.map(({ point, index }) => (
                        <text
                            key={point.date}
                            className="mv-chart-tick"
                            x={x(index)}
                            y={height - 8}
                            textAnchor="middle"
                        >
                            {point.label}
                        </text>
                    ))}
                </svg>
                {hover !== null && points[hover.index] ? (
                    <div className="mv-chart-tooltip" style={{ left: `${hover.left}%` }}>
                        <strong>{points[hover.index].label}</strong>
                        <span>{points[hover.index].count} {points[hover.index].count === 1 ? 'check-in' : 'check-ins'}</span>
                    </div>
                ) : null}
            </div>
        </div>
    );
}

function AttendanceCard({ attendance }) {
    const tiles = [
        { icon: Clock, label: 'Total Check-ins', value: attendance.total ?? 0 },
        { icon: Calendar, label: 'This Month', value: attendance.thisMonth ?? 0 },
        { icon: CalendarDays, label: 'This Week', value: attendance.thisWeek ?? 0 },
        { icon: LogIn, label: 'Last Check-in', value: attendance.lastCheckIn || 'Never', small: true },
    ];

    return (
        <Card icon={CalendarCheck} title="Attendance Overview" className="mv-attendance">
            <div className="mv-tile-row">
                {tiles.map((tile) => (
                    <div className="mv-tile" key={tile.label}>
                        <span className="mv-tile-icon"><tile.icon size={17} aria-hidden="true" /></span>
                        <div>
                            <span className="mv-tile-label">{tile.label}</span>
                            <strong className={`mv-tile-value ${tile.small ? 'is-small' : ''}`}>{tile.value}</strong>
                        </div>
                    </div>
                ))}
            </div>
            <ActivityChart series={attendance.series} />
        </Card>
    );
}

function MembershipCard({ membership, urls, context, onShowHistory }) {
    const banner = membership.banner || {};
    const rows = membership.rows || {};
    const rowItems = [
        { icon: CalendarCheck, label: 'Membership Status', value: rows.status },
        { icon: Tag, label: 'Membership Type', value: rows.type },
        { icon: Calendar, label: 'Start Date', value: rows.startDate },
        { icon: Calendar, label: 'End Date', value: rows.endDate },
        { icon: Clock, label: 'Next Renewal', value: rows.nextRenewal },
        { icon: RefreshCcw, label: 'Auto Renewal', value: rows.autoRenew },
    ];

    return (
        <Card icon={Star} title="Membership & Access" className="mv-membership">
            <div className={`mv-membership-banner is-${banner.tone || 'gray'}`}>
                <Star size={16} aria-hidden="true" />
                <div>
                    <strong>{banner.title}</strong>
                    <span>{banner.text}</span>
                </div>
            </div>
            <div className="mv-membership-rows">
                {rowItems.map((row) => (
                    <div className="mv-membership-row" key={row.label}>
                        <span className="mv-membership-row-label">
                            <row.icon size={14} aria-hidden="true" />
                            {row.label}
                        </span>
                        <strong>{row.value || 'N/A'}</strong>
                    </div>
                ))}
            </div>
            <div className="mv-membership-ctas">
                <button type="button" className="mv-btn mv-btn-outline" onClick={onShowHistory}>
                    View Membership History
                </button>
                {/* manageMembership also points at a paused membership, so staff can resume it */}
                {context === 'gym' && urls.manageMembership ? (
                    <a className="mv-btn mv-btn-outline" href={urls.manageMembership}>Manage Membership</a>
                ) : null}
                {context === 'gym' && !membership.hasActive && urls.addMembership ? (
                    <a className="mv-btn mv-btn-outline" href={urls.addMembership}>Add Membership</a>
                ) : null}
            </div>
        </Card>
    );
}

function StatsCard({ stats }) {
    const rows = [
        ['Total Check-ins', stats.totalCheckIns ?? 0],
        ['Classes Booked', stats.classesBooked ?? 0],
        ['Active Memberships', stats.activeMemberships ?? 0],
        ['Transactions', stats.transactions ?? 0],
        ['Outstanding Payments', stats.outstanding ?? '£0.00'],
    ];

    return (
        <Card icon={CheckCircle2} title="Statistics" className="mv-stats">
            {rows.map(([label, value]) => (
                <div className="mv-stat-row" key={label}>
                    <span>{label}</span>
                    <strong>{value}</strong>
                </div>
            ))}
        </Card>
    );
}

const ACTIVITY_ICONS = {
    created: UserRound,
    verified: MailCheck,
    login: LogIn,
    updated: Edit3,
    deleted: Trash2,
};

function ActivityList({ items, limit }) {
    const list = limit ? items.slice(0, limit) : items;

    if (list.length === 0) {
        return <p className="mv-empty">No activity recorded yet.</p>;
    }

    return (
        <div className="mv-activity-list">
            {list.map((item) => {
                const Icon = ACTIVITY_ICONS[item.type] || Mail;
                return (
                    <div className="mv-activity-row" key={item.id}>
                        <span className="mv-activity-icon"><Icon size={14} aria-hidden="true" /></span>
                        <div>
                            <strong>{item.title}</strong>
                            <span>{item.time}</span>
                        </div>
                    </div>
                );
            })}
        </div>
    );
}

function ActivityCard({ activity, onViewAll }) {
    const items = asArray(activity);

    return (
        <Card
            icon={Clock}
            title="Recent Activity"
            className="mv-activity"
            action={items.length > 4 ? (
                <button type="button" className="mv-link-btn" onClick={onViewAll}>View All</button>
            ) : null}
        >
            <ActivityList items={items} limit={4} />
        </Card>
    );
}

const ACTION_ICONS = {
    edit: Edit3,
    reset_pin: KeyRound,
    send_welcome: Mail,
    check_in: LogIn,
    deactivate: EyeOff,
    activate: CheckCircle2,
    delete: Trash2,
};

function ActionsCard({ actions, onRun }) {
    const items = asArray(actions);
    if (items.length === 0) {
        return null;
    }

    return (
        <Card icon={UserCog} title="Actions" className="mv-actions-card">
            <div className="mv-action-row">
                {items.map((action) => {
                    const Icon = ACTION_ICONS[action.key] || MoreHorizontal;
                    const inner = (
                        <>
                            <Icon size={17} aria-hidden="true" />
                            <span>
                                <strong>{action.label}</strong>
                                <small>{action.description}</small>
                            </span>
                        </>
                    );

                    if (action.type === 'link' && action.url) {
                        return (
                            <a className={`mv-action tone-${action.tone || 'neutral'}`} href={action.url} key={action.key}>
                                {inner}
                            </a>
                        );
                    }

                    return (
                        <button
                            type="button"
                            className={`mv-action tone-${action.tone || 'neutral'}`}
                            key={action.key}
                            disabled={Boolean(action.disabled)}
                            onClick={() => onRun(action)}
                        >
                            {inner}
                        </button>
                    );
                })}
            </div>
        </Card>
    );
}

function ManualEmailModal({ payload, onClose }) {
    const [subject, setSubject] = useState('');
    const [message, setMessage] = useState('');
    const [sending, setSending] = useState(false);
    const [error, setError] = useState(null);
    const url = payload.manualEmail?.url;

    const send = async () => {
        if (!url || sending) {
            return;
        }
        setSending(true);
        setError(null);
        try {
            const data = await postAction(url, payload, { subject, message });
            showToast(data.message || 'Email sent.');
            onClose();
        } catch (e) {
            setError(e.message);
        } finally {
            setSending(false);
        }
    };

    return (
        <Modal title="Compose Manual Email" onClose={onClose} wide>
            {error ? <p className="mv-form-error" role="alert">{error}</p> : null}
            <label className="mv-form-field">
                <span>Subject</span>
                <input
                    type="text"
                    maxLength={150}
                    value={subject}
                    onChange={(event) => setSubject(event.target.value)}
                />
            </label>
            <label className="mv-form-field">
                <span>Message</span>
                <textarea
                    rows={7}
                    maxLength={5000}
                    value={message}
                    onChange={(event) => setMessage(event.target.value)}
                />
            </label>
            <div className="mv-modal-actions">
                <button type="button" className="mv-btn" onClick={onClose}>Cancel</button>
                <button type="button" className="mv-btn mv-btn-primary" onClick={send} disabled={sending}>
                    {sending ? 'Sending…' : 'Send Email'}
                </button>
            </div>
        </Modal>
    );
}

function QrModal({ payload, onClose }) {
    const qr = payload.qr || {};

    return (
        <Modal title="Sign-in QR Code" onClose={onClose}>
            {!qr.enabled ? (
                <p className="mv-form-error">QR check-in is not included in this gym's package.</p>
            ) : null}
            {qr.enabled && !qr.hasTerminal ? (
                <p className="mv-form-error">No active check-in terminal is linked to this gym yet.</p>
            ) : null}
            <div className="mv-qr-box" dangerouslySetInnerHTML={{ __html: qr.svg || '' }} />
            <label className="mv-form-field">
                <span>Payload</span>
                <div className="mv-qr-payload">
                    <input type="text" readOnly value={qr.payload || ''} id="member-sign-in-qr-payload" />
                    <button type="button" className="mv-icon-btn" onClick={() => copyText(qr.payload || '')} aria-label="Copy payload">
                        <Copy size={15} aria-hidden="true" />
                    </button>
                </div>
            </label>
            <div className="mv-modal-actions">
                <button type="button" className="mv-btn" onClick={onClose}>Close</button>
                {qr.regenerateUrl ? (
                    <button
                        type="button"
                        className="mv-btn mv-btn-primary"
                        onClick={() => {
                            if (window.confirm('Generate a new QR code? The old code stops working immediately.')) {
                                submitHiddenForm(qr.regenerateUrl, 'POST', payload);
                            }
                        }}
                    >
                        <QrCode size={15} aria-hidden="true" />
                        <span>Generate New QR</span>
                    </button>
                ) : null}
            </div>
        </Modal>
    );
}

function PinResultModal({ result, onClose }) {
    return (
        <Modal title="New PIN Generated" onClose={onClose}>
            <p className="mv-modal-copy">{result.message}</p>
            <div className="mv-pin-result">
                <code>{result.pin}</code>
                <button type="button" className="mv-btn" onClick={() => copyText(result.pin)}>Copy</button>
            </div>
            <p className="mv-modal-copy is-muted">The PIN stays available behind the Show PIN toggle on this page.</p>
            <div className="mv-modal-actions">
                <button type="button" className="mv-btn mv-btn-primary" onClick={() => { onClose(); window.location.reload(); }}>Done</button>
            </div>
        </Modal>
    );
}

function HistoryModal({ history, onClose }) {
    const items = asArray(history);

    return (
        <Modal title="Membership History" onClose={onClose} wide>
            {items.length === 0 ? (
                <p className="mv-empty">No memberships recorded yet.</p>
            ) : (
                <div className="mv-history-list">
                    {items.map((item) => (
                        <div className="mv-history-row" key={item.id}>
                            <div>
                                <strong>{item.plan}</strong>
                                <span>{item.period}</span>
                                <span>Payment method: {item.payment}</span>
                            </div>
                            <div className="mv-history-side">
                                <Pill tone={item.statusTone}>{item.status}</Pill>
                                {item.price ? <span>{item.price}</span> : null}
                            </div>
                        </div>
                    ))}
                </div>
            )}
        </Modal>
    );
}

function MemberViewApp({ payload }) {
    const [modal, setModal] = useState(null);
    const [pinResult, setPinResult] = useState(null);
    const [busyKey, setBusyKey] = useState(null);

    const runAction = async (action) => {
        if (action.disabled || busyKey) {
            return;
        }

        if (action.type === 'modal') {
            setModal(action.modal);
            return;
        }

        if (action.type === 'link' && action.url) {
            window.location.assign(action.url);
            return;
        }

        if (action.confirm && !window.confirm(action.confirm)) {
            return;
        }

        if (action.type === 'form') {
            submitHiddenForm(action.url, action.method || 'POST', payload, action.payload || {});
            return;
        }

        if (action.type === 'post') {
            setBusyKey(action.key);
            try {
                const data = await postAction(action.url, payload, action.payload || {});
                if (action.result === 'pin' && data.pin) {
                    setPinResult({ pin: data.pin, message: data.message || 'PIN generated.' });
                } else {
                    showToast(data.message || 'Done.');
                    if (action.reload) {
                        window.setTimeout(() => window.location.reload(), 700);
                    }
                }
            } catch (e) {
                showToast(e.message, 'error');
            } finally {
                setBusyKey(null);
            }
        }
    };

    const urls = payload.urls || {};

    return (
        <div className="member-view">
            <a className="mv-back" href={urls.back || '#'}>
                <ArrowLeft size={16} aria-hidden="true" />
                <span>{payload.meta?.backLabel || 'Back'}</span>
            </a>

            <HeaderCard payload={payload} onRun={runAction} />
            <GeneratedPinBanner pin={payload.generatedPin} />
            <Notice notice={payload.notice} />

            <div className="mv-info-grid">
                <PersonalCard personal={payload.personal || {}} />
                <CredentialsCard credentials={payload.credentials || {}} />
                <GymCard gym={payload.gym} />
                <OwnerCard owner={payload.owner} />
            </div>

            <div className="mv-mid-grid">
                <AttendanceCard attendance={payload.attendance || {}} />
                <MembershipCard
                    membership={payload.membership || {}}
                    urls={urls}
                    context={payload.context}
                    onShowHistory={() => setModal('history')}
                />
                <div className="mv-side-stack">
                    <StatsCard stats={payload.stats || {}} />
                    <ActivityCard activity={payload.activity} onViewAll={() => setModal('activity')} />
                </div>
            </div>

            <ActionsCard actions={payload.actions} onRun={runAction} />

            <p className="mv-footer">{payload.meta?.timezoneNote}</p>

            {modal === 'history' ? <HistoryModal history={payload.membership?.history} onClose={() => setModal(null)} /> : null}
            {modal === 'activity' ? (
                <Modal title="Recent Activity" onClose={() => setModal(null)} wide>
                    <ActivityList items={asArray(payload.activity)} />
                </Modal>
            ) : null}
            {modal === 'manualEmail' ? <ManualEmailModal payload={payload} onClose={() => setModal(null)} /> : null}
            {modal === 'qr' ? <QrModal payload={payload} onClose={() => setModal(null)} /> : null}
            {pinResult ? <PinResultModal result={pinResult} onClose={() => setPinResult(null)} /> : null}
        </div>
    );
}

export const mountMemberView = (mountNode = document.getElementById('member-view-root')) => {
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<MemberViewApp payload={readPayload()} />);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => mountMemberView());
} else {
    mountMemberView();
}
