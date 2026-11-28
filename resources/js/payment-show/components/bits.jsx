import React, { useCallback, useRef, useState } from 'react';
import { Check, Copy } from 'lucide-react';

/** A card with the numbered badge header the whole page uses. */
export function SectionCard({ number, title, actions = null, children, bodyClass = '' }) {
    return (
        <section className="ps-card">
            <div className="ps-card-head">
                <span className="ps-card-num" aria-hidden="true">{number}</span>
                <h2>{title}</h2>
                {actions && <div style={{ marginLeft: 'auto' }}>{actions}</div>}
            </div>
            <div className={`ps-card-body ${bodyClass}`.trim()}>{children}</div>
        </section>
    );
}

export function Chip({ tone = 'muted', children }) {
    return <span className="ps-chip" data-tone={tone}>{children}</span>;
}

/** Copies the given text and flips to a tick for a moment. */
export function CopyButton({ text, label }) {
    const [copied, setCopied] = useState(false);
    const timer = useRef(null);

    const copy = useCallback(async () => {
        try {
            await navigator.clipboard.writeText(text);
        } catch {
            return;
        }

        setCopied(true);
        window.clearTimeout(timer.current);
        timer.current = window.setTimeout(() => setCopied(false), 1600);
    }, [text]);

    if (!text) {
        return null;
    }

    return (
        <button
            type="button"
            className={`ps-icon-button ${copied ? 'ps-copy-done' : ''}`.trim()}
            onClick={copy}
            title={copied ? 'Copied' : label}
        >
            {copied ? <Check size={13} aria-hidden="true" /> : <Copy size={13} aria-hidden="true" />}
            <span className="ps-sr-only">{label}</span>
        </button>
    );
}

export function Field({ label, children, muted = false }) {
    return (
        <div>
            <p className="ps-field-label">{label}</p>
            <p className="ps-field-value" data-muted={muted ? 'true' : undefined}>{children}</p>
        </div>
    );
}
