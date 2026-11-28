import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { ShieldCheck } from 'lucide-react';
import StatCards from './components/StatCards';
import FiltersBar from './components/FiltersBar';
import CheckInTable from './components/CheckInTable';
import Pagination from './components/Pagination';
import BusiestHours from './components/BusiestHours';
import RepeatVisitors from './components/RepeatVisitors';
import AccessExceptions from './components/AccessExceptions';
import VisitDetails from './components/VisitDetails';
import { todayInTimezone } from './formatters';

const REFRESH_INTERVAL_MS = 20000;

const buildQuery = (filters, timezone) => {
    const params = new URLSearchParams();
    const today = todayInTimezone(timezone);

    if (filters.from !== today || filters.to !== today) {
        params.set('from', filters.from);
        params.set('to', filters.to);
    }
    if (filters.search) {
        params.set('search', filters.search);
    }
    if (filters.member) {
        params.set('member', String(filters.member));
    }
    if (filters.terminal) {
        params.set('terminal', filters.terminal);
    }
    if (filters.method) {
        params.set('method', filters.method);
    }
    if (filters.status) {
        params.set('status', filters.status);
    }
    if (filters.page > 1) {
        params.set('page', String(filters.page));
    }
    if (filters.per_page !== 10) {
        params.set('per_page', String(filters.per_page));
    }

    return params.toString();
};

export default function ActivityApp({ initialPayload }) {
    const [payload, setPayload] = useState(initialPayload);
    const [filters, setFilters] = useState(initialPayload?.filters ?? null);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState(null);
    const [selected, setSelected] = useState(null);
    const abortRef = useRef(null);
    const filtersRef = useRef(filters);
    filtersRef.current = filters;

    const dataUrl = payload?.urls?.data ?? initialPayload?.urls?.data;
    const exportUrl = payload?.urls?.export ?? initialPayload?.urls?.export;
    const timezone = payload?.timezone ?? 'UTC';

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

        try {
            const query = buildQuery(nextFilters, timezone);
            const response = await fetch(`${dataUrl}${query ? `?${query}` : ''}`, {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
                signal: controller.signal,
            });
            if (!response.ok) {
                throw new Error(`HTTP ${response.status}`);
            }
            const next = await response.json();
            setPayload(next);
            setError(null);
            if (!silent) {
                window.history.replaceState({}, '', `${window.location.pathname}${query ? `?${query}` : ''}`);
            }
        } catch (fetchError) {
            if (fetchError.name !== 'AbortError') {
                setError('Could not refresh the check-in list. The rows below are from the last successful load.');
            }
        } finally {
            if (abortRef.current === controller) {
                setLoading(false);
            }
        }
    }, [dataUrl, timezone]);

    const changeFilters = useCallback((patch) => {
        setFilters((current) => {
            const next = { ...current, ...patch };
            void load(next);
            return next;
        });
    }, [load]);

    // Silent refresh keeps the table current while the tab stays open.
    useEffect(() => {
        const timer = setInterval(() => {
            if (document.visibilityState === 'visible' && filtersRef.current) {
                void load(filtersRef.current, { silent: true });
            }
        }, REFRESH_INTERVAL_MS);

        return () => clearInterval(timer);
    }, [load]);

    // Keep the open drawer in sync with refreshed rows.
    useEffect(() => {
        if (!selected) {
            return;
        }
        const fresh = (payload?.records ?? []).find((record) => record.id === selected.id);
        if (fresh && fresh !== selected) {
            setSelected(fresh);
        }
    }, [payload]); // eslint-disable-line react-hooks/exhaustive-deps

    const handleExport = useCallback(() => {
        if (!exportUrl || !filtersRef.current) {
            return;
        }
        const query = buildQuery(filtersRef.current, timezone);
        window.location.assign(`${exportUrl}${query ? `?${query}` : ''}`);
    }, [exportUrl, timezone]);

    const records = payload?.records ?? [];
    const perPageOptions = useMemo(
        () => payload?.filter_options?.per_page ?? [10, 25, 50, 100],
        [payload],
    );

    if (!payload || !filters) {
        return (
            <div className="dashboard-activity">
                <div className="act-card act-error">The check-in history could not be loaded. Refresh the page to try again.</div>
            </div>
        );
    }

    return (
        <div className={`dashboard-activity${selected ? ' has-drawer' : ''}`}>
            <div className="act-main">
                <header className="act-header">
                    <span className="act-header-icon"><ShieldCheck size={20} aria-hidden="true" /></span>
                    <div>
                        <h1 className="act-title">Check-In History</h1>
                        <p className="act-subtitle">View and audit all member check-ins and check-outs by date.</p>
                    </div>
                </header>

                <StatCards stats={payload.stats} />

                <FiltersBar
                    filters={filters}
                    options={payload.filter_options}
                    timezone={timezone}
                    onChange={changeFilters}
                    onExport={handleExport}
                />

                {error && <div className="act-card act-error" role="alert">{error}</div>}

                <div className="act-card act-table-card">
                    <CheckInTable
                        records={records}
                        dayCounts={payload.day_counts}
                        loading={loading}
                        selectedId={selected?.id}
                        onViewDetails={setSelected}
                    />
                    <Pagination
                        pagination={payload.pagination}
                        perPageOptions={perPageOptions}
                        onPageChange={(page) => changeFilters({ page })}
                        onPerPageChange={(perPage) => changeFilters({ per_page: perPage, page: 1 })}
                    />
                </div>

                <div className="act-widget-grid">
                    <BusiestHours data={payload.widgets?.busiest_hours} />
                    <RepeatVisitors visitors={payload.widgets?.repeat_visitors} />
                    <AccessExceptions
                        exceptions={payload.widgets?.access_exceptions}
                        onFilterStatus={(status) => changeFilters({ status, page: 1 })}
                    />
                </div>
            </div>

            {selected && <VisitDetails record={selected} onClose={() => setSelected(null)} />}
        </div>
    );
}
