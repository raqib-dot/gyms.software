import React from 'react';
import { AlertTriangle, X } from 'lucide-react';

const copy = {
    soft_delete: {
        title: 'Soft delete this user?',
        body: 'Their memberships end, their Direct Debit or card payments stop and their upcoming class bookings are cancelled. The account can be restored later, but its memberships cannot.',
        confirm: 'Soft Delete',
        danger: true,
    },
    suspend: {
        title: 'Suspend this user?',
        body: 'The account will be marked inactive until it is activated again.',
        confirm: 'Suspend',
        danger: true,
    },
    activate: {
        title: 'Activate this user?',
        body: 'The account will regain active access where their role permits it.',
        confirm: 'Activate',
    },
    restore: {
        title: 'Restore this user?',
        body: 'The account comes back to the users directory. Memberships and payments stopped when it was deleted stay stopped.',
        confirm: 'Restore',
    },
};

export default function ConfirmUserActionModal({ action, loading = false, onClose, onConfirm }) {
    if (!action) {
        return null;
    }

    const content = copy[action.type] || copy.soft_delete;
    const userName = action.user?.name || action.user?.email || 'this user';

    return (
        <div className="aus-modal-backdrop">
            <section className="aus-confirm-modal" role="dialog" aria-modal="true" aria-labelledby="aus-confirm-title">
                <header>
                    <span className={content.danger ? 'is-danger' : ''}>
                        <AlertTriangle size={18} aria-hidden="true" />
                    </span>
                    <button type="button" className="aus-icon-button" aria-label="Close confirmation" onClick={onClose}>
                        <X size={16} aria-hidden="true" />
                    </button>
                </header>
                <h2 id="aus-confirm-title">{content.title}</h2>
                <p>{content.body}</p>
                <strong>{userName}</strong>
                <footer>
                    <button type="button" className="aus-button" onClick={onClose}>Cancel</button>
                    <button type="button" className={`aus-button ${content.danger ? 'aus-button-danger' : 'aus-button-primary'}`} disabled={loading} onClick={onConfirm}>
                        {loading ? 'Working...' : content.confirm}
                    </button>
                </footer>
            </section>
        </div>
    );
}
