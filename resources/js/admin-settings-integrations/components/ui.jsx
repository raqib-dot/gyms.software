import React, { useId, useState } from 'react';
import { Check, Copy, Info } from 'lucide-react';

// Classic form post so the existing Laravel endpoints keep working unchanged.
// Alternate-action buttons (test/provision/recheck) use the native formAction
// attribute, exactly like the old blade.
export function Form({ action, method = 'POST', csrf, className, style, children }) {
    const spoof = method !== 'POST' && method !== 'GET' ? method : null;

    return (
        <form method="POST" action={action} className={className} style={style}>
            <input type="hidden" name="_token" value={csrf} />
            {spoof ? <input type="hidden" name="_method" value={spoof} /> : null}
            {children}
        </form>
    );
}

const TONES = {
    green: 'pi-tone-green',
    amber: 'pi-tone-amber',
    blue: 'pi-tone-blue',
    violet: 'pi-tone-violet',
    rose: 'pi-tone-rose',
    neutral: 'pi-tone-neutral',
};

export function Pill({ tone = 'neutral', dot = false, children }) {
    return (
        <span className={`pi-pill ${TONES[tone] ?? TONES.neutral}`}>
            {dot ? <span className="pi-pill-dot" aria-hidden="true" /> : null}
            {children}
        </span>
    );
}

export function IconTile({ tone = 'blue', children }) {
    return <span className={`pi-icon-tile ${TONES[tone] ?? TONES.blue}`}>{children}</span>;
}

// Toggle switch posting `name=1` only when checked, matching the old blade
// checkboxes (no hidden 0 input — the controllers read absence as false).
export function Switch({ name, defaultChecked = false, label }) {
    return (
        <label className="pi-switch" aria-label={label}>
            <input type="checkbox" name={name} value="1" defaultChecked={defaultChecked} />
            <span className="pi-switch-track" aria-hidden="true" />
            <span className="pi-switch-thumb" aria-hidden="true" />
        </label>
    );
}

export function CopyButton({ value, title = 'Copy to clipboard' }) {
    const [copied, setCopied] = useState(false);

    const copy = () => {
        navigator.clipboard?.writeText(value ?? '').then(() => {
            setCopied(true);
            setTimeout(() => setCopied(false), 1500);
        });
    };

    return (
        <button type="button" className={`pi-copy-btn${copied ? ' is-copied' : ''}`} title={title} onClick={copy}>
            {copied ? <Check size={13} aria-hidden="true" /> : <Copy size={13} aria-hidden="true" />}
        </button>
    );
}

// `info` renders an info icon beside the label that expands a panel under the
// input. Expanded inline rather than floated because .pi-card clips overflow.
export function Field({ label, hint, error, full = false, info, children }) {
    const [infoOpen, setInfoOpen] = useState(false);
    const infoPanelId = useId();

    return (
        <div className={`pi-field${full ? ' pi-span-full' : ''}`}>
            <span className="pi-field-label">
                {label}
                {info ? (
                    <button
                        type="button"
                        className={`pi-info-btn${infoOpen ? ' is-open' : ''}`}
                        aria-expanded={infoOpen}
                        aria-controls={infoPanelId}
                        aria-label={infoOpen ? `Hide help for ${label}` : `Where to find ${label}`}
                        title={`Where to find ${label}`}
                        onClick={() => setInfoOpen((open) => !open)}
                    >
                        <Info size={13} aria-hidden="true" />
                    </button>
                ) : null}
            </span>
            {children}
            {info && infoOpen ? <div className="pi-info-panel" id={infoPanelId}>{info}</div> : null}
            {hint ? <p className="pi-field-help">{hint}</p> : null}
            {error ? <p className="pi-field-error">{error}</p> : null}
        </div>
    );
}

// Text/password/number input with optional "Clear stored X" checkbox for
// masked secrets, mirroring the old blade's field + clear pattern.
export function TextField({
    name,
    label,
    value,
    type = 'text',
    placeholder,
    hint,
    info,
    error,
    mono = false,
    full = false,
    clearName,
    clearLabel,
    maxLength,
    min,
    max,
}) {
    return (
        <Field label={label} hint={hint} info={info} error={error} full={full}>
            <input
                type={type}
                name={name}
                defaultValue={value}
                placeholder={placeholder}
                className={`form-input${mono ? ' pi-mono' : ''}`}
                autoComplete={type === 'password' ? 'off' : undefined}
                maxLength={maxLength}
                min={min}
                max={max}
            />
            {clearName ? (
                <label className="pi-clear-check">
                    <input type="checkbox" name={clearName} value="1" />
                    {clearLabel}
                </label>
            ) : null}
        </Field>
    );
}

export function TextAreaField({ name, label, value, rows = 4, hint, error, mono = true, full = false, clearName, clearLabel }) {
    return (
        <Field label={label} hint={hint} error={error} full={full}>
            <textarea
                name={name}
                defaultValue={value}
                rows={rows}
                className={`form-input${mono ? ' pi-mono' : ''}`}
                autoComplete="off"
            />
            {clearName ? (
                <label className="pi-clear-check">
                    <input type="checkbox" name={clearName} value="1" />
                    {clearLabel}
                </label>
            ) : null}
        </Field>
    );
}

// Card shell: the <form> wraps the whole card so the header toggle and footer
// buttons all post together, and formAction buttons can target alt routes.
export function SectionCard({ section, icon, csrf, headerRight, footer, children }) {
    return (
        <Form action={section.action} method="PUT" csrf={csrf} className="pi-card">
            <div className="pi-card-head">
                <div className="pi-card-id">
                    <span className="pi-card-logo">{icon}</span>
                    <div className="pi-card-title-wrap">
                        <div className="pi-card-title-row">
                            <h2>{section.title}</h2>
                        </div>
                        <p className="pi-card-sub">{section.subtitle}</p>
                    </div>
                </div>
                <div className="pi-card-side">{headerRight}</div>
            </div>
            <div className="pi-card-body">{children}</div>
            <div className="pi-card-foot">{footer}</div>
        </Form>
    );
}
