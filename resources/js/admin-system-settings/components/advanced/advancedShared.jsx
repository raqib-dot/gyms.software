import React from 'react';
import { Badge } from '../ui.jsx';
import { InfoHint } from '../security/securityPrimitives.jsx';

/**
 * Numbered settings card used across the Advanced tab grid.
 */
export function AdvCard({ icon: Icon, number, title, children, className = '', labelId }) {
    return (
        <section className={`sys-panel sys-adv-card ${className}`} aria-labelledby={labelId}>
            <header className="sys-adv-card-head">
                <span className="sys-adv-card-icon">
                    <Icon size={15} aria-hidden="true" />
                </span>
                <h2 id={labelId}>
                    {number ? `${number}. ` : ''}
                    {title}
                </h2>
            </header>
            {children}
        </section>
    );
}

/**
 * Labelled native select row, matching the ToggleRow/NumberRow layout.
 */
export function SelectRow({ id, label, value, options, disabled = false, onChange, hint = null }) {
    return (
        <div className="sys-sec-row is-input sys-adv-select-row">
            <label className="sys-sec-row-label" htmlFor={id}>
                {label}
                {hint ? <InfoHint text={hint} /> : null}
            </label>
            <div className="sys-sec-row-control">
                <select
                    id={id}
                    className="sys-mnt-select sys-adv-select"
                    value={value}
                    disabled={disabled}
                    onChange={(event) => onChange(event.target.value)}
                >
                    {options.map((option) => (
                        <option key={option.value} value={option.value}>{option.label}</option>
                    ))}
                </select>
            </div>
        </div>
    );
}

/**
 * Read-only value row with an explanatory tooltip and optional badge.
 */
export function ValueRow({ id, label, value, badge = null, badgeTone = 'neutral', hint = null }) {
    return (
        <div className="sys-sec-row sys-adv-value-row">
            <span className="sys-sec-row-label" id={`${id}-label`}>
                {label}
                {hint ? <InfoHint text={hint} /> : null}
            </span>
            <span className="sys-adv-value">
                {value}
                {badge ? <Badge tone={badgeTone}>{badge}</Badge> : null}
            </span>
        </div>
    );
}

export const STATUS_TONES = {
    pass: 'green',
    warn: 'amber',
    fail: 'red',
    running: 'green',
    delayed: 'amber',
    failed: 'red',
    not_configured: 'neutral',
};

export const capitalise = (value) => String(value || '').charAt(0).toUpperCase() + String(value || '').slice(1);

export const formatDateTime = (iso) => {
    if (!iso) {
        return '—';
    }

    const date = new Date(iso);
    if (Number.isNaN(date.getTime())) {
        return '—';
    }

    return date.toLocaleString(undefined, {
        year: 'numeric',
        month: 'short',
        day: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
    });
};

export const formatCount = (value) => (value === null || value === undefined ? '—' : Number(value).toLocaleString());
