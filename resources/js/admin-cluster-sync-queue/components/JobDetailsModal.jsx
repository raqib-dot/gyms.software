import React, { useEffect } from 'react';
import { formatDateTime } from '../../admin-server-nodes/formatters';
import { CopyButton, directionLabel, humanizeEvent } from './JobsTable';

function Field({ label, children }) {
    return (
        <div className="csq-modal-field">
            <p className="csq-modal-label">{label}</p>
            <div className="csq-modal-value">{children}</div>
        </div>
    );
}

export default function JobDetailsModal({ job, onClose, onRetry }) {
    useEffect(() => {
        const onKey = (event) => {
            if (event.key === 'Escape') {
                onClose();
            }
        };
        document.addEventListener('keydown', onKey);
        return () => document.removeEventListener('keydown', onKey);
    }, [onClose]);

    return (
        <div className="csq-modal-backdrop" onMouseDown={(event) => { if (event.target === event.currentTarget) onClose(); }}>
            <div className="csq-modal" role="dialog" aria-modal="true" aria-label={`Sync job ${job.id}`}>
                <header className="csq-modal-head">
                    <div>
                        <h2>#{job.id} · {humanizeEvent(job.eventType)}</h2>
                        <p className="csq-subtle">{directionLabel(job.direction)} · {job.method} {job.endpoint}</p>
                    </div>
                    <button type="button" className="csq-modal-close" onClick={onClose} aria-label="Close">✕</button>
                </header>

                <div className="csq-modal-grid">
                    <Field label="Status">
                        <span className={`csq-status is-${job.status}`}>
                            <span className="csq-status-dot" aria-hidden="true" />
                            {job.status}
                        </span>
                    </Field>
                    <Field label="Attempts">{job.attempts} / {job.maxAttempts}</Field>
                    <Field label="Last HTTP status">{job.lastHttpStatus ?? '—'}</Field>
                    <Field label="Target">
                        {job.nodeName ?? '—'}
                        {job.nodeUrl ? <span className="csq-subtle"> · {job.nodeUrl}</span> : null}
                    </Field>
                    <Field label="Created">{formatDateTime(job.createdAt)}</Field>
                    <Field label="Last attempt">{formatDateTime(job.lastAttemptAt)}</Field>
                    <Field label="Next attempt">{formatDateTime(job.nextAttemptAt)}</Field>
                    <Field label="Delivered">{formatDateTime(job.deliveredAt)}</Field>
                </div>

                <Field label="Idempotency key">
                    {job.idempotencyKey ? (
                        <span className="csq-key">
                            <span className="csq-mono">{job.idempotencyKey}</span>
                            <CopyButton value={job.idempotencyKey} label="Copy idempotency key" />
                        </span>
                    ) : '—'}
                </Field>

                {job.lastError ? (
                    <Field label="Last error">
                        <pre className="csq-modal-error">{job.lastError}</pre>
                    </Field>
                ) : null}

                <Field label="Payload">
                    <pre className="csq-modal-json">{job.payloadJson}</pre>
                </Field>

                <footer className="csq-modal-foot">
                    {job.canRetry ? (
                        <button type="button" className="csq-btn is-primary" onClick={() => { onRetry(job); onClose(); }}>
                            Retry now
                        </button>
                    ) : null}
                    <button type="button" className="csq-btn" onClick={onClose}>Close</button>
                </footer>
            </div>
        </div>
    );
}
