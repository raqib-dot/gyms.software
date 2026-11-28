import React from 'react';
import { Loader2 } from 'lucide-react';

export const showToast = (message, tone = 'success') => {
    const container = document.getElementById('toast-container') || document.body;
    const toast = document.createElement('div');
    toast.className = `sov-toast is-${tone}`;
    toast.setAttribute('role', tone === 'error' ? 'alert' : 'status');
    toast.textContent = message;
    container.appendChild(toast);
    window.setTimeout(() => toast.remove(), 4200);
};

export function Spinner({ size = 15 }) {
    return <Loader2 size={size} className="sov-spinner" aria-hidden="true" />;
}

export function Badge({ tone = 'slate', children }) {
    return <span className={`sov-badge is-${tone}`}>{children}</span>;
}

export function Card({ title, action, children, className = '', labelId }) {
    return (
        <section className={`sov-card ${className}`.trim()} aria-labelledby={labelId}>
            {title ? (
                <header className="sov-card-head">
                    <h2 id={labelId}>{title}</h2>
                    {action ?? null}
                </header>
            ) : null}
            {children}
        </section>
    );
}
