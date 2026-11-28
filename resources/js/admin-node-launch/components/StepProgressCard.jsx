import React, { useEffect, useRef, useState } from 'react';
import { AlertTriangle, Check, CheckCircle2, Loader2 } from 'lucide-react';
import { formatDateTime } from '../format';

const STATE_LABEL = {
    completed: 'completed',
    running: 'running',
    failed: 'failed',
    pending: 'pending',
};

const StepIcon = ({ state }) => {
    if (state === 'completed') {
        return <span className="nld-step-icon is-completed"><Check size={12} strokeWidth={3} aria-hidden="true" /></span>;
    }
    if (state === 'running') {
        return <span className="nld-step-icon is-running"><Loader2 size={13} className="nld-spin" aria-hidden="true" /></span>;
    }
    if (state === 'failed') {
        return <span className="nld-step-icon is-failed"><AlertTriangle size={11} aria-hidden="true" /></span>;
    }
    return <span className="nld-step-icon is-pending" />;
};

export default function StepProgressCard({ steps, completedCount, status }) {
    const [autoScroll, setAutoScroll] = useState(true);
    const listRef = useRef(null);
    const lastScrolledStep = useRef(null);
    const total = steps.length;
    const running = steps.find((step) => step.status === 'running');
    const failedIndex = steps.findIndex((step) => step.status === 'failed');
    const succeeded = status.status === 'succeeded';
    const failed = status.status === 'failed';

    useEffect(() => {
        if (!autoScroll || !running || running.key === lastScrolledStep.current) {
            return;
        }
        // Scroll the list only (not the page) so a fresh load does not jump.
        const list = listRef.current;
        const row = list?.querySelector(`[data-step-key="${running.key}"]`);
        if (list && row) {
            // The list is position: relative, so offsetTop is already list-relative.
            const target = row.offsetTop - Math.max(0, (list.clientHeight - row.offsetHeight) / 2);
            list.scrollTo({ top: Math.max(0, target), behavior: 'smooth' });
            lastScrolledStep.current = running.key;
        }
    }, [autoScroll, running]);

    return (
        <section className="nld-card nld-card-body nld-steps-card" aria-label="Step progress">
            <div className="nld-card-head">
                <div className="nld-card-title-row">
                    <h2 className="nld-card-title">Step Progress</h2>
                    <span className={`nld-count-pill${succeeded ? ' is-green' : ''}`}>{completedCount} / {total}</span>
                </div>
                <label className="nld-toggle">
                    <input type="checkbox" checked={autoScroll} onChange={(event) => setAutoScroll(event.target.checked)} />
                    <span>
                        <span className="nld-toggle-label">Auto-scroll</span>
                        <span className="nld-toggle-hint">running step</span>
                    </span>
                </label>
            </div>

            <ol className="nld-step-list" ref={listRef}>
                {steps.map((step) => (
                    <li key={step.key} className={`nld-step is-${step.status}`} data-step-key={step.key}>
                        <StepIcon state={step.status} />
                        <div className="nld-step-body">
                            <span className="nld-step-label">{step.label}</span>
                            {step.completed_at ? <span className="nld-step-time">{formatDateTime(step.completed_at)}</span> : null}
                        </div>
                        <span className={`nld-step-state is-${step.status}`}>{STATE_LABEL[step.status] || step.status}</span>
                    </li>
                ))}
                {steps.length === 0 ? (
                    <li className="nld-step is-pending">
                        <StepIcon state="pending" />
                        <div className="nld-step-body"><span className="nld-step-label">No steps recorded yet.</span></div>
                    </li>
                ) : null}
            </ol>

            {succeeded ? (
                <div className="nld-steps-done" role="status">
                    <CheckCircle2 size={18} aria-hidden="true" />
                    <span>All steps completed. The node is ready.</span>
                </div>
            ) : null}
            {failed ? (
                <div className="nld-steps-done is-failed" role="status">
                    <AlertTriangle size={18} aria-hidden="true" />
                    <span>
                        {failedIndex >= 0
                            ? `Stopped at step ${failedIndex + 1} of ${total}. Retry picks up from here; completed steps are skipped.`
                            : 'The launch failed. Retry picks up where it stopped; completed steps are skipped.'}
                    </span>
                </div>
            ) : null}
        </section>
    );
}
