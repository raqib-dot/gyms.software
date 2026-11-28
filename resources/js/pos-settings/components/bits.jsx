import React from 'react';
import { AlertTriangle, Check, Loader2 } from 'lucide-react';

export function Card({ title, sub, actions, children, tone = '' }) {
    return (
        <section className={`ps-card${tone ? ` ps-card--${tone}` : ''}`}>
            {(title || actions) && (
                <header className="ps-card-head">
                    <div className="ps-card-copy">
                        {title && <h2 className="ps-card-title">{title}</h2>}
                        {sub && <p className="ps-card-sub">{sub}</p>}
                    </div>
                    {actions && <div className="ps-card-actions">{actions}</div>}
                </header>
            )}
            <div className="ps-card-body">{children}</div>
        </section>
    );
}

export function Field({ label, hint, error, htmlFor, children, wide = false }) {
    return (
        <div className={`ps-field${wide ? ' ps-field--wide' : ''}`}>
            {label && (
                <label className="ps-label" htmlFor={htmlFor}>
                    {label}
                </label>
            )}
            {children}
            {error ? <p className="ps-error">{error}</p> : hint ? <p className="ps-hint">{hint}</p> : null}
        </div>
    );
}

export function TextInput({ id, value, onChange, error, ...rest }) {
    return (
        <input
            id={id}
            className={`ps-input${error ? ' has-error' : ''}`}
            value={value ?? ''}
            onChange={(event) => onChange(event.target.value)}
            {...rest}
        />
    );
}

export function TextArea({ id, value, onChange, rows = 3, ...rest }) {
    return (
        <textarea
            id={id}
            className="ps-input ps-textarea"
            rows={rows}
            value={value ?? ''}
            onChange={(event) => onChange(event.target.value)}
            {...rest}
        />
    );
}

export function Select({ id, value, onChange, options, placeholder, error }) {
    return (
        <select
            id={id}
            className={`ps-input ps-select${error ? ' has-error' : ''}`}
            value={value ?? ''}
            onChange={(event) => onChange(event.target.value)}
        >
            {placeholder !== undefined && <option value="">{placeholder}</option>}
            {options.map((option) => (
                <option key={String(option.value)} value={String(option.value)}>
                    {option.label}
                </option>
            ))}
        </select>
    );
}

export function Toggle({ id, checked, onChange, label, sub }) {
    return (
        <div className="ps-toggle">
            <div className="ps-toggle-copy">
                <p className="ps-toggle-label" id={`${id}-label`}>{label}</p>
                {sub && <p className="ps-toggle-sub">{sub}</p>}
            </div>
            <button
                type="button"
                role="switch"
                aria-checked={checked}
                aria-labelledby={`${id}-label`}
                className={`ps-switch${checked ? ' is-on' : ''}`}
                onClick={() => onChange(!checked)}
            >
                <span className="ps-switch-knob" aria-hidden="true" />
            </button>
        </div>
    );
}

export function CheckRow({ id, checked, onChange, label, sub }) {
    return (
        <label className={`ps-check${checked ? ' is-on' : ''}`} htmlFor={id}>
            <input
                id={id}
                type="checkbox"
                checked={checked}
                onChange={(event) => onChange(event.target.checked)}
            />
            <span className="ps-check-box" aria-hidden="true">
                <Check size={13} />
            </span>
            <span className="ps-check-copy">
                <span className="ps-check-label">{label}</span>
                {sub && <span className="ps-check-sub">{sub}</span>}
            </span>
        </label>
    );
}

export function Button({ children, variant = 'plain', busy = false, icon: Icon, ...rest }) {
    return (
        <button type="button" className={`ps-btn ps-btn--${variant}`} disabled={busy || rest.disabled} {...rest}>
            {busy ? <Loader2 size={15} className="ps-spin" aria-hidden="true" /> : Icon ? <Icon size={15} aria-hidden="true" /> : null}
            <span>{children}</span>
        </button>
    );
}

export function Empty({ title, children }) {
    return (
        <div className="ps-empty">
            <strong>{title}</strong>
            {children && <p>{children}</p>}
        </div>
    );
}

export function Banner({ tone = 'warn', children }) {
    return (
        <div className={`ps-banner ps-banner--${tone}`} role={tone === 'error' ? 'alert' : undefined}>
            <AlertTriangle size={15} aria-hidden="true" />
            <span>{children}</span>
        </div>
    );
}

export function Pill({ tone = 'neutral', children }) {
    return <span className={`ps-pill ps-pill--${tone}`}>{children}</span>;
}
