import React, { useState } from 'react';
import { PauseCircle, X } from 'lucide-react';

/**
 * Tomorrow's date on the desk's own calendar, as YYYY-MM-DD. toISOString()
 * gave the UTC date, which is a day ahead in the evening west of UTC (so
 * tomorrow was refused) and still today just after midnight in a UK summer
 * (so the server turned the date down).
 */
const tomorrow = () => {
    const date = new Date();
    date.setDate(date.getDate() + 1);
    const pad = (value) => String(value).padStart(2, '0');

    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;
};

export default function SuspendModal({ onClose, onConfirm }) {
    const [resumeDate, setResumeDate] = useState('');
    const [reason, setReason] = useState('');
    const [error, setError] = useState(null);

    const confirm = () => {
        if (!resumeDate || resumeDate < tomorrow()) {
            setError('Pick a resume date after today.');

            return;
        }
        onConfirm({ resumeDate, reason: reason.trim() });
    };

    return (
        <div className="mc-overlay" role="dialog" aria-modal="true" aria-label="Suspend membership">
            <div className="me-modal">
                <div className="me-modal-head">
                    <h2>Suspend Membership</h2>
                    <button type="button" className="me-modal-close" onClick={onClose} aria-label="Close">
                        <X size={16} />
                    </button>
                </div>
                <p className="mc-card-sub">Pauses the active membership until the resume date. Billing and access stop while paused.</p>
                <div className="mc-field">
                    <label className="mc-label" htmlFor="me-suspend-date">Resume Date <span className="mc-required">*</span></label>
                    <input
                        id="me-suspend-date"
                        className="mc-input"
                        type="date"
                        min={tomorrow()}
                        value={resumeDate}
                        onChange={(event) => { setResumeDate(event.target.value); setError(null); }}
                    />
                </div>
                <div className="mc-field">
                    <label className="mc-label" htmlFor="me-suspend-reason">Reason <span className="mc-optional">(optional)</span></label>
                    <textarea
                        id="me-suspend-reason"
                        className="mc-input mc-textarea"
                        rows={3}
                        maxLength={500}
                        value={reason}
                        onChange={(event) => setReason(event.target.value)}
                    />
                </div>
                {error && <p className="mc-field-error" role="alert">{error}</p>}
                <div className="me-modal-actions">
                    <button type="button" className="mc-btn mc-btn-ghost" onClick={onClose}>Cancel</button>
                    <button type="button" className="mc-btn me-btn-danger" onClick={confirm}>
                        <PauseCircle size={14} aria-hidden="true" /> Suspend Membership
                    </button>
                </div>
            </div>
        </div>
    );
}
