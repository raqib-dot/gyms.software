import React, { useEffect, useRef } from 'react';
import { AlertTriangle } from 'lucide-react';

export default function ConfirmDialog({ title, message, confirmLabel = 'Confirm', tone = 'primary', onConfirm, onCancel }) {
    const confirmRef = useRef(null);

    useEffect(() => {
        confirmRef.current?.focus();
        const onKey = (event) => {
            if (event.key === 'Escape') {
                onCancel();
            }
        };
        document.addEventListener('keydown', onKey);
        return () => document.removeEventListener('keydown', onKey);
    }, [onCancel]);

    return (
        <div className="nld-modal-backdrop" role="presentation" onMouseDown={(event) => { if (event.target === event.currentTarget) onCancel(); }}>
            <div className="nld-modal" role="dialog" aria-modal="true" aria-labelledby="nld-confirm-title">
                <div className="nld-modal-head">
                    <span className={`nld-modal-icon is-${tone}`}><AlertTriangle size={18} aria-hidden="true" /></span>
                    <h3 id="nld-confirm-title">{title}</h3>
                </div>
                <p className="nld-modal-text">{message}</p>
                <div className="nld-modal-foot">
                    <button type="button" className="nld-btn nld-btn-outline nld-btn-sm" onClick={onCancel}>Cancel</button>
                    <button
                        ref={confirmRef}
                        type="button"
                        className={`nld-btn nld-btn-sm ${tone === 'danger' ? 'nld-btn-danger' : 'nld-btn-primary'}`}
                        onClick={onConfirm}
                    >
                        {confirmLabel}
                    </button>
                </div>
            </div>
        </div>
    );
}
