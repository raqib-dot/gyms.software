import React from 'react';
import { CheckCircle2, ChevronRight, RefreshCcw, XCircle } from 'lucide-react';
import { formatNumber, timeAgo } from '../../admin-server-nodes/formatters';

function QueueRow({ label, children }) {
    return (
        <div className="snv-queue-row">
            <span>{label}</span>
            <strong>{children}</strong>
        </div>
    );
}

export default function SyncQueueCard({ syncQueue, urls, nowMs }) {
    const pendingTotal = syncQueue ? syncQueue.pending + syncQueue.retrying : null;

    return (
        <section className="snv-card snv-panel snv-sync">
            <header className="snv-card-head">
                <h2><RefreshCcw size={16} aria-hidden="true" /> Sync Queue Snapshot</h2>
                {pendingTotal != null ? (
                    <span className={`snv-head-hint ${pendingTotal > 0 ? 'is-warn' : ''}`}>{formatNumber(pendingTotal)} pending items</span>
                ) : null}
            </header>

            {syncQueue == null ? (
                <p className="snv-empty">Sync queue data is not available on this runtime.</p>
            ) : (
                <>
                    <div className="snv-queue-rows">
                        <QueueRow label="Total Pending">{formatNumber(syncQueue.pending)}</QueueRow>
                        <QueueRow label="In Progress">{formatNumber(syncQueue.retrying)}</QueueRow>
                        <QueueRow label="Failed">
                            <span className={syncQueue.failed > 0 ? 'snv-text-risk' : undefined}>{formatNumber(syncQueue.failed)}</span>
                        </QueueRow>
                        <QueueRow label="Last Processed">
                            {syncQueue.lastProcessedAt ? timeAgo(syncQueue.lastProcessedAt, nowMs) : '—'}
                        </QueueRow>
                        <QueueRow label="Queue Healthy">
                            <span className={`snv-inline-flag ${syncQueue.healthy ? 'is-ok' : 'is-risk'}`}>
                                {syncQueue.healthy
                                    ? <CheckCircle2 size={13} aria-hidden="true" />
                                    : <XCircle size={13} aria-hidden="true" />}
                                {syncQueue.healthy ? 'Yes' : 'No'}
                            </span>
                        </QueueRow>
                    </div>

                    <a className="snv-btn snv-btn-outline snv-btn-block" href={urls.syncQueue}>
                        View Sync Queue
                        <ChevronRight size={14} aria-hidden="true" />
                    </a>
                </>
            )}
        </section>
    );
}
