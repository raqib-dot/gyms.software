import React, { useEffect } from 'react';
import { X } from 'lucide-react';

export default function ConfirmDialog({ title, message, confirmLabel, danger = false, busy, onClose, onConfirm }) {
    useEffect(() => {
        const handleKeyDown = (event) => {
            if (event.key === 'Escape') {
                onClose();
            }
        };

        document.addEventListener('keydown', handleKeyDown);
        return () => document.removeEventListener('keydown', handleKeyDown);
    }, [onClose]);

    return (
        <div className="gcs-overlay" role="presentation" onMouseDown={(event) => {
            if (event.target === event.currentTarget) onClose();
        }}>
            <div className="gcs-dialog" role="dialog" aria-modal="true" aria-label={title}>
                <div className="gcs-dialog-head">
                    <h2>{title}</h2>
                    <button type="button" className="gcm-kebab" aria-label="Close" onClick={onClose}>
                        <X size={16} aria-hidden="true" />
                    </button>
                </div>

                <p className="gcs-dialog-message">{message}</p>

                <div className="gcs-dialog-actions">
                    <button type="button" className="gcm-button" onClick={onClose}>Keep as is</button>
                    <button
                        type="button"
                        className={`gcm-button ${danger ? 'gcs-button-danger' : 'gcm-button-dark'}`}
                        disabled={busy}
                        onClick={onConfirm}
                    >
                        {busy ? 'Working…' : confirmLabel}
                    </button>
                </div>
            </div>
        </div>
    );
}
