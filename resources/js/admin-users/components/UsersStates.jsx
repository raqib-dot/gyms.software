import React from 'react';
import { AlertCircle, UserPlus, Users } from 'lucide-react';

export function UsersTableSkeleton() {
    return (
        <>
            {Array.from({ length: 6 }).map((_, index) => (
                <tr className="aus-skeleton-row" key={index}>
                    <td><span className="aus-checkbox-placeholder" /></td>
                    <td><span className="aus-skeleton is-line" /></td>
                    <td><span className="aus-skeleton is-pill" /></td>
                    <td><span className="aus-skeleton is-line" /></td>
                    <td><span className="aus-skeleton is-pill" /></td>
                    <td><span className="aus-skeleton is-line" /></td>
                    <td><span className="aus-skeleton is-line" /></td>
                    <td><span className="aus-skeleton is-button" /></td>
                </tr>
            ))}
        </>
    );
}

export function EmptyUsersState({ filtered, onClearFilters, onCreate }) {
    return (
        <div className="aus-empty">
            <Users size={28} aria-hidden="true" />
            <strong>{filtered ? 'No users match your filters' : 'No users yet'}</strong>
            <span>{filtered ? 'Try changing the search term, role, gym, or status.' : 'Create your first control-plane user or gym owner.'}</span>
            <div className="aus-empty-actions">
                {filtered ? (
                    <button type="button" className="aus-button" onClick={onClearFilters}>Clear filters</button>
                ) : (
                    <button type="button" className="aus-button aus-button-primary" onClick={onCreate}>
                        <UserPlus size={16} aria-hidden="true" />
                        <span>Add New User</span>
                    </button>
                )}
            </div>
        </div>
    );
}

export function UsersErrorState({ error, onRetry }) {
    if (!error) {
        return null;
    }

    return (
        <section className="aus-error aus-panel" role="alert">
            <AlertCircle size={18} aria-hidden="true" />
            <div>
                <strong>Unable to load users</strong>
                <span>{error.message || 'The user directory could not be loaded.'}</span>
            </div>
            <button type="button" className="aus-button" onClick={onRetry}>Retry</button>
        </section>
    );
}
