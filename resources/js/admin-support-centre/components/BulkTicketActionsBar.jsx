import React from 'react';
import { CheckCircle2, UserRoundCheck, X } from 'lucide-react';

export default function BulkTicketActionsBar({ selectedCount, onMarkAnswered, onCloseTickets, onAssign, onClear }) {
    if (selectedCount === 0) {
        return null;
    }

    return (
        <div className="asc-bulk-bar" role="region" aria-label="Bulk ticket actions">
            <strong>{selectedCount} selected</strong>
            <button type="button" onClick={onMarkAnswered}>
                <CheckCircle2 size={15} aria-hidden="true" />
                Mark answered
            </button>
            <button type="button" onClick={onAssign}>
                <UserRoundCheck size={15} aria-hidden="true" />
                Assign
            </button>
            <button type="button" onClick={onCloseTickets}>Close tickets</button>
            <button type="button" className="is-quiet" onClick={onClear} aria-label="Clear selection">
                <X size={15} aria-hidden="true" />
            </button>
        </div>
    );
}
