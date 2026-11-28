import React, { useEffect, useRef } from 'react';
import { Spinner } from './ui.jsx';

export default function ConfirmDialog({ title, body, confirmLabel, busy, onConfirm, onCancel }) {
    const confirmRef = useRef(null);

    useEffect(() => {
        confirmRef.current?.focus();

        const onKeyDown = (event) => {
            if (event.key === 'Escape') {
                onCancel();
            }
        };

        document.addEventListener('keydown', onKeyDown);
        return () => document.removeEventListener('keydown', onKeyDown);
    }, [onCancel]);

    return (
        <div className="gs-dialog-backdrop" onMouseDown={(event) => event.target === event.currentTarget && onCancel()}>
            <div className="gs-dialog" role="dialog" aria-modal="true" aria-labelledby="gs-dialog-title">
                <h2 id="gs-dialog-title">{title}</h2>
                <p>{body}</p>
                <div className="gs-dialog-actions">
                    <button type="button" className="gs-btn" onClick={onCancel} disabled={busy}>Cancel</button>
                    <button
                        ref={confirmRef}
                        type="button"
                        className="gs-btn gs-btn-danger"
                        onClick={onConfirm}
                        disabled={busy}
                    >
                        {busy ? <Spinner /> : null}
                        {confirmLabel}
                    </button>
                </div>
            </div>
        </div>
    );
}
