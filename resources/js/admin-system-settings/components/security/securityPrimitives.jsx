import React from 'react';
import { Info, Lock } from 'lucide-react';
import { Badge, FieldError, Switch, fieldErrors } from '../ui.jsx';

export function SecurityCard({ icon: Icon, title, action, children, className = '', labelId }) {
    return (
        <section className={`sys-panel sys-sec-card ${className}`} aria-labelledby={labelId}>
            <header className="sys-sec-card-head">
                <span className="sys-sec-card-icon">
                    <Icon size={15} aria-hidden="true" />
                </span>
                <h2 id={labelId}>{title}</h2>
                {action ? <span className="sys-sec-card-action">{action}</span> : null}
            </header>
            {children}
        </section>
    );
}

export function ToggleRow({ id, label, checked, disabled = false, onChange, hint = null }) {
    return (
        <div className="sys-sec-row">
            <span className="sys-sec-row-label" id={`${id}-label`}>
                {label}
                {hint ? <InfoHint text={hint} /> : null}
            </span>
            <Switch checked={checked} disabled={disabled} onChange={onChange} labelledBy={`${id}-label`} />
        </div>
    );
}

export function NumberRow({ id, label, value, min, max, errors = {}, name, onChange, hint = null }) {
    const hasError = name ? fieldErrors(errors, name).length > 0 : false;

    return (
        <div className={`sys-sec-row is-input ${hasError ? 'has-error' : ''}`}>
            <label className="sys-sec-row-label" htmlFor={id}>
                {label}
                {hint ? <InfoHint text={hint} /> : null}
            </label>
            <div className="sys-sec-row-control">
                <input
                    id={id}
                    type="number"
                    className="sys-sec-number"
                    value={value}
                    min={min}
                    max={max}
                    aria-invalid={hasError || undefined}
                    aria-describedby={hasError ? `${id}-error` : undefined}
                    onChange={(event) => onChange(event.target.value)}
                />
            </div>
            {hasError ? <FieldError errors={errors} name={name} id={`${id}-error`} /> : null}
        </div>
    );
}

export function TextRow({ id, label, type = 'text', value, placeholder = '', errors = {}, name, onChange, hint = null }) {
    const hasError = name ? fieldErrors(errors, name).length > 0 : false;

    return (
        <div className={`sys-sec-field ${hasError ? 'has-error' : ''}`}>
            <label className="sys-sec-row-label" htmlFor={id}>
                {label}
                {hint ? <InfoHint text={hint} /> : null}
            </label>
            <input
                id={id}
                type={type}
                className="sys-sec-input"
                value={value}
                placeholder={placeholder}
                autoComplete="off"
                aria-invalid={hasError || undefined}
                aria-describedby={hasError ? `${id}-error` : undefined}
                onChange={(event) => onChange(event.target.value)}
            />
            {hasError ? <FieldError errors={errors} name={name} id={`${id}-error`} /> : null}
        </div>
    );
}

/**
 * A control whose state is real but managed outside this page
 * (environment config or always-on architecture). Not toggleable.
 */
export function LockedRow({ id, label, state, stateLabel = null, reason }) {
    return (
        <div className="sys-sec-row is-locked">
            <span className="sys-sec-row-label" id={`${id}-label`}>
                {label}
                <InfoHint text={reason} />
            </span>
            <Badge tone={state ? 'green' : 'amber'} icon={Lock}>
                {stateLabel || (state ? 'On' : 'Off')}
            </Badge>
        </div>
    );
}

/**
 * A control from the reference design that the backend does not support.
 * Shown honestly as unavailable rather than as a fake toggle.
 */
export function UnavailableRow({ id, label, reason, value = null }) {
    return (
        <div className="sys-sec-row is-locked">
            <span className="sys-sec-row-label is-muted" id={`${id}-label`}>
                {label}
                <InfoHint text={reason} />
            </span>
            <Badge tone="neutral">{value || 'Not available'}</Badge>
        </div>
    );
}

export function InfoHint({ text }) {
    return (
        <span className="sys-sec-hint" tabIndex={0} title={text} aria-label={text}>
            <Info size={12.5} aria-hidden="true" />
        </span>
    );
}

export const relativeTime = (iso) => {
    if (!iso) {
        return '—';
    }

    const date = new Date(iso);
    if (Number.isNaN(date.getTime())) {
        return '—';
    }

    const seconds = Math.max(0, Math.floor((Date.now() - date.getTime()) / 1000));
    if (seconds < 60) {
        return 'just now';
    }

    const minutes = Math.floor(seconds / 60);
    if (minutes < 60) {
        return `${minutes} min ago`;
    }

    const hours = Math.floor(minutes / 60);
    if (hours < 24) {
        return `${hours} hour${hours === 1 ? '' : 's'} ago`;
    }

    const days = Math.floor(hours / 24);
    return `${days} day${days === 1 ? '' : 's'} ago`;
};
