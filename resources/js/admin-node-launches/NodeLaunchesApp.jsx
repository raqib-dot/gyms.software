import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { copyText, fetchJson, postJson } from './api';
import HeaderBar from './components/HeaderBar';
import StatCards from './components/StatCards';
import FiltersBar from './components/FiltersBar';
import LaunchesTable from './components/LaunchesTable';
import LaunchDetailsModal from './components/LaunchDetailsModal';

const AUTO_REFRESH_MS = 10000;
const DEFAULT_PER_PAGE = 10;

const DEFAULT_FILTERS = {
    q: '',
    status: '',
    server: '',
    source: '',
    range: 'all',
    from: '',
    to: '',
    sort: 'started_at',
    dir: 'desc',
    page: 1,
    perPage: DEFAULT_PER_PAGE,
};

/** Columns that read best newest/biggest first when first clicked. */
const DESC_FIRST = new Set(['started_at', 'id', 'progress', 'duration']);

const normaliseFilters = (raw) => ({
    ...DEFAULT_FILTERS,
    ...Object.fromEntries(
        Object.entries(raw ?? {}).map(([key, value]) => [key, value == null ? DEFAULT_FILTERS[key] ?? '' : value]),
    ),
});

const buildQuery = (filters) => {
    const params = new URLSearchParams();
    if (filters.q) params.set('q', filters.q);
    if (filters.status) params.set('status', filters.status);
    if (filters.server) params.set('server', filters.server);
    if (filters.source) params.set('source', filters.source);
    if (filters.range && filters.range !== 'all') params.set('range', filters.range);
    if (filters.range === 'custom') {
        if (filters.from) params.set('from', filters.from);
        if (filters.to) params.set('to', filters.to);
    }
    if (filters.sort && filters.sort !== DEFAULT_FILTERS.sort) params.set('sort', filters.sort);
    if (filters.dir && filters.dir !== DEFAULT_FILTERS.dir) params.set('dir', filters.dir);
    if (filters.page > 1) params.set('page', String(filters.page));
    if (filters.perPage && filters.perPage !== DEFAULT_PER_PAGE) params.set('per_page', String(filters.perPage));
    return params.toString();
};

const countActiveFilters = (filters) => [
    filters.q,
    filters.status,
    filters.server,
    filters.source,
    filters.range && filters.range !== 'all' ? filters.range : '',
].filter(Boolean).length;

const showToast = (message, tone = 'success') => {
    const container = document.getElementById('toast-container');
    if (!container) {
        return;
    }
    const toast = document.createElement('div');
    toast.className = `nl-toast is-${tone}`;
    toast.setAttribute('role', 'status');
    toast.textContent = message;
    container.appendChild(toast);
    setTimeout(() => toast.remove(), 4200);
};

const changedIds = (previousRows, nextRows) => {
    const before = new Map((previousRows ?? []).map((row) => [row.id, row]));
    const ids = new Set();
    (nextRows ?? []).forEach((row) => {
        const prior = before.get(row.id);
        if (prior && (prior.status !== row.status || prior.progressPercent !== row.progressPercent || prior.currentStep !== row.currentStep)) {
            ids.add(row.id);
        }
    });
    return ids;
};

export default function NodeLaunchesApp({ initialPayload }) {
    const [payload, setPayload] = useState(initialPayload);
    const [filters, setFilters] = useState(() => normaliseFilters(initialPayload?.filters));
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState(null);
    const [live, setLive] = useState(true);
    const [busyIds, setBusyIds] = useState(() => new Set());
    const [updatedIds, setUpdatedIds] = useState(() => new Set());
    const [details, setDetails] = useState(null);
    const [nowMs, setNowMs] = useState(() => Date.now());

    const abortRef = useRef(null);
    const filtersRef = useRef(filters);
    filtersRef.current = filters;
    const payloadRef = useRef(payload);
    payloadRef.current = payload;
    const flashTimerRef = useRef(null);

    const dataUrl = payload?.urls?.data ?? initialPayload?.urls?.data;

    const load = useCallback(async (nextFilters, { silent = false } = {}) => {
        if (!dataUrl) {
            return;
        }
        abortRef.current?.abort();
        const controller = new AbortController();
        abortRef.current = controller;
        if (!silent) {
            setLoading(true);
        }
        setError(null);

        try {
            const query = buildQuery(nextFilters);
            const next = await fetchJson(query ? `${dataUrl}?${query}` : dataUrl, { signal: controller.signal });
            if (controller.signal.aborted) {
                return;
            }
            const flash = changedIds(payloadRef.current?.launches, next.launches);
            setPayload(next);
            setFilters((current) => normaliseFilters({ ...current, ...next.filters }));
            setDetails((current) => (current ? (next.launches.find((row) => row.id === current.id) ?? current) : current));
            if (flash.size > 0) {
                setUpdatedIds(flash);
                clearTimeout(flashTimerRef.current);
                flashTimerRef.current = setTimeout(() => setUpdatedIds(new Set()), 1300);
            }
            const search = buildQuery(next.filters ? normaliseFilters(next.filters) : nextFilters);
            window.history.replaceState(null, '', `${window.location.pathname}${search ? `?${search}` : ''}`);
        } catch (fetchError) {
            if (fetchError.name !== 'AbortError') {
                console.error('Node launches refresh failed.', fetchError);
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
        const next = { ...DEFAULT_FILTERS, perPage: filtersRef.current.perPage, sort: filtersRef.current.sort, dir: filtersRef.current.dir };
        setFilters(next);
        load(next);
    }, [load]);

    const toggleSort = useCallback((column) => {
        const current = filtersRef.current;
        const dir = current.sort === column
            ? (current.dir === 'asc' ? 'desc' : 'asc')
            : (DESC_FIRST.has(column) ? 'desc' : 'asc');
        applyFilters({ sort: column, dir });
    }, [applyFilters]);

    // Auto-refresh while the tab is visible.
    useEffect(() => {
        if (!live) {
            return undefined;
        }
        const interval = setInterval(() => {
            if (document.visibilityState === 'visible') {
                load(filtersRef.current, { silent: true });
            }
        }, AUTO_REFRESH_MS);
        return () => clearInterval(interval);
    }, [live, load]);

    // Clock for live durations / "x min ago".
    useEffect(() => {
        const clock = setInterval(() => setNowMs(Date.now()), 1000);
        return () => clearInterval(clock);
    }, []);

    useEffect(() => () => {
        abortRef.current?.abort();
        clearTimeout(flashTimerRef.current);
    }, []);

    const markBusy = (id, busy) => {
        setBusyIds((prev) => {
            const next = new Set(prev);
            if (busy) {
                next.add(id);
            } else {
                next.delete(id);
            }
            return next;
        });
    };

    const runAction = useCallback(async (launch, url, { confirmText, successFallback } = {}) => {
        if (!url) {
            return;
        }
        if (confirmText && !window.confirm(confirmText)) {
            return;
        }
        markBusy(launch.id, true);
        try {
            const result = await postJson(url, { csrf: payloadRef.current?.csrf });
            showToast(result?.message || successFallback || 'Done.', 'success');
            await load(filtersRef.current, { silent: true });
        } catch (actionError) {
            console.error('Launch action failed.', actionError);
            showToast(actionError.message || 'The request failed. Try again.', 'error');
        } finally {
            markBusy(launch.id, false);
        }
    }, [load]);

    const retryLaunch = useCallback((launch) => runAction(launch, launch.urls?.retry, {
        successFallback: 'Launch retry queued.',
    }), [runAction]);

    const cleanupLaunch = useCallback((launch) => runAction(launch, launch.urls?.cleanup, {
        confirmText: `Run cleanup for launch #${launch.id}? This removes the Vultr instance, NodePanel resources and the node record created by this launch where it is safe to do so.`,
        successFallback: 'Cleanup completed.',
    }), [runAction]);

    const copyUuid = useCallback(async (launch) => {
        try {
            await copyText(launch.uuid);
            showToast('Launch UUID copied.', 'info');
        } catch (copyError) {
            console.error('Copy failed.', copyError);
            showToast('Could not copy to the clipboard.', 'error');
        }
    }, []);

    const activeCount = useMemo(() => countActiveFilters(filters), [filters]);
    const exportUrl = useMemo(() => {
        const base = payload?.urls?.export;
        if (!base) {
            return '#';
        }
        const query = buildQuery({ ...filters, page: 1, perPage: DEFAULT_PER_PAGE });
        return query ? `${base}?${query}` : base;
    }, [payload?.urls?.export, filters]);

    if (!payload) {
        return (
            <div className="admin-node-launches">
                <section className="nl-card" style={{ padding: 20 }}>
                    <h2 style={{ margin: 0, fontSize: 16, fontWeight: 800 }}>Node Launches</h2>
                    <p className="nl-subtle" style={{ marginTop: 6 }}>The page data could not be loaded. Refresh the page to try again.</p>
                </section>
            </div>
        );
    }

    return (
        <div className={`admin-node-launches${loading ? ' is-loading' : ''}`}>
            <HeaderBar
                exportUrl={exportUrl}
                launchUrl={payload.urls?.launchCreate}
                live={live}
                refreshing={loading}
                onToggleLive={() => setLive((value) => !value)}
            />

            {error ? (
                <div className="nl-banner is-error" role="alert">
                    <span>{error}</span>
                    <button type="button" onClick={() => load(filtersRef.current)}>Retry</button>
                </div>
            ) : null}
            {payload.tableMissing ? (
                <div className="nl-banner is-warn">
                    <span>
                        The <code>server_node_launches</code> table does not exist yet. Run the database migrations to enable node launches.
                    </span>
                </div>
            ) : null}

            <StatCards stats={payload.stats} />

            <section className="nl-card nl-table-card" aria-label="Node launches">
                <FiltersBar
                    filters={filters}
                    options={payload.options}
                    activeCount={activeCount}
                    onApply={applyFilters}
                    onClear={clearFilters}
                />
                <LaunchesTable
                    launches={payload.launches}
                    pagination={payload.pagination}
                    perPageOptions={payload.options?.perPage}
                    filters={filters}
                    generatedAt={payload.generatedAt}
                    nowMs={nowMs}
                    hasActiveFilters={activeCount > 0}
                    busyIds={busyIds}
                    updatedIds={updatedIds}
                    launchUrl={payload.urls?.launchCreate}
                    onSort={toggleSort}
                    onPage={(page) => applyFilters({ page })}
                    onPerPage={(perPage) => applyFilters({ perPage })}
                    onDetails={setDetails}
                    onRetry={retryLaunch}
                    onCleanup={cleanupLaunch}
                    onCopyUuid={copyUuid}
                    onClearFilters={clearFilters}
                />
            </section>

            {details ? (
                <LaunchDetailsModal
                    launch={details}
                    generatedAt={payload.generatedAt}
                    nowMs={nowMs}
                    busy={busyIds.has(details.id)}
                    onClose={() => setDetails(null)}
                    onRetry={retryLaunch}
                    onCleanup={cleanupLaunch}
                />
            ) : null}
        </div>
    );
}
