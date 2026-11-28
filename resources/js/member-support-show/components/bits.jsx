import React from 'react';

export function Chip({ tone = 'muted', children }) {
    return <span className="sts-chip" data-tone={tone}>{children}</span>;
}

export function Avatar({ initials, size = 'md' }) {
    return <span className="sts-avatar" data-size={size}>{initials}</span>;
}

/** A titled card. Pass flush to drop the body padding. */
export function Card({ title, count = null, actions = null, children, flush = false }) {
    return (
        <section className="sts-card">
            {title && (
                <div className="sts-card-head">
                    <h2>{title}</h2>
                    {count !== null && <span className="sts-card-count">{count}</span>}
                    {actions}
                </div>
            )}
            {flush ? children : <div className="sts-card-body">{children}</div>}
        </section>
    );
}
