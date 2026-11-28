import React from 'react';
import { ChevronDown, X } from 'lucide-react';

/**
 * Shared form primitives for the schedule form. Every input reports changes
 * through onChange(name, value) so the app keeps one form object.
 */

export function FieldError({ error }) {
    if (!error) {
        return null;
    }

    return <p className="scc-field-error" role="alert">{error}</p>;
}

export function Field({ name, label, optionalTag = false, error, help, children }) {
    return (
        <div className="scc-field">
            <label className="scc-label" htmlFor={`scc-${name}`}>
                {label}
                {optionalTag && <span> (optional)</span>}
            </label>
            {children}
            {help && <p className="scc-help">{help}</p>}
            <FieldError error={error} />
        </div>
    );
}

export function IconInput({
    name, icon: Icon, value, onChange, error,
    type = 'text', placeholder = '', min = null, max = null, disabled = false,
}) {
    return (
        <div className="scc-control">
            {Icon && (
                <span className="scc-control-icon" aria-hidden="true">
                    <Icon size={15} />
                </span>
            )}
            <input
                id={`scc-${name}`}
                className={`scc-input${error ? ' has-error' : ''}`}
                type={type}
                value={value}
                placeholder={placeholder}
                min={min ?? undefined}
                max={max ?? undefined}
                disabled={disabled}
                onChange={(event) => onChange(name, event.target.value)}
            />
        </div>
    );
}

export function IconSelect({
    name, icon: Icon, value, onChange, error, disabled = false, clearable = false, children,
}) {
    return (
        <div className="scc-control">
            {Icon && (
                <span className="scc-control-icon" aria-hidden="true">
                    <Icon size={15} />
                </span>
            )}
            <select
                id={`scc-${name}`}
                className={`scc-input scc-select${error ? ' has-error' : ''}${value === '' ? ' is-placeholder' : ''}`}
                value={value}
                disabled={disabled}
                onChange={(event) => onChange(name, event.target.value)}
            >
                {children}
            </select>
            {clearable && value !== '' && !disabled && (
                <button
                    type="button"
                    className="scc-clear-btn"
                    aria-label="Clear selection"
                    onClick={() => onChange(name, '')}
                >
                    <X size={13} aria-hidden="true" />
                </button>
            )}
            <span className="scc-select-chevron" aria-hidden="true">
                <ChevronDown size={15} />
            </span>
        </div>
    );
}

export function Switch({ name, checked, onChange, label }) {
    return (
        <button
            type="button"
            role="switch"
            aria-checked={checked}
            aria-label={label}
            className={`scc-switch${checked ? ' is-on' : ''}`}
            onClick={() => onChange(name, !checked)}
        >
            <span className="scc-switch-knob" aria-hidden="true" />
        </button>
    );
}
