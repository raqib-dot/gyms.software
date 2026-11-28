// @ts-check
import React from 'react';
import { useShallow } from 'zustand/react/shallow';
import { useStore } from '../hooks/useStore.js';

/**
 * Sync log: shows recent conflict acks from the offline outbox so an
 * operator can see *what* the server rejected (and how often). Doubles
 * as the dismissal action — once opened, the topbar's "X conflicts" chip
 * resets to zero. The list itself is a ring buffer in offline.conflicts
 * (capped at 20) so it can't grow unbounded.
 */
export default function SyncLogModal() {
    const open = useStore((s) => s.ui.openModals.includes('sync-log'));
    const close = useStore((s) => s.ui.closeSyncLog);
    const conflicts = useStore(useShallow((s) => s.offline.conflicts));
    const stuckEvents = useStore(useShallow((s) => s.offline.stuckEvents));
    const clear = useStore((s) => s.offline.clearConflicts);
    const refreshStuck = useStore((s) => s.offline.refreshStuckEvents);
    const discardStuck = useStore((s) => s.offline.discardStuckEvent);
    const pendingOutbox = useStore((s) => s.offline.pendingOutboxCount);
    const retryStuck = useStore((s) => s.offline.retryStuckEvents);
    const [retrying, setRetrying] = React.useState(false);

    React.useEffect(() => {
        if (open && refreshStuck) refreshStuck();
    }, [open, refreshStuck]);

    const retryAll = async () => {
        if (retrying || !retryStuck) return;
        setRetrying(true);
        try {
            await retryStuck();
        } finally {
            setRetrying(false);
        }
    };

    if (!open) return null;

    return (
        <div className="pos-react-modal" role="dialog" aria-modal="true" aria-label="Sync log">
            <div className="pos-react-modal__backdrop" onClick={close} />
            <div className="pos-react-modal__panel pos-react-modal__panel--narrow">
                <header className="pos-react-modal__header">
                    <h2>Sync log</h2>
                    <button type="button" onClick={close} aria-label="Close">✕</button>
                </header>

                <p className="pos-react-sync-log__lead">
                    {pendingOutbox > 0
                        ? `${pendingOutbox} event${pendingOutbox === 1 ? '' : 's'} still queued for sync.`
                        : 'No pending events. Sync is up to date.'}
                </p>

                {stuckEvents.length > 0 && (
                    <section className="pos-react-sync-log__section pos-react-sync-log__section--stuck">
                        <h3>Stuck events ({stuckEvents.length})</h3>
                        <p className="pos-react-sync-log__hint">
                            These events have failed to send 3 or more times. The till keeps trying.
                            Discard one only if you are sure it should not be saved: a discarded sale
                            is never recorded.
                        </p>
                        <p className="pos-react-sync-log__hint">
                            <button
                                type="button"
                                className="pos-react-btn"
                                onClick={retryAll}
                                disabled={retrying}
                            >
                                {retrying ? 'Sending…' : 'Send again'}
                            </button>
                        </p>
                        <ol className="pos-react-sync-log__list">
                            {stuckEvents.map((e) => (
                                <li key={e.event_id} className="pos-react-sync-log__row pos-react-sync-log__row--stuck">
                                    <span className="pos-react-sync-log__event">{e.event_type || 'event'}</span>
                                    <span className="pos-react-sync-log__summary">
                                        {e.last_error || 'Repeated sync failure'} · {e.attempts} attempts
                                    </span>
                                    <button
                                        type="button"
                                        className="pos-react-sync-log__discard"
                                        onClick={() => discardStuck(e.event_id)}
                                    >
                                        Discard
                                    </button>
                                </li>
                            ))}
                        </ol>
                    </section>
                )}

                <section className="pos-react-sync-log__section">
                    <h3>Recent conflicts</h3>
                    {conflicts.length === 0 ? (
                        <p className="pos-react-sync-log__empty">
                            No recent sync conflicts. Anything the server rejected appears here so you can
                            review what happened.
                        </p>
                    ) : (
                        <ol className="pos-react-sync-log__list">
                            {conflicts.map((c) => (
                                <li key={c.event_id} className="pos-react-sync-log__row">
                                    <span className="pos-react-sync-log__event">{c.event_type || 'event'}</span>
                                    <span className="pos-react-sync-log__summary">{c.summary}</span>
                                    <time className="pos-react-sync-log__time" dateTime={new Date(c.at).toISOString()}>
                                        {formatRelative(c.at)}
                                    </time>
                                </li>
                            ))}
                        </ol>
                    )}
                </section>

                <footer className="pos-react-sync-log__footer">
                    <button
                        type="button"
                        className="pos-react-modal__action pos-react-modal__action--secondary"
                        onClick={clear}
                        disabled={conflicts.length === 0}
                    >
                        Clear conflict log
                    </button>
                    <button
                        type="button"
                        className="pos-react-modal__action pos-react-modal__action--primary"
                        onClick={close}
                    >
                        Close
                    </button>
                </footer>
            </div>
        </div>
    );
}

function formatRelative(ms) {
    if (!ms) return '';
    const diff = Math.round((Date.now() - ms) / 1000);
    if (diff < 60) return `${diff}s ago`;
    if (diff < 3600) return `${Math.round(diff / 60)}m ago`;
    if (diff < 86400) return `${Math.round(diff / 3600)}h ago`;
    return new Date(ms).toLocaleString();
}
