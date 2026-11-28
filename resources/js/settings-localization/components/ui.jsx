import React from 'react';
import { Loader2 } from 'lucide-react';

export const showToast = (message, tone = 'success') => {
    const container = document.getElementById('toast-container') || document.body;
    const toast = document.createElement('div');
    toast.className = `lz-toast is-${tone}`;
    toast.setAttribute('role', tone === 'error' ? 'alert' : 'status');
    toast.textContent = message;
    container.appendChild(toast);
    window.setTimeout(() => toast.remove(), 4600);
};

export function Spinner({ size = 15 }) {
    return <Loader2 size={size} className="lz-spinner" aria-hidden="true" />;
}

export function Card({ title, description, action, children, className = '', id }) {
    const headingId = id ? `${id}-heading` : undefined;

    return (
        <section className={`lz-card ${className}`.trim()} id={id} aria-labelledby={headingId}>
            {title ? (
                <header className="lz-card-head">
                    <div>
                        <h2 id={headingId}>{title}</h2>
                        {description ? <p>{description}</p> : null}
                    </div>
                    {action ?? null}
                </header>
            ) : null}
            {children}
        </section>
    );
}

export function Field({ label, htmlFor, required = false, hint, error, className = '', children }) {
    return (
        <div className={`lz-field ${className}`.trim()}>
            {label ? (
                <label htmlFor={htmlFor}>
                    {label}
                    {required ? <span className="lz-required" aria-hidden="true">*</span> : null}
                </label>
            ) : null}
            {children}
            {error ? <p className="lz-error">{error}</p> : null}
            {!error && hint ? <p className="lz-hint">{hint}</p> : null}
        </div>
    );
}

export function Select({ id, value, onChange, options = [], error, disabled, ...rest }) {
    return (
        <select
            id={id}
            className="lz-select"
            value={value ?? ''}
            disabled={disabled}
            aria-invalid={error ? 'true' : undefined}
            onChange={(event) => onChange(event.target.value)}
            {...rest}
        >
            {options.map((option) => (
                <option key={option.value} value={option.value}>{option.label}</option>
            ))}
        </select>
    );
}

/** A short note under a field group, tinted to match its weight. */
export function Note({ tone = 'info', children }) {
    return (
        <p className={`lz-note is-${tone}`}>
            <span aria-hidden="true" className="lz-note-dot" />
            <span>{children}</span>
        </p>
    );
}
