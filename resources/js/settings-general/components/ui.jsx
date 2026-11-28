import React from 'react';
import { Loader2 } from 'lucide-react';

export const showToast = (message, tone = 'success') => {
    const container = document.getElementById('toast-container') || document.body;
    const toast = document.createElement('div');
    toast.className = `gs-toast is-${tone}`;
    toast.setAttribute('role', tone === 'error' ? 'alert' : 'status');
    toast.textContent = message;
    container.appendChild(toast);
    window.setTimeout(() => toast.remove(), 4600);
};

// Turns a two-letter country code into its flag emoji, so the pickers can show
// one without shipping an image set.
export const countryFlag = (code) => {
    const value = (code ?? '').trim().toUpperCase();

    if (!/^[A-Z]{2}$/.test(value)) {
        return '';
    }

    return String.fromCodePoint(...[...value].map((letter) => 0x1f1e6 + letter.charCodeAt(0) - 65));
};

export function Spinner({ size = 15 }) {
    return <Loader2 size={size} className="gs-spinner" aria-hidden="true" />;
}

export function Card({ title, description, action, children, className = '', id }) {
    const headingId = id ? `${id}-heading` : undefined;

    return (
        <section className={`gs-card ${className}`.trim()} id={id} aria-labelledby={headingId}>
            {title ? (
                <header className="gs-card-head">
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
        <div className={`gs-field ${className}`.trim()}>
            {label ? (
                <label htmlFor={htmlFor}>
                    {label}
                    {required ? <span className="gs-required" aria-hidden="true">*</span> : null}
                </label>
            ) : null}
            {children}
            {error ? <p className="gs-error">{error}</p> : null}
            {!error && hint ? <p className="gs-hint">{hint}</p> : null}
        </div>
    );
}

export function TextInput({ id, value, onChange, error, ...rest }) {
    return (
        <input
            id={id}
            className="gs-input"
            value={value ?? ''}
            aria-invalid={error ? 'true' : undefined}
            onChange={(event) => onChange(event.target.value)}
            {...rest}
        />
    );
}

export function Select({ id, value, onChange, options = [], error, disabled, ...rest }) {
    return (
        <select
            id={id}
            className="gs-select"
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

export function Toggle({ checked, onChange, label, disabled = false }) {
    return (
        <button
            type="button"
            className="gs-toggle"
            role="switch"
            aria-checked={checked ? 'true' : 'false'}
            aria-label={label}
            disabled={disabled}
            onClick={() => onChange(!checked)}
        />
    );
}
