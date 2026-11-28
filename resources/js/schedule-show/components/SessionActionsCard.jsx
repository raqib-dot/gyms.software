import React, { forwardRef, useEffect, useRef, useState } from 'react';
import { ChevronDown, ExternalLink, Pencil, Trash2 } from 'lucide-react';
import { Modal } from './bits';

/** Cancel-session form plus the overflow menu for the rarer session actions. */
const SessionActionsCard = forwardRef(function SessionActionsCard(
    { session, stats, series, urls, busy, onCancelSession, onDeleteFuture, onEdit },
    ref,
) {
    const [reason, setReason] = useState('');
    const [notifyMembers, setNotifyMembers] = useState(true);
    const [confirmOpen, setConfirmOpen] = useState(false);
    const [menuOpen, setMenuOpen] = useState(false);
    const menuRef = useRef(null);

    useEffect(() => {
        if (!menuOpen) {
            return;
        }

        const onDown = (event) => {
            if (!menuRef.current?.contains(event.target)) {
                setMenuOpen(false);
            }
        };
        document.addEventListener('mousedown', onDown);
        return () => document.removeEventListener('mousedown', onDown);
    }, [menuOpen]);

    const subscriberCount = stats.booked + stats.waitlisted;

    if (session.status === 'cancelled') {
        return (
            <section className="ssd-card" ref={ref}>
                <div className="ssd-card-head">
                    <h2>Session Actions</h2>
                </div>
                <div className="ssd-card-body">
                    <div className="ssd-cancelled-note" role="status">
                        <p><strong>This session is cancelled.</strong></p>
                        <p>
                            Reason: {session.cancellation?.reason || '—'}
                            {session.cancellation?.atLabel ? ` · ${session.cancellation.atLabel}` : ''}
                            {session.cancellation?.byName ? ` · by ${session.cancellation.byName}` : ''}
                        </p>
                    </div>
                </div>
            </section>
        );
    }

    return (
        <section className="ssd-card" ref={ref}>
            <div className="ssd-card-head">
                <h2>Session Actions</h2>
            </div>
            <div className="ssd-card-body">
                <div className="ssd-sidebar-stack">
                    <div className="ssd-field">
                        <label htmlFor="ssd-cancel-reason">Cancellation reason (optional)</label>
                        <textarea
                            id="ssd-cancel-reason"
                            className="ssd-textarea"
                            rows={3}
                            maxLength={500}
                            placeholder="e.g. Trainer is ill"
                            value={reason}
                            onChange={(event) => setReason(event.target.value)}
                        />
                    </div>

                    <label className="ssd-check">
                        <input
                            type="checkbox"
                            checked={notifyMembers}
                            onChange={(event) => setNotifyMembers(event.target.checked)}
                        />
                        <span>
                            <span className="ssd-check-title">Notify members</span>
                            <span className="ssd-check-sub">
                                Send email + inbox notifications to members subscribed to this session.
                            </span>
                        </span>
                    </label>

                    <button
                        type="button"
                        className="ssd-button"
                        data-variant="danger"
                        data-block="true"
                        disabled={busy}
                        onClick={() => setConfirmOpen(true)}
                    >
                        Cancel session
                    </button>

                    <div className="ssd-row-menu" ref={menuRef} style={{ display: 'block' }}>
                        <button
                            type="button"
                            className="ssd-button"
                            data-block="true"
                            aria-expanded={menuOpen}
                            onClick={() => setMenuOpen((value) => !value)}
                        >
                            More actions
                            <ChevronDown size={14} aria-hidden="true" />
                        </button>
                        {menuOpen && (
                            <div className="ssd-menu-list" data-drop="up" role="menu" style={{ left: 0, right: 0 }}>
                                <button type="button" role="menuitem" onClick={() => { setMenuOpen(false); onEdit(); }}>
                                    <Pencil size={14} aria-hidden="true" />
                                    Edit session
                                </button>
                                {urls.classType && (
                                    <a role="menuitem" href={urls.classType}>
                                        <ExternalLink size={14} aria-hidden="true" />
                                        View class type
                                    </a>
                                )}
                                {series.canDeleteFuture && (
                                    <button
                                        type="button"
                                        role="menuitem"
                                        data-tone="red"
                                        onClick={() => { setMenuOpen(false); onDeleteFuture(); }}
                                    >
                                        <Trash2 size={14} aria-hidden="true" />
                                        Delete this + future ({series.futureCount})
                                    </button>
                                )}
                            </div>
                        )}
                    </div>
                </div>
            </div>

            {confirmOpen && (
                <Modal
                    title="Cancel this session?"
                    subtitle={`All ${subscriberCount} active booking(s) will be cancelled and the session stays on the calendar as Cancelled.${notifyMembers ? ' Subscribed members will be notified.' : ''}`}
                    onClose={() => !busy && setConfirmOpen(false)}
                >
                    <div className="ssd-modal-actions">
                        <button type="button" className="ssd-button" disabled={busy} onClick={() => setConfirmOpen(false)}>
                            Go back
                        </button>
                        <button
                            type="button"
                            className="ssd-button"
                            data-variant="danger"
                            disabled={busy}
                            onClick={async () => {
                                await onCancelSession({ reason, notify_members: notifyMembers });
                                setConfirmOpen(false);
                            }}
                        >
                            {busy ? 'Cancelling…' : 'Cancel session'}
                        </button>
                    </div>
                </Modal>
            )}
        </section>
    );
});

export default SessionActionsCard;
