import React from 'react';

export function Panel({ title, action, children, className = '', id }) {
    return (
        <section className={`ad-panel ${className}`} id={id}>
            {(title || action) && (
                <div className="ad-panel-head">
                    {title ? <h2>{title}</h2> : <span />}
                    {action}
                </div>
            )}
            <div className="ad-panel-body">
                {children}
            </div>
        </section>
    );
}

export function Skeleton({ rows = 3 }) {
    return (
        <div className="ad-skeleton-stack" aria-hidden="true">
            {Array.from({ length: rows }).map((_, index) => (
                <span className="ad-skeleton" key={index} />
            ))}
        </div>
    );
}

export function EmptyState({ children, icon: Icon, title, body, action }) {
    if (title || body || Icon || action) {
        return (
            <div className="ad-empty is-rich">
                {Icon && (
                    <span className="ad-empty-icon">
                        <Icon size={22} aria-hidden="true" />
                    </span>
                )}
                {title && <strong>{title}</strong>}
                {body && <p>{body}</p>}
                {children}
                {action}
            </div>
        );
    }

    return <div className="ad-empty">{children}</div>;
}

export function EmptyPanelState(props) {
    return <EmptyState {...props} />;
}

export function EmptyChartState({ icon: Icon, title, body, action }) {
    return (
        <div className="ad-growth-empty">
            <div className="ad-growth-empty-grid" aria-hidden="true" />
            <div className="ad-growth-empty-content">
                {Icon && <span className="ad-empty-icon"><Icon size={22} aria-hidden="true" /></span>}
                <strong>{title}</strong>
                <p>{body}</p>
                {action}
            </div>
        </div>
    );
}

export function NeutralMetricBadge({ children }) {
    return <span className="ad-trend is-neutral">{children}</span>;
}

export function LowDataInsight({ children, className = '' }) {
    return <p className={`ad-low-data-insight ${className}`}>{children}</p>;
}

export function StatusPill({ children, tone = 'neutral', className = '' }) {
    return <span className={`ad-status-pill tone-${tone} ${className}`}>{children}</span>;
}

export function WidgetError({ onRetry, children = 'This widget could not load.' }) {
    return (
        <div className="ad-widget-error" role="alert">
            <span>{children}</span>
            {onRetry && (
                <button type="button" onClick={onRetry}>
                    Retry
                </button>
            )}
        </div>
    );
}
