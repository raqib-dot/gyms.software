import React from 'react';
import { Loader2 } from 'lucide-react';

export const showToast = (message, tone = 'success') => {
    const container = document.getElementById('toast-container') || document.body;
    const toast = document.createElement('div');
    toast.className = `sys-toast is-${tone}`;
    toast.setAttribute('role', tone === 'error' ? 'alert' : 'status');
    toast.textContent = message;
    container.appendChild(toast);
    window.setTimeout(() => toast.remove(), 4200);
};

export const fieldErrors = (errors, name) => (Array.isArray(errors?.[name]) ? errors[name] : []);

export function Spinner({ size = 15 }) {
    return <Loader2 size={size} className="sys-spinner" aria-hidden="true" />;
}

export function SectionCard({ title, subtitle, action, tone = '', children, labelId }) {
    return (
        <section className={`sys-panel ${tone}`} aria-labelledby={labelId}>
            <header className="sys-panel-head">
                <div className="sys-panel-title">
                    <h2 id={labelId}>{title}</h2>
                    {subtitle ? <p>{subtitle}</p> : null}
                </div>
                {action || null}
            </header>
            {children}
        </section>
    );
}

export function Switch({ checked, disabled = false, onChange, labelledBy, describedBy }) {
    return (
        <span className="sys-switch-wrap">
            <input
                type="checkbox"
                className="sys-switch-input"
                role="switch"
                checked={checked}
                disabled={disabled}
                aria-labelledby={labelledBy}
                aria-describedby={describedBy}
                onChange={(event) => onChange?.(event.target.checked)}
            />
            <span className="sys-switch" aria-hidden="true" />
        </span>
    );
}

export function Badge({ tone = 'neutral', icon: Icon, children }) {
    return (
        <span className={`sys-badge is-${tone}`}>
            {Icon ? <Icon size={12} aria-hidden="true" /> : null}
            {children}
        </span>
    );
}

export function FieldError({ errors, name, id }) {
    const messages = fieldErrors(errors, name);
    if (messages.length === 0) {
        return null;
    }

    return <small className="sys-error" id={id} role="alert">{messages[0]}</small>;
}
