import React, { useState } from 'react';
import { Check, Copy } from 'lucide-react';

// Classic form post so the Laravel controllers keep working unchanged.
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

const PILL_TONES = {
    green: 'si-tone-green',
    amber: 'si-tone-amber',
    blue: 'si-tone-blue',
    violet: 'si-tone-violet',
    rose: 'si-tone-rose',
    neutral: 'si-tone-neutral',
};

export function Pill({ tone = 'neutral', dot = false, children }) {
    return (
        <span className={`si-pill ${PILL_TONES[tone] ?? PILL_TONES.neutral}`}>
            {dot ? <span className="si-pill-dot" aria-hidden="true" /> : null}
            {children}
        </span>
    );
}

export function IconTile({ tone = 'blue', children }) {
    return <span className={`si-icon-tile ${PILL_TONES[tone] ?? PILL_TONES.blue}`}>{children}</span>;
}

export function Banner({ tone = 'neutral', title, message, actionUrl, actionLabel }) {
    return (
        <div className={`si-banner is-${tone}`}>
            {title ? <h4>{title}</h4> : null}
            {message ? <p>{message}</p> : null}
            {actionUrl && actionLabel ? (
                <div className="si-banner-action">
                    <a href={actionUrl} target="_blank" rel="noopener noreferrer" className="btn btn-primary">
                        {actionLabel}
                    </a>
                </div>
            ) : null}
        </div>
    );
}

// Toggle switch bound to a hidden 0 + checkbox 1 pair so classic form posts read it.
export function Switch({ name = 'enabled', defaultChecked = false, label }) {
    return (
        <label className="si-switch" aria-label={label}>
            <input type="hidden" name={name} value="0" />
            <input type="checkbox" name={name} value="1" defaultChecked={defaultChecked} />
            <span className="si-switch-track" aria-hidden="true" />
            <span className="si-switch-thumb" aria-hidden="true" />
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
        <button type="button" className={`si-copy-btn${copied ? ' is-copied' : ''}`} title={title} onClick={copy}>
            {copied ? <Check size={13} aria-hidden="true" /> : <Copy size={13} aria-hidden="true" />}
        </button>
    );
}

export function Field({ label, help, error, full = false, children }) {
    return (
        <div className={`si-field${full ? ' si-span-full' : ''}`}>
            <span className="si-field-label">{label}</span>
            {children}
            {help ? <p className="si-field-help">{help}</p> : null}
            {error ? <p className="si-field-error">{error}</p> : null}
        </div>
    );
}

export function KeyValueTile({ label, value, mono = true }) {
    return (
        <div className="si-kv">
            <p className="si-kv-label">{label}</p>
            <p className={`si-kv-value${mono ? ' si-mono' : ''}`}>{value}</p>
        </div>
    );
}
