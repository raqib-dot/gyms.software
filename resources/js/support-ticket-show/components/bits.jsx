import React from 'react';

export function Chip({ tone = 'muted', children }) {
    return <span className="sts-chip" data-tone={tone}>{children}</span>;
}

/** A titled sidebar/content card. Pass flush to drop the body padding. */
export function Card({ title, count = null, children, flush = false }) {
    return (
        <section className="sts-card">
            <div className="sts-card-head">
                <h2>{title}</h2>
                {count !== null && <span className="sts-card-count">{count}</span>}
            </div>
            {flush ? children : <div className="sts-card-body">{children}</div>}
        </section>
    );
}
