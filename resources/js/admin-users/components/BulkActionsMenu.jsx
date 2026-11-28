import React, { useState } from 'react';
import { Download, RotateCcw, ShieldCheck, ShieldOff, Trash2, UserCog, X } from 'lucide-react';

const roles = [
    { value: 'gym_owner', label: 'Gym Owner' },
    { value: 'gym_admin', label: 'Manager' },
    { value: 'gym_front_desk', label: 'Front Desk' },
    { value: 'gym_trainer', label: 'Coach' },
    { value: 'member', label: 'Member' },
];

export default function BulkActionsMenu({ open, selectedCount, loading = false, onClose, onAction, onExportSelected }) {
    const [role, setRole] = useState('gym_trainer');

    if (!open) {
        return null;
    }

    return (
        <div className="aus-modal-backdrop aus-bulk-backdrop" role="presentation">
            <section className="aus-bulk-menu aus-panel" role="dialog" aria-modal="true" aria-labelledby="aus-bulk-title">
                <header>
                    <div>
                        <h2 id="aus-bulk-title">Bulk Actions</h2>
                        <p>{selectedCount} selected</p>
                    </div>
                    <button type="button" className="aus-icon-button" aria-label="Close bulk actions" onClick={onClose}>
                        <X size={16} aria-hidden="true" />
                    </button>
                </header>
                <div className="aus-bulk-actions">
                    <button type="button" disabled={loading} onClick={() => onAction('activate')}>
                        <ShieldCheck size={15} aria-hidden="true" />
                        <span>Activate selected</span>
                    </button>
                    <button type="button" disabled={loading} onClick={() => onAction('suspend')}>
                        <ShieldOff size={15} aria-hidden="true" />
                        <span>Suspend selected</span>
                    </button>
                    <button type="button" disabled={loading} onClick={() => onAction('restore')}>
                        <RotateCcw size={15} aria-hidden="true" />
                        <span>Restore selected</span>
                    </button>
                    <button type="button" className="is-danger" disabled={loading} onClick={() => onAction('soft_delete')}>
                        <Trash2 size={15} aria-hidden="true" />
                        <span>Soft delete selected</span>
                    </button>
                    <button type="button" disabled={loading} onClick={onExportSelected}>
                        <Download size={15} aria-hidden="true" />
                        <span>Export selected</span>
                    </button>
                </div>
                <div className="aus-bulk-role">
                    <label>
                        <span>Change role</span>
                        <select value={role} onChange={(event) => setRole(event.target.value)}>
                            {roles.map((option) => <option value={option.value} key={option.value}>{option.label}</option>)}
                        </select>
                    </label>
                    <button type="button" className="aus-button" disabled={loading} onClick={() => onAction('change_role', { role })}>
                        <UserCog size={15} aria-hidden="true" />
                        <span>Apply Role</span>
                    </button>
                </div>
            </section>
        </div>
    );
}
