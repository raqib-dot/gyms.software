import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { copyText, fetchJson, postJson } from '../admin-node-launches/api';
import HeaderBar from './components/HeaderBar';
import HeroCard from './components/HeroCard';
import StepProgressCard from './components/StepProgressCard';
import LaunchSummaryCard from './components/LaunchSummaryCard';
import DiagnosticLogCard from './components/DiagnosticLogCard';
import ExternalIdsCard from './components/ExternalIdsCard';
import DebugJsonCard from './components/DebugJsonCard';
import StatusBanner from './components/StatusBanner';
import ConfirmDialog from './components/ConfirmDialog';

const TERMINAL = new Set(['succeeded', 'failed']);

const showToast = (message, tone = 'success') => {
    const container = document.getElementById('toast-container');
    if (!container) {
        return;
    }
    const toast = document.createElement('div');
    toast.className = `nld-toast is-${tone}`;
    toast.setAttribute('role', 'status');
    toast.textContent = message;
    container.appendChild(toast);
    setTimeout(() => toast.remove(), 4200);
};

const CLEANUP_CONFIRM = 'Run cleanup now? This removes the Vultr instance, NodePanel resources and the cluster node record created by this launch where it is safe to do so.';

export default function NodeLaunchApp({ initialPayload }) {
    const payload = initialPayload ?? {};
    const [status, setStatus] = useState(payload.status ?? {});
    const [pollError, setPollError] = useState(null);
    const [lastPolledAt, setLastPolledAt] = useState(null);
    const [busyAction, setBusyAction] = useState(null);
    const [confirmOpen, setConfirmOpen] = useState(false);
    const [copiedKey, setCopiedKey] = useState(null);
    const [now, setNow] = useState(() => Date.now());
    const copyTimer = useRef(null);

    const urls = payload.urls ?? {};
    const polling = payload.polling ?? { activeMs: 2000, retryMs: 15000 };
    const isTerminal = TERMINAL.has(String(status.status || ''));

    // Live status polling while the launch is in flight. Stops on a terminal
    // status and restarts when a retry puts the launch back to pending.
    useEffect(() => {
        if (isTerminal || !urls.status) {
            return undefined;
        }

        let cancelled = false;
        let timer = null;
        const controller = new AbortController();

        const tick = async () => {
            try {
                const next = await fetchJson(urls.status, { signal: controller.signal });
                if (cancelled) {
                    return;
                }
                setStatus(next);
                setPollError(null);
                setLastPolledAt(Date.now());
                if (!TERMINAL.has(String(next.status || ''))) {
                    timer = setTimeout(tick, polling.activeMs);
                }
            } catch (error) {
                if (cancelled || error?.name === 'AbortError') {
                    return;
                }
                setPollError(error.message || 'Could not reach the status endpoint.');
                timer = setTimeout(tick, polling.retryMs);
            }
        };

        timer = setTimeout(tick, 0);

        return () => {
            cancelled = true;
            controller.abort();
            if (timer) {
                clearTimeout(timer);
            }
        };
    }, [isTerminal, urls.status, polling.activeMs, polling.retryMs]);

    // One clock for the duration counter and "updated Xs ago" hints.
    useEffect(() => {
        if (isTerminal) {
            return undefined;
        }
        const id = setInterval(() => setNow(Date.now()), 1000);
        return () => clearInterval(id);
    }, [isTerminal]);

    useEffect(() => () => {
        if (copyTimer.current) {
            clearTimeout(copyTimer.current);
        }
    }, []);

    const copy = useCallback(async (key, text, label = 'Copied.') => {
        if (!text) {
            return;
        }
        try {
            await copyText(String(text));
            setCopiedKey(key);
            if (copyTimer.current) {
                clearTimeout(copyTimer.current);
            }
            copyTimer.current = setTimeout(() => setCopiedKey(null), 1600);
            showToast(label, 'info');
        } catch {
            showToast('Could not copy to the clipboard.', 'error');
        }
    }, []);

    const runAction = useCallback(async (name, url, { fallback } = {}) => {
        if (!url || busyAction) {
            return;
        }
        setBusyAction(name);
        try {
            const result = await postJson(url, { csrf: payload.csrf, data: {} });
            if (result?.status && typeof result.status === 'object') {
                setStatus(result.status);
                setLastPolledAt(Date.now());
            }
            showToast(result?.message || fallback || 'Done.', 'success');
        } catch (error) {
            showToast(error.message || 'The request failed. Try again.', 'error');
        } finally {
            setBusyAction(null);
        }
    }, [busyAction, payload.csrf]);

    const retry = useCallback(() => runAction('retry', urls.retry, { fallback: 'Launch retry queued.' }), [runAction, urls.retry]);
    const cleanup = useCallback(() => {
        setConfirmOpen(false);
        return runAction('cleanup', urls.cleanup, { fallback: 'Cleanup completed.' });
    }, [runAction, urls.cleanup]);

    const steps = useMemo(() => (Array.isArray(status.steps) ? status.steps : []), [status.steps]);
    const completedSteps = useMemo(() => steps.filter((step) => step.status === 'completed').length, [steps]);
    const failedStep = useMemo(() => steps.find((step) => step.status === 'failed') ?? null, [steps]);

    if (!initialPayload) {
        return (
            <div className="admin-node-launch">
                <div className="nld-card nld-card-body">
                    <p className="nld-subtle">This page could not load its launch data. Reload to try again.</p>
                </div>
            </div>
        );
    }

    return (
        <div className={`admin-node-launch${busyAction ? ' is-busy' : ''}`}>
            <HeaderBar meta={payload.meta} urls={urls} />

            {pollError ? (
                <div className="nld-banner is-warn" role="status">
                    <span>Live updates paused: {pollError} Retrying every {Math.round(polling.retryMs / 1000)}s.</span>
                </div>
            ) : null}

            <HeroCard
                launch={payload.launch}
                gym={payload.gym}
                status={status}
                urls={urls}
                queueCommand={payload.queueCommand}
                busyAction={busyAction}
                copiedKey={copiedKey}
                onCopy={copy}
                onRetry={retry}
                onCleanup={() => setConfirmOpen(true)}
                now={now}
                lastPolledAt={lastPolledAt}
                isLive={!isTerminal}
            />

            <div className="nld-grid-2">
                <StepProgressCard
                    steps={steps}
                    completedCount={completedSteps}
                    status={status}
                />
                <LaunchSummaryCard
                    launch={payload.launch}
                    gym={payload.gym}
                    requestedBy={payload.requestedBy}
                    status={status}
                    now={now}
                />
            </div>

            <DiagnosticLogCard
                events={status.diagnostic_log}
                isLive={!isTerminal}
                copiedKey={copiedKey}
                onCopy={copy}
            />

            <ExternalIdsCard
                externalIds={status.external_ids}
                copiedKey={copiedKey}
                onCopy={copy}
            />

            <DebugJsonCard status={status} copiedKey={copiedKey} onCopy={copy} />

            <StatusBanner
                status={status}
                launch={payload.launch}
                failedStep={failedStep}
                queueCommand={payload.queueCommand}
                busyAction={busyAction}
                onRetry={retry}
                onCleanup={() => setConfirmOpen(true)}
            />

            {confirmOpen ? (
                <ConfirmDialog
                    title="Run cleanup"
                    message={CLEANUP_CONFIRM}
                    confirmLabel="Run Cleanup"
                    tone="danger"
                    onConfirm={cleanup}
                    onCancel={() => setConfirmOpen(false)}
                />
            ) : null}
        </div>
    );
}
