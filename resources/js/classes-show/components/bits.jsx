import React, { useEffect } from 'react';

export const csrfToken = () => document.querySelector('meta[name="csrf-token"]')?.content ?? '';

/**
 * POST (or DELETE) to a controller endpoint and resolve with its JSON body.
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

export function Badge({ tone = 'gray', dot = false, children }) {
    return (
        <span className="csd-badge" data-tone={tone}>
            {dot && <span className="csd-badge-dot" aria-hidden="true" />}
            {children}
        </span>
    );
}

export function IconTile({ icon: Icon, tone = 'gray', size = 16 }) {
    return (
        <span className="csd-icon-tile" data-tone={tone} aria-hidden="true">
            <Icon size={size} />
        </span>
    );
}

export function Avatar({ person, size = 26 }) {
    return (
        <span className="csd-avatar" style={{ width: size, height: size }} aria-hidden="true">
            {person?.avatarUrl
                ? <img src={person.avatarUrl} alt="" />
                : (person?.initials ?? '?')}
        </span>
    );
}

/** Centered dialog with overlay; closes on Escape and overlay click. */
export function Modal({ title, subtitle = null, onClose, children }) {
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
        <div className="csd-modal-overlay" onMouseDown={(event) => event.target === event.currentTarget && onClose()}>
            <div className="csd-modal" role="dialog" aria-modal="true" aria-label={title}>
                <h3>{title}</h3>
                {subtitle && <p className="csd-modal-sub">{subtitle}</p>}
                {children}
            </div>
        </div>
    );
}
