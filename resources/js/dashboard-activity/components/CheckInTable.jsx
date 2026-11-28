import React, { useMemo, useRef, useState } from 'react';
import {
    ChevronDown,
    ChevronRight,
    CreditCard,
    Fingerprint,
    ImageOff,
    KeyRound,
    MonitorSmartphone,
    MoreHorizontal,
    QrCode,
    UserCog,
    UserPlus,
} from 'lucide-react';
import Avatar from './Avatar';
import RowActionMenu from './RowActionMenu';
import { formatNumber } from '../formatters';

const METHOD_ICONS = {
    pin: KeyRound,
    fingerprint: Fingerprint,
    qr_code: QrCode,
    manual: UserCog,
    card: CreditCard,
    guest: UserPlus,
    other: MonitorSmartphone,
};

function MethodCell({ method }) {
    const Icon = METHOD_ICONS[method?.key] ?? MonitorSmartphone;
    return (
        <span className="act-method">
            <span className="act-method-icon"><Icon size={13} aria-hidden="true" /></span>
            {method?.label ?? '—'}
        </span>
    );
}

function PhotoThumb({ url, initials, tone, alt }) {
    if (!url) {
        return (
            <span className={`act-photo act-photo-empty${tone ? ` is-${tone}` : ''}`} title="No photo">
                {initials
                    ? <span className="act-photo-initials">{initials}</span>
                    : <ImageOff size={13} aria-hidden="true" />}
            </span>
        );
    }

    return (
        <span className={`act-photo${tone ? ` is-${tone}` : ''}`}>
            <img src={url} alt={alt} loading="lazy" />
        </span>
    );
}

function Row({ record, onViewDetails, isSelected }) {
    const [menuOpen, setMenuOpen] = useState(false);
    const anchorRef = useRef(null);
    const status = record.status ?? {};
    const photoTone = status.key === 'denied' ? 'denied' : status.key === 'success' ? 'success' : null;

    return (
        <tr
            className={`act-row${isSelected ? ' is-selected' : ''}`}
            onClick={() => onViewDetails(record)}
        >
            <td className="act-cell-time">{record.time ?? '—'}</td>
            <td>
                <span className="act-member-cell">
                    <Avatar photoUrl={record.member?.photo_url} initials={record.member?.initials} size={32} alt="" />
                    <span className="act-member-text">
                        <span className="act-member-name">{record.member?.name ?? 'Unknown'}</span>
                        <span className="act-member-number">
                            {record.member?.number ? `#${record.member.number}` : (record.member?.is_guest ? 'Guest' : '—')}
                        </span>
                    </span>
                </span>
            </td>
            <td>
                {record.plan ? (
                    <span className="act-plan">
                        <span className="act-plan-name">{record.plan.name}</span>
                        {record.plan.cadence && <span className="act-plan-cadence">{record.plan.cadence}</span>}
                    </span>
                ) : <span className="act-muted">—</span>}
            </td>
            <td><MethodCell method={record.method} /></td>
            <td>
                <span className="act-terminal">
                    <span className="act-terminal-name">{record.terminal?.name ?? '—'}</span>
                    {record.terminal?.location && record.terminal.location !== record.terminal.name && (
                        <span className="act-terminal-location">{record.terminal.location}</span>
                    )}
                </span>
            </td>
            <td className="act-cell-photo">
                <PhotoThumb url={record.photos?.signup} initials={record.member?.initials} alt="Signup photo" />
            </td>
            <td className="act-cell-photo">
                <PhotoThumb url={record.photos?.capture} tone={photoTone} alt="Check-in photo" />
            </td>
            <td>
                <span className={`act-badge is-${status.key ?? 'success'}`} title={status.reason ?? undefined}>
                    {status.label ?? '—'}
                </span>
            </td>
            <td className="act-cell-checkout">
                {status.key === 'denied' ? (
                    <span className="act-checkout">
                        <span className="act-muted">—</span>
                        <span className="act-checkout-note">{status.reason ?? 'Access denied'}</span>
                    </span>
                ) : record.checked_out_time ? (
                    <span className="act-checkout">
                        <span>{record.checked_out_time}</span>
                        {record.duration_label && <span className="act-checkout-note">{record.duration_label}</span>}
                    </span>
                ) : (
                    <span className="act-checkout">
                        <span className="act-muted">—</span>
                        {record.still_in_gym && <span className="act-checkout-note">Still checked in</span>}
                    </span>
                )}
            </td>
            <td className="act-cell-actions" onClick={(event) => event.stopPropagation()}>
                <button
                    type="button"
                    ref={anchorRef}
                    className="act-icon-btn"
                    aria-label={`Actions for ${record.member?.name ?? 'check-in'}`}
                    aria-haspopup="menu"
                    aria-expanded={menuOpen}
                    onClick={() => setMenuOpen((open) => !open)}
                >
                    <MoreHorizontal size={15} aria-hidden="true" />
                </button>
                <RowActionMenu
                    record={record}
                    anchorRef={anchorRef}
                    open={menuOpen}
                    onClose={() => setMenuOpen(false)}
                    onViewDetails={onViewDetails}
                />
            </td>
        </tr>
    );
}

export default function CheckInTable({ records, dayCounts, loading, onViewDetails, selectedId }) {
    const [collapsedDays, setCollapsedDays] = useState(() => new Set());

    const groups = useMemo(() => {
        const map = new Map();
        (records ?? []).forEach((record) => {
            const key = record.date_key ?? 'unknown';
            if (!map.has(key)) {
                map.set(key, { key, label: record.day_label ?? key, rows: [] });
            }
            map.get(key).rows.push(record);
        });
        return [...map.values()];
    }, [records]);

    const toggleDay = (key) => {
        setCollapsedDays((current) => {
            const next = new Set(current);
            if (next.has(key)) {
                next.delete(key);
            } else {
                next.add(key);
            }
            return next;
        });
    };

    return (
        <div className={`act-table-wrap${loading ? ' is-loading' : ''}`}>
            <table className="act-table">
                <thead>
                    <tr>
                        <th scope="col">Time</th>
                        <th scope="col">Member</th>
                        <th scope="col">Plan / Membership</th>
                        <th scope="col">Method</th>
                        <th scope="col">Terminal</th>
                        <th scope="col">Signup Photo</th>
                        <th scope="col">Check-In Photo</th>
                        <th scope="col">Status</th>
                        <th scope="col">Check-Out / Duration</th>
                        <th scope="col"><span className="act-sr">Actions</span></th>
                    </tr>
                </thead>
                {groups.length === 0 && (
                    <tbody>
                        <tr>
                            <td colSpan={10} className="act-table-empty">
                                No check-ins match these filters.
                            </td>
                        </tr>
                    </tbody>
                )}
                {groups.map((group) => {
                    const collapsed = collapsedDays.has(group.key);
                    const dayTotal = dayCounts?.[group.key] ?? group.rows.length;

                    return (
                        <tbody key={group.key}>
                            <tr className="act-day-row">
                                <td colSpan={10}>
                                    <button
                                        type="button"
                                        className="act-day-toggle"
                                        aria-expanded={!collapsed}
                                        onClick={() => toggleDay(group.key)}
                                    >
                                        {collapsed
                                            ? <ChevronRight size={14} aria-hidden="true" />
                                            : <ChevronDown size={14} aria-hidden="true" />}
                                        <span className="act-day-label">{group.label}</span>
                                        <span className="act-day-count">{formatNumber(dayTotal)} Check-Ins</span>
                                    </button>
                                </td>
                            </tr>
                            {!collapsed && group.rows.map((record) => (
                                <Row
                                    key={record.id}
                                    record={record}
                                    onViewDetails={onViewDetails}
                                    isSelected={selectedId === record.id}
                                />
                            ))}
                        </tbody>
                    );
                })}
            </table>
        </div>
    );
}
