import React, { useEffect, useRef, useState } from 'react';
import { X } from 'lucide-react';
import { Spinner } from './ui.jsx';
import { fetchQueueStatus } from '../services/systemSettingsApi.js';

const FOCUSABLE = 'button, [href], input, select, textarea, [tabindex]:not([tabindex="-1"])';

const numberOrDash = (value) => (value === null || value === undefined ? '—' : String(value));

export default function QueueStatusModal({ open, url, links, onClose }) {
    const [loading, setLoading] = useState(false);
    const [status, setStatus] = useState(null);
    const [error, setError] = useState('');
    const dialogRef = useRef(null);
    const restoreFocusRef = useRef(null);

    useEffect(() => {
        if (!open) {
            return undefined;
        }

        const controller = new AbortController();
        setLoading(true);
        setError('');
        setStatus(null);

        fetchQueueStatus(url, controller.signal)
            .then((payload) => setStatus(payload))
            .catch((requestError) => {
                if (!controller.signal.aborted) {
                    setError(requestError?.message || 'Could not load queue status.');
                }
            })
            .finally(() => {
                if (!controller.signal.aborted) {
                    setLoading(false);
                }
            });

        return () => controller.abort();
    }, [open, url]);

    useEffect(() => {
        if (!open) {
            return undefined;
        }

        restoreFocusRef.current = document.activeElement;
        const dialog = dialogRef.current;
        dialog?.querySelector(FOCUSABLE)?.focus();

        const onKeyDown = (event) => {
            if (event.key === 'Escape') {
                event.preventDefault();
                onClose?.();
                return;
            }

            if (event.key !== 'Tab' || !dialog) {
                return;
            }

            const focusable = Array.from(dialog.querySelectorAll(FOCUSABLE))
                .filter((el) => !el.disabled && el.offsetParent !== null);
            if (focusable.length === 0) {
                return;
            }

            const first = focusable[0];
            const last = focusable[focusable.length - 1];

            if (event.shiftKey && document.activeElement === first) {
                event.preventDefault();
                last.focus();
            } else if (!event.shiftKey && document.activeElement === last) {
                event.preventDefault();
                first.focus();
            }
        };

        document.addEventListener('keydown', onKeyDown);

        return () => {
            document.removeEventListener('keydown', onKeyDown);
            if (restoreFocusRef.current instanceof HTMLElement) {
                restoreFocusRef.current.focus();
            }
        };
    }, [open, onClose]);

    if (!open) {
        return null;
    }

    return (
        <div className="sys-dialog-backdrop" role="presentation" onMouseDown={(event) => {
            if (event.target === event.currentTarget) {
                onClose?.();
            }
        }}>
            <section className="sys-dialog" role="dialog" aria-modal="true" aria-labelledby="sys-queue-dialog-title" ref={dialogRef}>
                <header>
                    <h2 id="sys-queue-dialog-title">Queue Status</h2>
                    <button type="button" aria-label="Close dialog" onClick={onClose}>
                        <X size={17} aria-hidden="true" />
                    </button>
                </header>
                <div className="sys-dialog-body" aria-live="polite">
                    {loading ? (
                        <p className="sys-dialog-loading"><Spinner size={15} /> Loading queue status…</p>
                    ) : null}
                    {error ? <p className="sys-error" role="alert">{error}</p> : null}
                    {status ? (
                        <dl className="sys-queue-stats">
                            <div>
                                <dt>Connection</dt>
                                <dd>{status.connection || '—'}</dd>
                            </div>
                            <div>
                                <dt>Driver</dt>
                                <dd>{status.driver || '—'}</dd>
                            </div>
                            <div>
                                <dt>Pending jobs</dt>
                                <dd>{status.pendingError ? 'Unavailable' : numberOrDash(status.pending)}</dd>
                            </div>
                            <div>
                                <dt>Failed jobs</dt>
                                <dd>{numberOrDash(status.failed)}</dd>
                            </div>
                        </dl>
                    ) : null}
                    {status?.pendingError ? (
                        <p className="sys-error" role="alert">{status.pendingError}</p>
                    ) : null}
                    <p className="sys-dialog-note">
                        Cluster sync jobs and the outbound email queue have their own pages:{' '}
                        <a href={links.syncQueue}>Sync Queue</a> · <a href={links.mailQueue}>Email Queue</a>
                    </p>
                </div>
                <footer>
                    <span />
                    <button type="button" className="sys-button" onClick={onClose}>Close</button>
                </footer>
            </section>
        </div>
    );
}
