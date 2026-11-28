import React, { useState } from 'react';
import { Check, Copy, Eye, EyeOff, Loader2 } from 'lucide-react';

export const showToast = (message, tone = 'success') => {
    const container = document.getElementById('toast-container') || document.body;
    const toast = document.createElement('div');
    toast.className = `ga-toast is-${tone}`;
    toast.setAttribute('role', tone === 'error' ? 'alert' : 'status');
    toast.textContent = message;
    container.appendChild(toast);
    window.setTimeout(() => toast.remove(), 4600);
};

export function Spinner({ size = 15 }) {
    return <Loader2 size={size} className="ga-spinner" aria-hidden="true" />;
}

export function Card({ title, description, action, children, className = '', id }) {
    const headingId = id ? `${id}-heading` : undefined;

    return (
        <section className={`ga-card ${className}`.trim()} id={id} aria-labelledby={headingId}>
            {title ? (
                <header className="ga-card-head">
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

export function Field({ label, htmlFor, hint, error, className = '', children }) {
    return (
        <div className={`ga-field ${className}`.trim()}>
            {label ? <label htmlFor={htmlFor}>{label}</label> : null}
            {children}
            {error ? <p className="ga-error">{error}</p> : null}
            {!error && hint ? <p className="ga-hint">{hint}</p> : null}
        </div>
    );
}

export function TextInput({ id, value, onChange, error, ...rest }) {
    return (
        <input
            id={id}
            className="ga-input"
            value={value ?? ''}
            aria-invalid={error ? 'true' : undefined}
            onChange={(event) => onChange(event.target.value)}
            {...rest}
        />
    );
}

export function NumberInput({ id, value, onChange, error, ...rest }) {
    return (
        <input
            id={id}
            type="number"
            className="ga-input"
            value={value ?? ''}
            aria-invalid={error ? 'true' : undefined}
            onChange={(event) => onChange(event.target.value === '' ? '' : Number(event.target.value))}
            {...rest}
        />
    );
}

export function Select({ id, value, onChange, options = [], error, ...rest }) {
    return (
        <select
            id={id}
            className="ga-select"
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

/**
 * A read-only value with a reveal control, for keys and secrets an owner
 * sometimes needs to copy but should not leave on screen.
 */
export function SecretValue({ id, value, emptyLabel = 'Not set' }) {
    const [shown, setShown] = useState(false);
    const hasValue = Boolean(value);

    return (
        <div className="ga-secret">
            <input
                id={id}
                className="ga-input"
                type={shown ? 'text' : 'password'}
                value={hasValue ? value : emptyLabel}
                readOnly
                disabled={!hasValue}
            />
            {hasValue ? (
                <button
                    type="button"
                    className="ga-secret-toggle"
                    onClick={() => setShown((previous) => !previous)}
                    aria-label={shown ? 'Hide value' : 'Show value'}
                >
                    {shown ? <EyeOff size={15} aria-hidden="true" /> : <Eye size={15} aria-hidden="true" />}
                </button>
            ) : null}
        </div>
    );
}

/** A labelled value with a copy button, used for tunnel details and commands. */
export function CopyTile({ label, value, secret = false }) {
    const [copied, setCopied] = useState(false);
    const [shown, setShown] = useState(!secret);

    const copy = async () => {
        try {
            await navigator.clipboard.writeText(value);
            setCopied(true);
            window.setTimeout(() => setCopied(false), 1800);
        } catch {
            // Clipboard can be unavailable (permissions, http) — the value is
            // still selectable by hand.
        }
    };

    return (
        <div className="ga-copytile">
            <div className="ga-copytile-body">
                <p className="ga-copytile-label">{label}</p>
                <p className="ga-copytile-value">{shown ? value : '•'.repeat(Math.min(24, Math.max(8, value.length)))}</p>
            </div>
            {secret ? (
                <button
                    type="button"
                    className="ga-secret-toggle"
                    onClick={() => setShown((previous) => !previous)}
                    aria-label={shown ? `Hide ${label}` : `Show ${label}`}
                >
                    {shown ? <EyeOff size={14} aria-hidden="true" /> : <Eye size={14} aria-hidden="true" />}
                </button>
            ) : null}
            <button type="button" className="ga-secret-toggle" onClick={copy} aria-label={`Copy ${label}`}>
                {copied ? <Check size={14} aria-hidden="true" /> : <Copy size={14} aria-hidden="true" />}
            </button>
        </div>
    );
}

export function Toggle({ id, checked, onChange, label, disabled = false }) {
    return (
        <button
            type="button"
            id={id}
            className="ga-toggle"
            role="switch"
            aria-checked={checked ? 'true' : 'false'}
            aria-label={label}
            disabled={disabled}
            onClick={() => onChange(!checked)}
        />
    );
}

export function Badge({ tone = 'slate', children }) {
    return <span className={`ga-badge is-${tone}`}>{children}</span>;
}

/** The coloured dot and label used for every service and terminal status. */
export function Status({ tone = 'slate', label }) {
    return (
        <span className={`ga-status is-${tone}`}>
            <span className="ga-status-dot" aria-hidden="true" />
            {label}
        </span>
    );
}

/**
 * A twelve-hour activity line. Every point is a real count, so a flat line
 * means nothing happened rather than no data.
 */
export function Spark({ series = [], tone = 'blue', label }) {
    if (!series.length) {
        return null;
    }

    const width = 72;
    const height = 22;
    const peak = Math.max(...series, 1);
    const step = series.length > 1 ? width / (series.length - 1) : width;

    const points = series
        .map((value, index) => {
            const x = index * step;
            const y = height - 2 - (value / peak) * (height - 4);
            return `${x.toFixed(1)},${y.toFixed(1)}`;
        })
        .join(' ');

    return (
        <svg
            className={`ga-spark is-${tone}`}
            viewBox={`0 0 ${width} ${height}`}
            width={width}
            height={height}
            role="img"
            aria-label={label ? `${label}: ${series.join(', ')}` : undefined}
            preserveAspectRatio="none"
        >
            <polyline points={points} fill="none" strokeWidth="1.6" vectorEffect="non-scaling-stroke" />
        </svg>
    );
}
