import React from 'react';
import { ChevronDown } from 'lucide-react';

/**
 * Shared form primitives for the create-class page. Every input reports
 * changes through onChange(name, value) so the app keeps one form object.
 */

export function FieldError({ error }) {
    if (!error) {
        return null;
    }

    return <p className="cc-field-error" role="alert">{error}</p>;
}

export function Field({ name, label, required = false, optionalTag = false, error, help, children }) {
    return (
        <div className="cc-field">
            <label className="cc-label" htmlFor={`cc-${name}`}>
                {label}
                {required && <span className="cc-required" aria-hidden="true"> *</span>}
                {optionalTag && <span> (optional)</span>}
            </label>
            {children}
            {help && <p className="cc-help">{help}</p>}
            <FieldError error={error} />
        </div>
    );
}

export function IconInput({
    name, icon: Icon, value, onChange, error,
    type = 'text', placeholder = '', min = null, max = null,
}) {
    return (
        <div className="cc-control">
            {Icon && (
                <span className="cc-control-icon" aria-hidden="true">
                    <Icon size={15} />
                </span>
            )}
            <input
                id={`cc-${name}`}
                className={`cc-input${error ? ' has-error' : ''}`}
                type={type}
                value={value}
                placeholder={placeholder}
                min={min ?? undefined}
                max={max ?? undefined}
                onChange={(event) => onChange(name, event.target.value)}
            />
        </div>
    );
}

export function IconSelect({ name, icon: Icon, value, onChange, error, children }) {
    return (
        <div className="cc-control">
            {Icon && (
                <span className="cc-control-icon" aria-hidden="true">
                    <Icon size={15} />
                </span>
            )}
            <select
                id={`cc-${name}`}
                className={`cc-input cc-select${error ? ' has-error' : ''}${value === '' ? ' is-placeholder' : ''}`}
                value={value}
                onChange={(event) => onChange(name, event.target.value)}
            >
                {children}
            </select>
            <span className="cc-select-chevron" aria-hidden="true">
                <ChevronDown size={15} />
            </span>
        </div>
    );
}

export function ToggleTile({ name, icon: Icon, label, sub, checked, onChange }) {
    return (
        <div className="cc-toggle">
            <span className="cc-toggle-icon" aria-hidden="true">
                {Icon && <Icon size={15} />}
            </span>
            <div className="cc-toggle-copy">
                <p className="cc-toggle-label" id={`cc-${name}-label`}>{label}</p>
                <p className="cc-toggle-sub">{sub}</p>
            </div>
            <button
                type="button"
                role="switch"
                aria-checked={checked}
                aria-labelledby={`cc-${name}-label`}
                className={`cc-switch${checked ? ' is-on' : ''}`}
                onClick={() => onChange(name, !checked)}
            >
                <span className="cc-switch-knob" aria-hidden="true" />
            </button>
        </div>
    );
}
