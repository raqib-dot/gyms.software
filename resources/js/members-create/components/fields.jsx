import React from 'react';

/**
 * Shared form primitives for the add-member page. Every input reports changes
 * through onChange(name, value) so the app can keep one form object.
 */

export function SectionCard({ id, icon: Icon, title, sub, children, innerRef }) {
    return (
        <section id={id} ref={innerRef} className="mc-card">
            <header className="mc-card-head">
                <span className="mc-card-icon" aria-hidden="true">
                    {Icon && <Icon size={16} />}
                </span>
                <div>
                    <h2 className="mc-card-title">{title}</h2>
                    {sub && <p className="mc-card-sub">{sub}</p>}
                </div>
            </header>
            <div className="mc-card-body">{children}</div>
        </section>
    );
}

export function FieldError({ error }) {
    if (!error) {
        return null;
    }

    return <p className="mc-field-error" role="alert">{error}</p>;
}

export function TextField({
    name, label, value, onChange, error,
    type = 'text', required = false, optionalTag = null, placeholder = '', max = null, autoComplete = 'off',
}) {
    return (
        <div className="mc-field">
            <label className="mc-label" htmlFor={`mc-${name}`}>
                {label}
                {required && <span className="mc-required" aria-hidden="true"> *</span>}
                {optionalTag && <span className="mc-optional"> ({optionalTag})</span>}
            </label>
            <input
                id={`mc-${name}`}
                className={`mc-input${error ? ' has-error' : ''}`}
                type={type}
                value={value}
                placeholder={placeholder}
                required={required}
                max={max ?? undefined}
                autoComplete={autoComplete}
                onChange={(event) => onChange(name, event.target.value)}
            />
            <FieldError error={error} />
        </div>
    );
}

export function SelectField({ name, label, value, onChange, error, children }) {
    return (
        <div className="mc-field">
            <label className="mc-label" htmlFor={`mc-${name}`}>{label}</label>
            <select
                id={`mc-${name}`}
                className={`mc-input mc-select${error ? ' has-error' : ''}${value === '' ? ' is-placeholder' : ''}`}
                value={value}
                onChange={(event) => onChange(name, event.target.value)}
            >
                {children}
            </select>
            <FieldError error={error} />
        </div>
    );
}

export function TextareaField({ name, label, value, onChange, error, rows = 2, placeholder = '' }) {
    return (
        <div className="mc-field">
            {label && <label className="mc-label" htmlFor={`mc-${name}`}>{label}</label>}
            <textarea
                id={`mc-${name}`}
                className={`mc-input mc-textarea${error ? ' has-error' : ''}`}
                rows={rows}
                value={value}
                placeholder={placeholder}
                onChange={(event) => onChange(name, event.target.value)}
            />
            <FieldError error={error} />
        </div>
    );
}

export function CheckRow({ name, label, sub, checked, onChange, required = false, error }) {
    return (
        <div className="mc-check-row">
            <input
                id={`mc-${name}`}
                type="checkbox"
                className="mc-checkbox"
                checked={checked}
                onChange={(event) => onChange(name, event.target.checked)}
            />
            <div>
                <label className="mc-check-label" htmlFor={`mc-${name}`}>
                    {label}
                    {required && <span className="mc-required" aria-hidden="true"> *</span>}
                </label>
                {sub && <p className="mc-check-sub">{sub}</p>}
                <FieldError error={error} />
            </div>
        </div>
    );
}

export function ToggleTile({ name, label, sub, checked, onChange }) {
    return (
        <div className="mc-toggle-tile">
            <div className="mc-toggle-copy">
                <p className="mc-toggle-label" id={`mc-${name}-label`}>{label}</p>
                <p className="mc-toggle-sub">{sub}</p>
            </div>
            <button
                type="button"
                role="switch"
                aria-checked={checked}
                aria-labelledby={`mc-${name}-label`}
                className={`mc-switch${checked ? ' is-on' : ''}`}
                onClick={() => onChange(name, !checked)}
            >
                <span className="mc-switch-knob" aria-hidden="true" />
            </button>
        </div>
    );
}
