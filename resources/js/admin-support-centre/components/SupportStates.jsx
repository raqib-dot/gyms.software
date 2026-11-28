import React from 'react';
import { AlertCircle, Inbox, LoaderCircle, RefreshCw } from 'lucide-react';

export function EmptyTicketsState({ onReset }) {
    return (
        <div className="asc-empty-state">
            <Inbox size={34} aria-hidden="true" />
            <strong>No tickets found</strong>
            <span>No support tickets match the current filters.</span>
            {onReset && (
                <button type="button" className="asc-ghost-button" onClick={onReset}>
                    Clear filters
                </button>
            )}
        </div>
    );
}

export function SupportSkeletonState() {
    return (
        <div className="asc-skeleton-state" aria-label="Loading support centre">
            {Array.from({ length: 6 }, (_, index) => (
                <div className="asc-skeleton-card" key={index} />
            ))}
            <div className="asc-skeleton-table" />
        </div>
    );
}

export function SupportErrorState({ error, onRetry }) {
    return (
        <div className="asc-error-state" role="alert">
            <AlertCircle size={22} aria-hidden="true" />
            <div>
                <strong>Support centre could not be loaded.</strong>
                <span>{error?.message ?? 'Please try again.'}</span>
            </div>
            <button type="button" onClick={onRetry}>
                <RefreshCw size={15} aria-hidden="true" />
                Retry
            </button>
        </div>
    );
}

export function InlineLoading({ label = 'Loading...' }) {
    return (
        <span className="asc-inline-loading">
            <LoaderCircle size={15} aria-hidden="true" />
            {label}
        </span>
    );
}
