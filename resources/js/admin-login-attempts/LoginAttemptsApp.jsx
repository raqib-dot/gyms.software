import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import HeaderBar from './components/HeaderBar';
import StatCards from './components/StatCards';
import TrendCard from './components/TrendCard';
import BreakdownCard from './components/BreakdownCard';
import TopMethodsCard from './components/TopMethodsCard';
import SecurityControls from './components/SecurityControls';
import SecuritySummary from './components/SecuritySummary';
import FiltersBar from './components/FiltersBar';
import AttemptsTable from './components/AttemptsTable';

const DEFAULT_FILTERS = {
    search: '',
    status: '',
    type: '',
    method: '',
    gym_id: '',
    email: '',
    ip: '',
    date_from: '',
    date_to: '',
    page: 1,
    per_page: 25,
    days: 7,
};

const AUTO_REFRESH_SECONDS = 60;

const buildQuery = (filters) => {
    const params = new URLSearchParams();
    Object.entries(filters).forEach(([key, value]) => {
        if (key === 'page') {
            if (value > 1) params.set('page', String(value));
            return;
        }
        if (key === 'per_page') {
            if (value !== 25) params.set('per_page', String(value));
            return;
        }
        if (key === 'days') {
            if (value !== 7) params.set('days', String(value));
            return;
        }
        if (value) {
            params.set(key, value);
        }
    });
    return params.toString();
};

export default function LoginAttemptsApp({ initialPayload }) {
    const [payload, setPayload] = useState(initialPayload);
    const [filters, setFilters] = useState(() => ({
        ...DEFAULT_FILTERS,
        ...(initialPayload?.filters ?? {}),
        page: initialPayload?.pagination?.page ?? 1,
        per_page: initialPayload?.pagination?.perPage ?? 25,
        days: initialPayload?.trendDays ?? 7,
    }));
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState(null);
    const [notice, setNotice] = useState(null);
    const [nowMs, setNowMs] = useState(() => Date.now());
    const abortRef = useRef(null);
    const filtersRef = useRef(filters);
    filtersRef.current = filters;

    const dataUrl = payload?.urls?.data ?? initialPayload?.urls?.data;
    const csrf = payload?.csrf ?? initialPayload?.csrf ?? '';

    const load = useCallback(async (nextFilters) => {
        if (!dataUrl) {
            return;
        }
        abortRef.current?.abort();
        const controller = new AbortController();
        abortRef.current = controller;
        setLoading(true);
        setError(null);

        try {
            const query = buildQuery(nextFilters);
            const response = await fetch(query ? `${dataUrl}?${query}` : dataUrl, {
                headers: { Accept: 'application/json' },
                signal: controller.signal,
            });
            if (!response.ok) {
                throw new Error(`HTTP ${response.status}`);
            }
            setPayload(await response.json());
        } catch (fetchError) {
            if (fetchError.name !== 'AbortError') {
                console.error('Login attempts refresh failed.', fetchError);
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
        setFilters((prev) => {
            const next = { ...DEFAULT_FILTERS, days: prev.days };
            load(next);
            return next;
        });
    }, [load]);

    const refresh = useCallback(() => {
        load(filtersRef.current);
    }, [load]);

    useEffect(() => {
        const interval = setInterval(() => {
            if (document.visibilityState === 'visible') {
                load(filtersRef.current);
            }
        }, AUTO_REFRESH_SECONDS * 1000);
        return () => clearInterval(interval);
    }, [load]);

    useEffect(() => {
        const clock = setInterval(() => setNowMs(Date.now()), 5000);
        return () => clearInterval(clock);
    }, []);

    // Block/unblock/whitelist actions share one JSON POST helper.
    const runAction = useCallback(async (url, { method = 'POST', body = null } = {}) => {
        setError(null);
        setNotice(null);
        try {
            const response = await fetch(url, {
                method,
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrf,
                },
                body: body ? JSON.stringify(body) : null,
            });
            const result = await response.json().catch(() => null);
            if (!response.ok) {
                const message = result?.message
                    ?? (result?.errors ? Object.values(result.errors).flat().join(' ') : null)
                    ?? `Request failed (HTTP ${response.status}).`;
                setError(message);
                return false;
            }
            if (result?.message) {
                setNotice(result.warning ? `${result.message} ${result.warning}` : result.message);
            }
            load(filtersRef.current);
            return true;
        } catch (actionError) {
            console.error('Security action failed.', actionError);
            setError('The request failed. Check your connection and try again.');
            return false;
        }
    }, [csrf, load]);

    const exportUrl = useMemo(() => {
        const base = payload?.urls?.export;
        if (!base) {
            return null;
        }
        const { page, per_page: perPage, days, ...rest } = filtersRef.current;
        const params = new URLSearchParams();
        Object.entries(rest).forEach(([key, value]) => {
            if (value) params.set(key, value);
        });
        const query = params.toString();
        return query ? `${base}?${query}` : base;
        // Recompute whenever a new payload lands so the link tracks current filters.
    }, [payload]);

    const hasActiveFilters = useMemo(() => (
        Boolean(filters.search || filters.status || filters.type || filters.method
            || filters.gym_id || filters.email || filters.ip || filters.date_from || filters.date_to)
    ), [filters]);

    if (!payload) {
        return (
            <div className="admin-login-attempts">
                <section className="la-card la-panel">
                    <h2>Login Attempts</h2>
                    <p className="la-empty">The page data could not be loaded. Refresh the page to try again.</p>
                </section>
            </div>
        );
    }

    return (
        <div className={`admin-login-attempts${loading ? ' is-loading' : ''}`}>
            <HeaderBar
                generatedAt={payload.generatedAt}
                nowMs={nowMs}
                loading={loading}
                exportUrl={exportUrl}
                onRefresh={refresh}
            />

            {error ? <div className="la-banner is-error" role="alert">{error}</div> : null}
            {notice ? <div className="la-banner is-success" role="status">{notice}</div> : null}

            <StatCards stats={payload.stats} deltas={payload.deltas} security={payload.security} />

            <div className="la-chart-grid">
                <TrendCard
                    trend={payload.trend}
                    dayOptions={payload.options?.trendDays ?? [7, 14, 30]}
                    onDaysChange={(days) => applyFilters({ days, page: filtersRef.current.page })}
                />
                <BreakdownCard trend={payload.trend} />
                <TopMethodsCard methods={payload.methods} days={payload.trend?.days} />
            </div>

            <div className="la-security-grid">
                <SecurityControls
                    payload={payload}
                    onAction={runAction}
                />
                <SecuritySummary
                    security={payload.security}
                    blocks={payload.blocks}
                    whitelists={payload.whitelists}
                    onAction={runAction}
                />
            </div>

            <FiltersBar
                filters={filters}
                options={payload.options}
                hasActiveFilters={hasActiveFilters}
                onApply={applyFilters}
                onClear={clearFilters}
            />

            <AttemptsTable
                attempts={payload.attempts}
                pagination={payload.pagination}
                perPageOptions={payload.options?.perPage ?? [25, 50, 100, 200]}
                hasActiveFilters={hasActiveFilters}
                defaultBlockMinutes={payload.defaultBlockMinutes}
                blockUrl={payload.urls?.blockIp}
                onPage={(page) => applyFilters({ page })}
                onPerPage={(perPage) => applyFilters({ per_page: perPage })}
                onAction={runAction}
            />
        </div>
    );
}
