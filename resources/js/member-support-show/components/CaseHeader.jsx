import React, { useEffect, useRef, useState } from 'react';
import { CircleCheck, CircleX, Reply, RotateCcw, UserPlus } from 'lucide-react';
import { Chip } from './bits';

/**
 * The assign button with its staff dropdown. Options come from the payload —
 * every responder-role staff member at the gym, plus an unassign row.
 */
function AssignMenu({ assign, busy, onAssign }) {
    const [open, setOpen] = useState(false);
    const wrapRef = useRef(null);

    useEffect(() => {
        if (!open) {
            return undefined;
        }

        const close = (event) => {
            if (!wrapRef.current?.contains(event.target)) {
                setOpen(false);
            }
        };

        document.addEventListener('mousedown', close);
        return () => document.removeEventListener('mousedown', close);
    }, [open]);

    if (!assign?.available || assign.options.length === 0) {
        return null;
    }

    return (
        <div className="mss-assign" ref={wrapRef}>
            <button
                type="button"
                className="sts-button"
                disabled={busy}
                aria-haspopup="menu"
                aria-expanded={open}
                onClick={() => setOpen((current) => !current)}
            >
                <UserPlus size={14} aria-hidden="true" />
                Assign
            </button>

            {open && (
                <div className="mss-menu" role="menu">
                    {assign.options.map((option) => (
                        <button
                            key={option.id}
                            type="button"
                            role="menuitem"
                            className="mss-menu-item"
                            data-active={assign.current === option.id ? 'true' : undefined}
                            onClick={() => {
                                setOpen(false);
                                onAssign(option.id);
                            }}
                        >
                            <span className="mss-menu-name">{option.name}</span>
                            <span className="mss-menu-role">{option.role}</span>
                            {assign.current === option.id && <CircleCheck size={14} aria-hidden="true" />}
                        </button>
                    ))}
                    {assign.current !== null && (
                        <button
                            type="button"
                            role="menuitem"
                            className="mss-menu-item mss-menu-unassign"
                            onClick={() => {
                                setOpen(false);
                                onAssign(null);
                            }}
                        >
                            <span className="mss-menu-name">Unassign</span>
                        </button>
                    )}
                </div>
            )}
        </div>
    );
}

export default function CaseHeader({ meta, assign, busy, onReply, onClose, onReopen, onAssign }) {
    return (
        <header className="sts-card mss-case-head">
            <div className="mss-case-head-top">
                <span className="mss-eyebrow">Member Support</span>
                <div className="sts-page-actions">
                    {!meta.is_closed && (
                        <button type="button" className="sts-button sts-button-accent" onClick={onReply}>
                            <Reply size={14} aria-hidden="true" />
                            Reply
                        </button>
                    )}
                    {meta.is_closed ? (
                        <button type="button" className="sts-button" disabled={busy} onClick={onReopen}>
                            <RotateCcw size={14} aria-hidden="true" />
                            Reopen case
                        </button>
                    ) : (
                        <button type="button" className="sts-button" disabled={busy} onClick={onClose}>
                            <CircleX size={14} aria-hidden="true" />
                            Close case
                        </button>
                    )}
                    <AssignMenu assign={assign} busy={busy} onAssign={onAssign} />
                </div>
            </div>

            <h1>{meta.subject}</h1>

            <div className="mss-case-meta">
                <p className="mss-case-meta-line">
                    {meta.reference}
                    <span aria-hidden="true">·</span>
                    Account: {meta.account}
                    <span aria-hidden="true">·</span>
                    Last updated: {meta.last_updated}
                </p>
                <div className="sts-head-badges">
                    <Chip tone={meta.status.tone}>{meta.status.label}</Chip>
                    <Chip tone={meta.category.tone}>{meta.category.label}</Chip>
                    <Chip tone={meta.priority.tone}>{meta.priority.label}</Chip>
                </div>
            </div>
        </header>
    );
}
