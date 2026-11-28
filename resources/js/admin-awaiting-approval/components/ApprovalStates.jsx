import React from 'react';
import { CheckCircle2, RefreshCw } from 'lucide-react';

export function ApprovalTableSkeleton() {
    return (
        <tbody>
            {Array.from({ length: 5 }).map((_, index) => (
                <tr key={`approval-skeleton-${index}`}>
                    <td><span className="aap-skeleton aap-skeleton-check" /></td>
                    <td><span className="aap-skeleton aap-skeleton-line is-wide" /></td>
                    <td><span className="aap-skeleton aap-skeleton-pill" /></td>
                    <td><span className="aap-skeleton aap-skeleton-line" /></td>
                    <td><span className="aap-skeleton aap-skeleton-line" /></td>
                    <td><span className="aap-skeleton aap-skeleton-pill" /></td>
                    <td><span className="aap-skeleton aap-skeleton-line" /></td>
                    <td><span className="aap-skeleton aap-skeleton-button" /></td>
                </tr>
            ))}
        </tbody>
    );
}

export function ApprovalEmptyState({ filtered = false }) {
    return (
        <div className="aap-empty-state">
            <CheckCircle2 size={42} aria-hidden="true" />
            <strong>{filtered ? 'No matching approvals' : 'No approvals waiting'}</strong>
            <span>
                {filtered
                    ? 'Try clearing your filters or searching a different gym/user.'
                    : 'New signup approvals will appear here when gym users need review.'}
            </span>
        </div>
    );
}

export function ApprovalErrorState({ error, onRetry }) {
    return (
        <section className="aap-error-panel" role="alert">
            <div>
                <strong>Unable to load approvals</strong>
                <p>{error?.message || 'Something went wrong while loading the approval queue.'}</p>
            </div>
            <button type="button" onClick={onRetry}>
                <RefreshCw size={16} aria-hidden="true" />
                Retry
            </button>
        </section>
    );
}
