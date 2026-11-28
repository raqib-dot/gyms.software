import React from 'react';
import { Trash2 } from 'lucide-react';

export default function DangerZone({ onDelete }) {
    const confirmDelete = () => {
        if (window.confirm('Delete this member? Their memberships are removed with them. Any Direct Debit or card payments they set up are cancelled. This cannot be undone.')) {
            onDelete();
        }
    };

    return (
        <section className="me-danger" aria-label="Danger zone">
            <div>
                <p className="me-danger-title">Danger Zone</p>
                <p className="me-danger-sub">Deleting a member will permanently remove their data and cancel any Direct Debit or card payments they set up. This cannot be undone.</p>
            </div>
            <button type="button" className="mc-btn me-btn-danger" onClick={confirmDelete}>
                <Trash2 size={14} aria-hidden="true" /> Delete Member
            </button>
        </section>
    );
}
