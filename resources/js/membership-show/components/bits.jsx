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

const RELOAD_TOAST_KEY = 'membership-show:reload-toast';

/**
 * Reload the page and show `message` once it is back. A plain reload wipes
 * the toast before anyone can read it.
 */
export function reloadWithToast(message) {
    try {
        window.sessionStorage.setItem(RELOAD_TOAST_KEY, JSON.stringify({ path: window.location.pathname, message }));
    } catch {
        // No session storage: the page still reloads, without the message.
    }
    window.location.reload();
}

/** The message left by reloadWithToast for this page, read once. */
export function takeReloadToast() {
    try {
        const stored = window.sessionStorage.getItem(RELOAD_TOAST_KEY);
        if (stored === null) {
            return null;
        }
        window.sessionStorage.removeItem(RELOAD_TOAST_KEY);
        const { path, message } = JSON.parse(stored);

        return path === window.location.pathname && typeof message === 'string' ? message : null;
    } catch {
        return null;
    }
}

/** A card with the icon-chip header the whole page uses. */
export function SectionCard({ icon: Icon, iconTone, title, actions = null, flush = false, children }) {
    return (
        <section className="msd-card">
            <div className="msd-card-head">
                {Icon && (
                    <span className="msd-card-icon" data-tone={iconTone} aria-hidden="true">
                        <Icon size={15} />
                    </span>
                )}
                <h2>{title}</h2>
                {actions && <div style={{ marginLeft: 'auto' }}>{actions}</div>}
            </div>
            <div className="msd-card-body" data-flush={flush ? 'true' : undefined}>{children}</div>
        </section>
    );
}

export function Badge({ tone = 'gray', children }) {
    return <span className="msd-badge" data-tone={tone}>{children}</span>;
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
        <div className="msd-modal-overlay" onMouseDown={(event) => event.target === event.currentTarget && onClose()}>
            <div className="msd-modal" role="dialog" aria-modal="true" aria-label={title}>
                <h3>{title}</h3>
                {subtitle && <p className="msd-modal-sub">{subtitle}</p>}
                {children}
            </div>
        </div>
    );
}
