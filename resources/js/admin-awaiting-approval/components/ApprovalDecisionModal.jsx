import React, { useEffect, useRef, useState } from 'react';
import { AlertTriangle, CheckCircle2, X } from 'lucide-react';

export default function ApprovalDecisionModal({ decision, loading = false, onClose, onConfirm }) {
    const [reason, setReason] = useState('');
    const [notes, setNotes] = useState('');
    const closeRef = useRef(null);

    useEffect(() => {
        setReason('');
        setNotes('');
        if (decision) {
            window.setTimeout(() => closeRef.current?.focus(), 0);
        }
    }, [decision]);

    if (!decision) {
        return null;
    }

    const isReject = decision.type === 'reject';
    const title = isReject ? 'Reject signup' : decision.mode === 'manual' ? 'Manual approve signup' : 'Approve signup';
    const Icon = isReject ? AlertTriangle : CheckCircle2;

    const submit = (event) => {
        event.preventDefault();
        onConfirm({ reason, notes });
    };

    return (
        <div className="aap-modal-backdrop" role="presentation">
            <form className="aap-modal" role="dialog" aria-modal="true" aria-labelledby="aap-decision-title" onSubmit={submit}>
                <header>
                    <span className={isReject ? 'is-danger' : 'is-success'}>
                        <Icon size={20} aria-hidden="true" />
                    </span>
                    <div>
                        <h2 id="aap-decision-title">{title}</h2>
                        <p>{decision.approval?.user?.name} · {decision.approval?.user?.email}</p>
                    </div>
                    <button type="button" ref={closeRef} aria-label="Close decision modal" onClick={onClose}>
                        <X size={18} aria-hidden="true" />
                    </button>
                </header>

                <p className="aap-modal-copy">
                    {isReject
                        ? 'Provide a rejection reason before removing this signup from the approval queue.'
                        : 'Confirm this approval decision. Counts and the queue will refresh after the action completes.'}
                </p>

                {isReject ? (
                    <label className="aap-field">
                        <span>Rejection reason</span>
                        <input value={reason} required maxLength={500} onChange={(event) => setReason(event.target.value)} />
                    </label>
                ) : null}

                <label className="aap-field">
                    <span>Admin notes</span>
                    <textarea value={notes} rows={4} onChange={(event) => setNotes(event.target.value)} />
                </label>

                <footer>
                    <button type="button" className="aap-modal-secondary" onClick={onClose} disabled={loading}>Cancel</button>
                    <button type="submit" className={isReject ? 'aap-modal-danger' : 'aap-modal-primary'} disabled={loading || (isReject && reason.trim() === '')}>
                        {loading ? 'Working...' : isReject ? 'Reject' : 'Approve'}
                    </button>
                </footer>
            </form>
        </div>
    );
}
