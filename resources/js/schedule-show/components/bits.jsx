import React, { useEffect, useLayoutEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { MoreVertical } from 'lucide-react';

export const csrfToken = () => document.querySelector('meta[name="csrf-token"]')?.content ?? '';

/**
 * POST (or PUT/DELETE) to a controller endpoint and resolve with its JSON body.
 * Throws an Error whose message is ready to show in the UI.
 */
export async function postJson(url, body = null, method = 'POST') {
    const headers = {
        Accept: 'application/json',
        'X-CSRF-TOKEN': csrfToken(),
        'X-Requested-With': 'XMLHttpRequest',
    };

    let payload;
    if (body !== null) {
        headers['Content-Type'] = 'application/json';
        payload = JSON.stringify(body);
    }

    const response = await fetch(url, { method, headers, body: payload });
    const data = await response.json().catch(() => ({}));

    if (!response.ok) {
        const firstError = data.errors ? Object.values(data.errors).flat()[0] : null;
        throw new Error(firstError || data.message || `The request failed (HTTP ${response.status}).`);
    }

    return data;
}

/** Percent for display: "63.6%", or an em dash when there is no denominator. */
export const fmtPercent = (value) => (value === null || value === undefined ? '—' : `${value}%`);

export function Badge({ tone = 'gray', dot = false, children }) {
    return (
        <span className="ssd-badge" data-tone={tone}>
            {dot && <span className="ssd-badge-dot" aria-hidden="true" />}
            {children}
        </span>
    );
}

export function IconTile({ icon: Icon, tone = 'gray', size = 16 }) {
    return (
        <span className="ssd-icon-tile" data-tone={tone} aria-hidden="true">
            <Icon size={size} />
        </span>
    );
}

export function Avatar({ person }) {
    return (
        <span className="ssd-avatar" aria-hidden="true">
            {person?.avatarUrl
                ? <img src={person.avatarUrl} alt="" />
                : (person?.initials ?? '?')}
        </span>
    );
}

/** Centered dialog with overlay; closes on Escape and overlay click. */
export function Modal({ title, subtitle = null, size = null, onClose, children }) {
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
        <div className="ssd-modal-overlay" onMouseDown={(event) => event.target === event.currentTarget && onClose()}>
            <div className="ssd-modal" data-size={size ?? undefined} role="dialog" aria-modal="true" aria-label={title}>
                <h3>{title}</h3>
                {subtitle && <p className="ssd-modal-sub">{subtitle}</p>}
                {children}
            </div>
        </div>
    );
}

/**
 * Kebab menu rendered through a portal so the table's overflow container
 * cannot clip it. `items`: [{ key, label, icon, tone, onSelect, href }].
 */
export function RowMenu({ items, label = 'Row actions' }) {
    const [open, setOpen] = useState(false);
    const [position, setPosition] = useState(null);
    const triggerRef = useRef(null);
    const menuRef = useRef(null);

    useLayoutEffect(() => {
        if (!open || !triggerRef.current) {
            return;
        }

        const place = () => {
            const rect = triggerRef.current.getBoundingClientRect();
            const menuHeight = menuRef.current?.offsetHeight ?? 0;
            const dropUp = rect.bottom + menuHeight + 8 > window.innerHeight && rect.top - menuHeight - 8 > 0;

            setPosition({
                top: dropUp ? rect.top - menuHeight - 4 : rect.bottom + 4,
                right: window.innerWidth - rect.right,
            });
        };

        place();
        window.addEventListener('resize', place);
        window.addEventListener('scroll', place, true);
        return () => {
            window.removeEventListener('resize', place);
            window.removeEventListener('scroll', place, true);
        };
    }, [open]);

    useEffect(() => {
        if (!open) {
            return;
        }

        const onDown = (event) => {
            if (!menuRef.current?.contains(event.target) && !triggerRef.current?.contains(event.target)) {
                setOpen(false);
            }
        };
        const onKey = (event) => {
            if (event.key === 'Escape') {
                setOpen(false);
            }
        };

        document.addEventListener('mousedown', onDown);
        document.addEventListener('keydown', onKey);
        return () => {
            document.removeEventListener('mousedown', onDown);
            document.removeEventListener('keydown', onKey);
        };
    }, [open]);

    if (!items.length) {
        return null;
    }

    return (
        <span className="ssd-row-menu">
            <button
                ref={triggerRef}
                type="button"
                className="ssd-row-menu-trigger"
                aria-label={label}
                aria-expanded={open}
                onClick={() => setOpen((value) => !value)}
            >
                <MoreVertical size={15} aria-hidden="true" />
            </button>
            {open && createPortal(
                <div
                    ref={menuRef}
                    className="ssd-menu-list"
                    role="menu"
                    style={{ position: 'fixed', top: position?.top ?? -9999, right: position?.right ?? 0 }}
                >
                    {items.map((item) => item.href ? (
                        <a key={item.key} role="menuitem" href={item.href} data-tone={item.tone ?? undefined}>
                            {item.icon && <item.icon size={14} aria-hidden="true" />}
                            {item.label}
                        </a>
                    ) : (
                        <button
                            key={item.key}
                            type="button"
                            role="menuitem"
                            data-tone={item.tone ?? undefined}
                            onClick={() => {
                                setOpen(false);
                                item.onSelect();
                            }}
                        >
                            {item.icon && <item.icon size={14} aria-hidden="true" />}
                            {item.label}
                        </button>
                    ))}
                </div>,
                document.body,
            )}
        </span>
    );
}
