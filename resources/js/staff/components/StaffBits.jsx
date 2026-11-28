import React, { useEffect, useLayoutEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { ShieldCheck, ShieldOff } from 'lucide-react';

/** Photo when the staff member has one, initials when they do not. */
export function Avatar({ person, size = 'md' }) {
    if (person.photo_url) {
        return (
            <img
                className="stf-avatar"
                data-size={size}
                src={person.photo_url}
                alt=""
                loading="lazy"
            />
        );
    }

    return (
        <span className="stf-avatar" data-size={size} data-fallback="true" aria-hidden="true">
            {person.initials}
        </span>
    );
}

export function RolePill({ role }) {
    return <span className="stf-pill" data-role={role.key}>{role.label}</span>;
}

export function StatusPill({ status }) {
    return (
        <span className="stf-status" data-status={status.key}>
            <span className="stf-status-dot" aria-hidden="true" />
            {status.label}
        </span>
    );
}

export function TwoFactorBadge({ security }) {
    const on = security.two_factor;
    const Icon = on ? ShieldCheck : ShieldOff;

    return (
        <span className="stf-2fa" data-on={on ? 'true' : 'false'}>
            <Icon size={14} aria-hidden="true" />
            {on ? '2FA on' : '2FA off'}
        </span>
    );
}

/**
 * Menu surface drawn on document.body. The table scrolls sideways and the
 * detail panel has its own overflow, so both would clip a menu rendered inline.
 */
export function Popover({ open, anchorRef, onClose, align = 'start', label, children }) {
    const surfaceRef = useRef(null);
    const [position, setPosition] = useState(null);

    useLayoutEffect(() => {
        if (!open) {
            setPosition(null);
            return undefined;
        }

        const place = () => {
            const trigger = anchorRef.current;
            const surface = surfaceRef.current;

            if (!trigger || !surface) {
                return;
            }

            const rect = trigger.getBoundingClientRect();
            const width = surface.offsetWidth;
            const height = surface.offsetHeight;
            const gap = 6;
            const margin = 12;
            const roomBelow = window.innerHeight - rect.bottom - gap - margin;
            const flipUp = roomBelow < height && rect.top - gap - margin > height;
            const rawLeft = align === 'end' ? rect.right - width : rect.left;
            const maxLeft = Math.max(margin, window.innerWidth - width - margin);

            setPosition({
                left: Math.min(Math.max(margin, rawLeft), maxLeft),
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
    }, [open, anchorRef, align, children]);

    useEffect(() => {
        if (!open) {
            return undefined;
        }

        const handlePointerDown = (event) => {
            if (surfaceRef.current?.contains(event.target) || anchorRef.current?.contains(event.target)) {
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
        <div className="staff-react stf-layer">
            <div
                ref={surfaceRef}
                className="stf-popover"
                role="menu"
                aria-label={label}
                style={{
                    left: `${position?.left ?? 0}px`,
                    top: `${position?.top ?? 0}px`,
                    visibility: position ? 'visible' : 'hidden',
                }}
            >
                {children}
            </div>
        </div>,
        document.body,
    );
}

export function EmptyBlock({ icon: Icon, title, body, children }) {
    return (
        <div className="stf-empty">
            {Icon && <Icon size={30} aria-hidden="true" />}
            <h3>{title}</h3>
            {body && <p>{body}</p>}
            {children}
        </div>
    );
}
