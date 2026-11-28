import React, { useState } from 'react';
import { LoaderCircle, UserRoundCheck, X } from 'lucide-react';

export default function AssignTicketModal({ open, assignees = [], selectedCount, onClose, onAssign }) {
    const [assigneeId, setAssigneeId] = useState('');
    const [saving, setSaving] = useState(false);

    if (!open) {
        return null;
    }

    return (
        <div className="asc-modal-backdrop" role="presentation">
            <form
                className="asc-modal is-compact"
                role="dialog"
                aria-modal="true"
                aria-label="Assign selected tickets"
                onSubmit={async (event) => {
                    event.preventDefault();
                    setSaving(true);
                    try {
                        await onAssign(assigneeId === 'unassigned' || assigneeId === '' ? null : assigneeId);
                        onClose();
                    } finally {
                        setSaving(false);
                    }
                }}
            >
                <div className="asc-modal-head">
                    <div>
                        <span>{selectedCount} selected</span>
                        <h2>Assign Tickets</h2>
                    </div>
                    <button type="button" className="asc-icon-only" onClick={onClose} aria-label="Close assign modal">
                        <X size={18} aria-hidden="true" />
                    </button>
                </div>
                <label className="asc-modal-field">
                    <span>Assignee</span>
                    <select value={assigneeId} onChange={(event) => setAssigneeId(event.target.value)}>
                        <option value="unassigned">Unassigned</option>
                        {assignees.filter((item) => item.value !== 'unassigned').map((assignee) => (
                            <option value={assignee.value} key={assignee.value}>{assignee.label}</option>
                        ))}
                    </select>
                </label>
                <div className="asc-modal-actions">
                    <button type="button" onClick={onClose}>Cancel</button>
                    <button type="submit" className="is-primary" disabled={saving}>
                        {saving ? <LoaderCircle size={15} aria-hidden="true" /> : <UserRoundCheck size={15} aria-hidden="true" />}
                        Apply assignment
                    </button>
                </div>
            </form>
        </div>
    );
}
