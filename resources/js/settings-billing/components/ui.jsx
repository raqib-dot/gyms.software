import React from 'react';
import { Banknote, CreditCard, Landmark, Loader2, Settings2, Wallet } from 'lucide-react';

export const showToast = (message, tone = 'success') => {
    const container = document.getElementById('toast-container') || document.body;
    const toast = document.createElement('div');
    toast.className = `gb-toast is-${tone}`;
    toast.setAttribute('role', tone === 'error' ? 'alert' : 'status');
    toast.textContent = message;
    container.appendChild(toast);
    window.setTimeout(() => toast.remove(), 4600);
};

const PROVIDER_ICONS = {
    cash: Banknote,
    manual: Banknote,
    stripe: CreditCard,
    gocardless: Landmark,
    paypal: Wallet,
    settings: Settings2,
};

export function Spinner({ size = 15 }) {
    return <Loader2 size={size} className="gb-spinner" aria-hidden="true" />;
}

/** The square provider badge used on cards, activity rows and the events table. */
export function ProviderMark({ provider, size = 'md' }) {
    const Icon = PROVIDER_ICONS[provider] ?? CreditCard;

    return (
        <span className={`gb-mark is-${provider} is-${size}`} aria-hidden="true">
            <Icon size={size === 'sm' ? 14 : 18} />
        </span>
    );
}

export function Badge({ tone = 'muted', children }) {
    return <span className={`gb-badge is-${tone}`}>{children}</span>;
}

export function Card({ title, description, action, children, className = '', id }) {
    const headingId = id ? `${id}-heading` : undefined;

    return (
        <section className={`gb-card ${className}`.trim()} id={id} aria-labelledby={headingId}>
            {title ? (
                <header className="gb-card-head">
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

/** A label on the left, a control on the right — the shape of every settings row here. */
export function Row({ label, htmlFor, hint, error, children }) {
    return (
        <div className="gb-row">
            <label htmlFor={htmlFor}>{label}</label>
            <div className="gb-row-control">
                {children}
                {error ? <p className="gb-error">{error}</p> : null}
                {!error && hint ? <p className="gb-hint">{hint}</p> : null}
            </div>
        </div>
    );
}

export function TextInput({ id, value, onChange, error, ...rest }) {
    return (
        <input
            id={id}
            className="gb-input"
            value={value ?? ''}
            aria-invalid={error ? 'true' : undefined}
            onChange={(event) => onChange(event.target.value)}
            {...rest}
        />
    );
}

export function NumberInput({ id, value, onChange, suffix, error, ...rest }) {
    const input = (
        <input
            id={id}
            type="number"
            className="gb-input"
            value={value ?? ''}
            aria-invalid={error ? 'true' : undefined}
            onChange={(event) => onChange(event.target.value)}
            {...rest}
        />
    );

    if (!suffix) {
        return input;
    }

    return (
        <span className="gb-input-group">
            {input}
            <span className="gb-input-suffix">{suffix}</span>
        </span>
    );
}

export function Select({ id, value, onChange, options = [], error, ...rest }) {
    return (
        <select
            id={id}
            className="gb-select"
            value={value ?? ''}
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
            className="gb-toggle"
            role="switch"
            aria-checked={checked ? 'true' : 'false'}
            aria-label={label}
            disabled={disabled}
            onClick={() => onChange(!checked)}
        />
    );
}

/** Label plus toggle on one line, for the preference lists. */
export function ToggleRow({ id, label, hint, checked, onChange, disabled }) {
    return (
        <div className="gb-row is-toggle">
            <label htmlFor={id}>
                {label}
                {hint ? <span className="gb-hint">{hint}</span> : null}
            </label>
            <Toggle checked={checked} onChange={onChange} label={label} disabled={disabled} />
        </div>
    );
}
