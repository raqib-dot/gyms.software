import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import HeaderBar from './components/HeaderBar';
import StatCards from './components/StatCards';
import FiltersBar from './components/FiltersBar';
import JobsTable from './components/JobsTable';
import QueueOverviewCard from './components/QueueOverviewCard';
import PerformanceCard from './components/PerformanceCard';
import NodeHealthCard from './components/NodeHealthCard';
import JobDetailsModal from './components/JobDetailsModal';

const DEFAULT_FILTERS = {
    q: '',
    status: '',
    direction: '',
    from: '',
    to: '',
    page: 1,
};

const buildQuery = (filters, remote) => {
    const params = new URLSearchParams();
    if (filters.q) params.set('q', filters.q);
    if (filters.status) params.set('status', filters.status);
    if (filters.direction) params.set('direction', filters.direction);
    if (filters.from) params.set('from', filters.from);
    if (filters.to) params.set('to', filters.to);
    if (filters.page > 1) params.set('page', String(filters.page));
    if (remote) params.set('remote', '1');
    return params.toString();
};

export default function SyncQueueApp({ initialPayload }) {
    const [payload, setPayload] = useState(initialPayload);
    const [filters, setFilters] = useState(DEFAULT_FILTERS);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState(null);
    const [autoRefresh, setAutoRefresh] = useState(0);
    const [detailsJob, setDetailsJob] = useState(null);
    const [nowMs, setNowMs] = useState(() => Date.now());
    const abortRef = useRef(null);
    const filtersRef = useRef(filters);
    filtersRef.current = filters;

    const dataUrl = payload?.urls?.data ?? initialPayload?.urls?.data;

    const load = useCallback(async (nextFilters, { remote = false } = {}) => {
        if (!dataUrl) {
            return;
        }
        abortRef.current?.abort();
        const controller = new AbortController();
        abortRef.current = controller;
        setLoading(true);
        setError(null);

        try {
            const query = buildQuery(nextFilters, remote);
            const response = await fetch(query ? `${dataUrl}?${query}` : dataUrl, {
                headers: { Accept: 'application/json' },
                signal: controller.signal,
            });
            if (!response.ok) {
                throw new Error(`HTTP ${response.status}`);
            }
            const next = await response.json();
            setPayload((prev) => {
                // Client-node queue counts only refresh on explicit request;
                // keep the last known values between light polls.
                if (!next.remoteChecked && prev?.nodes) {
                    const previousNodes = new Map(prev.nodes.map((node) => [node.id, node]));
                    next.nodes = next.nodes.map((node) => {
                        const before = previousNodes.get(node.id);
                        return before && node.queue == null && node.queueError == null
                            ? { ...node, queue: before.queue, queueError: before.queueError }
                            : node;
                    });
                }
                return next;
            });
        } catch (fetchError) {
            if (fetchError.name !== 'AbortError') {
                console.error('Sync queue refresh failed.', fetchError);
                setError('Could not refresh. Showing the last loaded data.');
            }
        } finally {
            if (abortRef.current === controller) {
                setLoading(false);
            }
        }
    }, [dataUrl]);

    const applyFilters = useCallback((partial) => {
        setFilters((prev) => {
            const next = { ...prev, ...partial };
            if (!('page' in partial)) {
                next.page = 1;
            }
            load(next);
            return next;
        });
    }, [load]);

    const clearFilters = useCallback(() => {
        setFilters(DEFAULT_FILTERS);
        load(DEFAULT_FILTERS);
    }, [load]);

    const refresh = useCallback(() => {
        load(filtersRef.current, { remote: true });
    }, [load]);

    useEffect(() => {
        if (!autoRefresh) {
            return undefined;
        }
        const interval = setInterval(() => {
            if (document.visibilityState === 'visible') {
                load(filtersRef.current);
            }
        }, autoRefresh * 1000);

        return () => clearInterval(interval);
    }, [autoRefresh, load]);

    useEffect(() => {
        const clock = setInterval(() => setNowMs(Date.now()), 5000);
        return () => clearInterval(clock);
    }, []);

    const retryJob = useCallback(async (job) => {
        if (!job?.retryUrl) {
            return;
        }
        try {
            const response = await fetch(job.retryUrl, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': payload?.csrf ?? '',
                },
            });
            if (!response.ok) {
                throw new Error(`HTTP ${response.status}`);
            }
            load(filtersRef.current);
        } catch (retryError) {
            console.error('Sync job retry failed.', retryError);
            setError('The retry request failed. Refresh and try again.');
        }
    }, [payload?.csrf, load]);

    const hasActiveFilters = useMemo(() => (
        Boolean(filters.q || filters.status || filters.direction || filters.from || filters.to)
    ), [filters]);

    if (!payload) {
        return (
            <div className="admin-cluster-sync-queue">
                <section className="csq-card csq-panel">
                    <h2>Cluster Sync Queue</h2>
                    <p className="csq-empty">The page data could not be loaded. Refresh the page to try again.</p>
                </section>
            </div>
        );
    }

    return (
        <div className={`admin-cluster-sync-queue${loading ? ' is-loading' : ''}`}>
            <HeaderBar
                loading={loading}
                autoRefresh={autoRefresh}
                onAutoRefreshChange={setAutoRefresh}
                onRefresh={refresh}
            />

            {error ? <div className="csq-banner is-error">{error}</div> : null}
            {payload.tableMissing ? (
                <div className="csq-banner is-warn">
                    The <code>cluster_sync_jobs</code> table does not exist yet. Run the database migrations to enable the sync queue.
                </div>
            ) : null}

            <StatCards counts={payload.counts} sparklines={payload.sparklines} />

            <FiltersBar
                filters={filters}
                hasActiveFilters={hasActiveFilters}
                onApply={applyFilters}
                onClear={clearFilters}
            />

            <JobsTable
                jobs={payload.jobs}
                pagination={payload.pagination}
                nowMs={nowMs}
                hasActiveFilters={hasActiveFilters}
                onPage={(page) => applyFilters({ page })}
                onRetry={retryJob}
                onDetails={setDetailsJob}
            />

            <div className="csq-bottom-grid">
                <QueueOverviewCard counts={payload.counts} total={payload.total} />
                <PerformanceCard performance={payload.performance} />
                <NodeHealthCard nodes={payload.nodes} urls={payload.urls} remoteChecked={payload.remoteChecked} />
            </div>

            {detailsJob ? (
                <JobDetailsModal job={detailsJob} nowMs={nowMs} onClose={() => setDetailsJob(null)} onRetry={retryJob} />
            ) : null}
        </div>
    );
}
