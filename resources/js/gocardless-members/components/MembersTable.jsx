import React, { useEffect, useLayoutEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import {
    ArrowDown,
    ArrowUp,
    ArrowUpDown,
    CreditCard,
    EllipsisVertical,
    Eye,
    RotateCcw,
    UserRound,
} from 'lucide-react';

function SortHeader({ label, column, query, onSort }) {
    const active = query.sort === column;
    const Icon = active ? (query.dir === 'desc' ? ArrowDown : ArrowUp) : ArrowUpDown;

    return (
        <button type="button" className="gcm-th-sort" onClick={() => onSort(column)}>
            {label}
            <Icon size={13} aria-hidden="true" />
        </button>
    );
}

/* The actions column lives inside a horizontally scrolling panel, so the menu
   renders in a portal on document.body, fixed-positioned against its trigger. */
function RowMenu({ row, open, anchorRef, busy, onRetry, onClose }) {
    const menuRef = useRef(null);
    const [position, setPosition] = useState(null);

    useLayoutEffect(() => {
        if (!open) {
            setPosition(null);
            return undefined;
        }

        const place = () => {
            const trigger = anchorRef.current;
            const menu = menuRef.current;

            if (!trigger || !menu) {
                return;
            }

            const rect = trigger.getBoundingClientRect();
            const width = menu.offsetWidth;
            const height = menu.offsetHeight;
            const gap = 8;
            const margin = 12;
            const roomBelow = window.innerHeight - rect.bottom - gap - margin;
            const flipUp = roomBelow < height && rect.top - gap - margin > height;
            const maxLeft = Math.max(margin, window.innerWidth - width - margin);

            setPosition({
                left: Math.min(Math.max(margin, rect.right - width), maxLeft),
                top: flipUp ? rect.top - gap - height : rect.bottom + gap,
            });
        };

        place();
        window.addEventListener('resize', place);
        window.addEventListener('scroll', place, true);

        return () => {
            window.removeEventListener('resize', place);
            window.removeEventListener('scroll', place, true);
        };
    }, [open, anchorRef]);

    useEffect(() => {
        if (!open) {
            return undefined;
        }

        const handlePointerDown = (event) => {
            if (menuRef.current?.contains(event.target) || anchorRef.current?.contains(event.target)) {
                return;
            }

            onClose();
        };
        const handleKeyDown = (event) => {
            if (event.key === 'Escape') {
                onClose();
            }
        };

        document.addEventListener('mousedown', handlePointerDown);
        document.addEventListener('keydown', handleKeyDown);

        return () => {
            document.removeEventListener('mousedown', handlePointerDown);
            document.removeEventListener('keydown', handleKeyDown);
        };
    }, [open, anchorRef, onClose]);

    if (!open || typeof document === 'undefined') {
        return null;
    }

    return createPortal(
        <div className="gcm">
            <div
                ref={menuRef}
                className="gcm-row-menu"
                role="menu"
                aria-label={`${row.member.name} actions`}
                style={{
                    left: `${position?.left ?? 0}px`,
                    top: `${position?.top ?? 0}px`,
                    visibility: position ? 'visible' : 'hidden',
                }}
            >
                <a role="menuitem" href={row.urls.show}>
                    <Eye size={14} aria-hidden="true" />
                    Billing details and refunds
                </a>
                {row.member.url && (
                    <a role="menuitem" href={row.member.url}>
                        <UserRound size={14} aria-hidden="true" />
                        Member profile
                    </a>
                )}
                {row.urls.payments && (
                    <a role="menuitem" href={row.urls.payments}>
                        <CreditCard size={14} aria-hidden="true" />
                        Payment history
                    </a>
                )}
                {row.action.retry_url && (
                    <button
                        type="button"
                        role="menuitem"
                        disabled={busy}
                        onClick={() => {
                            onClose();
                            onRetry(row);
                        }}
                    >
                        <RotateCcw size={14} aria-hidden="true" />
                        Retry failed payment
                    </button>
                )}
            </div>
        </div>,
        document.body,
    );
}

function Row({ row, busy, onRetry, isMenuOpen, onToggleMenu, onCloseMenu }) {
    const kebabRef = useRef(null);

    return (
        <tr>
            <td>
                <div className="gcm-member">
                    <span className="gcm-avatar" aria-hidden="true">
                        {row.member.photo_url
                            ? <img src={row.member.photo_url} alt="" loading="lazy" />
                            : row.member.initials}
                    </span>
                    <div>
                        {row.member.url
                            ? <a className="gcm-member-name" href={row.member.url}>{row.member.name}</a>
                            : <p className="gcm-member-name">{row.member.name}</p>}
                        <p className="gcm-cell-sub">{row.member.email}</p>
                    </div>
                </div>
            </td>
            <td>
                <p className="gcm-cell-main">{row.plan.name}</p>
                {row.plan.price && <p className="gcm-cell-sub">{row.plan.price}</p>}
            </td>
            <td>
                <span className="gcm-badge" data-tone={row.mandate.tone}>{row.mandate.label}</span>
            </td>
            <td>
                <p className="gcm-cell-main">{row.subscription.label}</p>
                {row.subscription.sub && <p className="gcm-cell-sub">{row.subscription.sub}</p>}
            </td>
            <td>
                <p className="gcm-cell-main">{row.next_billing.label}</p>
                {row.next_billing.sub && (
                    <p className="gcm-cell-sub" data-tone={row.next_billing.sub_tone}>{row.next_billing.sub}</p>
                )}
            </td>
            <td>
                {row.last_payment ? (
                    <>
                        <p className="gcm-cell-main">{row.last_payment.date}</p>
                        <p className="gcm-cell-sub">
                            {row.last_payment.amount}{' '}
                            <span className="gcm-chip" data-tone={row.last_payment.tone}>{row.last_payment.status}</span>
                        </p>
                        {row.last_payment.gocardless_status && (
                            <p className="gcm-cell-sub" data-tone={row.last_payment.gocardless_status.tone}>
                                GoCardless: {row.last_payment.gocardless_status.label}
                            </p>
                        )}
                    </>
                ) : (
                    <>
                        <p className="gcm-cell-main">—</p>
                        <p className="gcm-cell-sub">No payments yet</p>
                    </>
                )}
            </td>
            <td>
                <p className="gcm-cell-main">{row.billing_amount}</p>
            </td>
            <td>
                <div className="gcm-row-actions">
                    {row.action.type === 'retry' ? (
                        <button
                            type="button"
                            className="gcm-row-button"
                            data-kind="retry"
                            disabled={busy}
                            onClick={() => onRetry(row)}
                        >
                            {busy ? 'Retrying…' : 'Retry'}
                        </button>
                    ) : (
                        <a
                            className="gcm-row-button"
                            data-kind={row.action.type === 'follow-up' ? 'follow-up' : 'view'}
                            href={row.urls.show}
                        >
                            {row.action.label}
                        </a>
                    )}
                    <button
                        ref={kebabRef}
                        type="button"
                        className="gcm-kebab"
                        aria-haspopup="menu"
                        aria-expanded={isMenuOpen}
                        aria-label={`More actions for ${row.member.name}`}
                        title="More actions"
                        onClick={onToggleMenu}
                    >
                        <EllipsisVertical size={16} aria-hidden="true" />
                    </button>
                    <RowMenu
                        row={row}
                        open={isMenuOpen}
                        anchorRef={kebabRef}
                        busy={busy}
                        onRetry={onRetry}
                        onClose={onCloseMenu}
                    />
                </div>
            </td>
        </tr>
    );
}

export default function MembersTable({ rows, query, loading, onSort, onRetry }) {
    const [openMenuId, setOpenMenuId] = useState(null);
    const [busyId, setBusyId] = useState(null);

    const handleRetry = async (row) => {
        setBusyId(row.id);
        await onRetry(row);
        setBusyId(null);
    };

    return (
        <div className="gcm-table-scroll">
            <table className={`gcm-table${loading ? ' is-loading' : ''}`}>
                <thead>
                    <tr>
                        <th><SortHeader label="Member" column="member" query={query} onSort={onSort} /></th>
                        <th>Plan</th>
                        <th>Mandate</th>
                        <th>Subscription</th>
                        <th><SortHeader label="Next billing" column="next_billing" query={query} onSort={onSort} /></th>
                        <th>Last payment</th>
                        <th>Billing amount</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                    {rows.length === 0 ? (
                        <tr>
                            <td colSpan={8}>
                                <div className="gcm-empty">
                                    <strong>No GoCardless members matched the current filter.</strong>
                                    Try a different tab, or clear the search and date range.
                                </div>
                            </td>
                        </tr>
                    ) : rows.map((row) => (
                        <Row
                            key={row.id}
                            row={row}
                            busy={busyId === row.id}
                            onRetry={handleRetry}
                            isMenuOpen={openMenuId === row.id}
                            onToggleMenu={() => setOpenMenuId((value) => (value === row.id ? null : row.id))}
                            onCloseMenu={() => setOpenMenuId(null)}
                        />
                    ))}
                </tbody>
            </table>
        </div>
    );
}
