// @ts-check
import React, { useEffect } from 'react';
import { useShallow } from 'zustand/react/shallow';
import { useStore } from '../hooks/useStore.js';
import { relativeTime } from '../util/time.js';

const FILTER_OPTIONS = [
    { value: '', label: 'All' },
    { value: 'pending', label: 'Pending' },
    { value: 'queued', label: 'Queued' },
    { value: 'printing', label: 'Printing' },
    { value: 'failed', label: 'Failed' },
    { value: 'printed', label: 'Printed' },
    { value: 'cancelled', label: 'Cancelled' },
];

// What each kind of job is called on screen.
const JOB_LABELS = {
    receipt: 'Receipt',
    test: 'Test page',
    cash_drawer_kick: 'Cash drawer',
};

/**
 * PrintJobsModal — print queue health surface for the cashier. Shows
 * the recent jobs across the gym (last 2 days), counts per status,
 * and lets the cashier retry a failed job. Polled every 12 seconds
 * while the modal is open.
 */
export default function PrintJobsModal() {
    const open = useStore((s) => s.printJobs.open);
    const counts = useStore(useShallow((s) => s.printJobs.counts));
    const jobs = useStore(useShallow((s) => s.printJobs.jobs));
    const statusFilter = useStore((s) => s.printJobs.statusFilter);
    const loading = useStore((s) => s.printJobs.loading);
    const refreshing = useStore((s) => s.printJobs.refreshing);
    const error = useStore((s) => s.printJobs.error);
    const retryingId = useStore((s) => s.printJobs.retryingJobId);

    const closeModal = useStore((s) => s.printJobs.closeModal);
    const refresh = useStore((s) => s.printJobs.refresh);
    const setStatusFilter = useStore((s) => s.printJobs.setStatusFilter);
    const retry = useStore((s) => s.printJobs.retry);

    useEffect(() => {
        if (!open) return undefined;
        const intervalId = setInterval(refresh, 12000);
        return () => clearInterval(intervalId);
    }, [open, refresh]);

    if (!open) return null;

    return (
        <div className="pos-react-modal" role="dialog" aria-modal="true" aria-label="Print queue">
            <div className="pos-react-modal__backdrop" onClick={closeModal} />
            <div className="pos-react-modal__panel pos-react-modal__panel--wide">
                <header className="pos-react-modal__header">
                    <h2>Print queue</h2>
                    <div style={{ display: 'flex', gap: '0.5rem', alignItems: 'center' }}>
                        {refreshing && <span className="pos-react-modal__refresh-hint" aria-live="polite">Updating…</span>}
                        <button type="button" onClick={() => refresh()} className="pos-react-btn" title="Refresh">↻</button>
                        <button type="button" onClick={closeModal} aria-label="Close" className="pos-react-modal__close">✕</button>
                    </div>
                </header>

                <section className="pos-react-print-summary" aria-label="Counts">
                    <div className={`pos-react-print-stat ${counts.pending > 0 ? 'is-pending' : ''}`}>
                        <strong>{counts.pending}</strong>
                        <span>Pending</span>
                    </div>
                    <div className={`pos-react-print-stat ${counts.queued > 0 ? 'is-queued' : ''}`}>
                        <strong>{counts.queued}</strong>
                        <span>Queued</span>
                    </div>
                    <div className={`pos-react-print-stat ${counts.printing > 0 ? 'is-printing' : ''}`}>
                        <strong>{counts.printing}</strong>
                        <span>Printing</span>
                    </div>
                    <div className={`pos-react-print-stat ${counts.failed > 0 ? 'is-failed' : ''}`}>
                        <strong>{counts.failed}</strong>
                        <span>Failed</span>
                    </div>
                    <div className="pos-react-print-stat">
                        <strong>{counts.printed}</strong>
                        <span>Printed</span>
                    </div>
                </section>

                <div className="pos-react-print-filters" role="tablist" aria-label="Filter by status">
                    {FILTER_OPTIONS.map((opt) => (
                        <button
                            key={opt.value}
                            type="button"
                            role="tab"
                            aria-selected={statusFilter === opt.value}
                            className={`pos-react-chip ${statusFilter === opt.value ? 'is-active' : ''}`}
                            onClick={() => setStatusFilter(opt.value)}
                        >
                            {opt.label}
                        </button>
                    ))}
                </div>

                {error && (
                    <div className="pos-react-banner pos-react-banner--error" role="alert">
                        {error}
                    </div>
                )}

                <section className="pos-react-print-list" aria-label="Jobs">
                    {loading && jobs.length === 0 ? (
                        <div className="pos-react-empty">Loading print jobs…</div>
                    ) : jobs.length === 0 ? (
                        <div className="pos-react-empty">
                            <strong>Nothing to show.</strong>
                            <p>No print jobs in the last 48 hours{statusFilter ? ` with status "${statusFilter}"` : ''}.</p>
                        </div>
                    ) : (
                        jobs.map((j) => (
                            <article key={j.id} className={`pos-react-print-row pos-react-print-row--${j.status}`}>
                                <div className="pos-react-print-row__meta">
                                    <strong>{JOB_LABELS[j.job_type] || 'Receipt'}</strong>
                                    {j.printer_name && <span className="pos-react-print-row__printer">{j.printer_name}</span>}
                                    {j.sale_id && <span className="pos-react-print-row__sale">Sale #{j.sale_id}</span>}
                                </div>
                                <div className="pos-react-print-row__status">
                                    <span className={`pos-react-print-row__pill pos-react-print-row__pill--${j.status}`}>
                                        {j.status}
                                    </span>
                                    <span className="pos-react-print-row__age" title={j.queued_at || ''}>
                                        {relativeTime(j.queued_at)}
                                    </span>
                                    {j.attempts > 0 && <span className="pos-react-print-row__attempts">{j.attempts} tries</span>}
                                </div>
                                {j.error && (
                                    <div className="pos-react-print-row__error" title={j.error}>
                                        {j.error}
                                    </div>
                                )}
                                <div className="pos-react-print-row__actions">
                                    {(j.status === 'failed' || j.status === 'cancelled') && (
                                        <button
                                            type="button"
                                            className="pos-react-btn pos-react-btn--primary"
                                            onClick={() => retry(j.id)}
                                            disabled={retryingId === j.id}
                                        >
                                            {retryingId === j.id ? 'Requeuing…' : '↻ Retry'}
                                        </button>
                                    )}
                                </div>
                            </article>
                        ))
                    )}
                </section>
            </div>
        </div>
    );
}
