import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { CalendarClock, CalendarDays, ChevronLeft, Download, GitCompareArrows } from 'lucide-react';
import useThemeMode, { chartPalette } from './hooks/useThemeMode';
import { formatDateShort } from './formatters';
import FiltersBar from './components/FiltersBar';
import KpiCard from './components/KpiCard';
import GrowthChart from './components/GrowthChart';
import HealthDonut from './components/HealthDonut';
import MembershipActivity from './components/MembershipActivity';
import TopRegions from './components/TopRegions';
import GymTable from './components/GymTable';
import ScheduleModal from './components/ScheduleModal';

const RANGES = [
    { value: 'last_7', label: 'Last 7 days' },
    { value: 'last_30', label: 'Last 30 days' },
    { value: 'last_90', label: 'Last 90 days' },
    { value: 'this_month', label: 'This month' },
    { value: 'last_month', label: 'Last month' },
    { value: 'this_year', label: 'This year' },
];

const COMPARISONS = [
    { value: 'previous_period', label: 'Previous period' },
    { value: 'previous_year', label: 'Same period last year' },
    { value: 'none', label: 'No comparison' },
];

const REFRESH_MS = 60000;

const DEFAULTS = {
    range: 'last_30',
    compare: 'previous_period',
    search: '',
    region: 'all',
    status: 'all',
    package: 'all',
    node: 'all',
    min_members: 0,
    trial_ending: false,
    table_search: '',
    table_status: 'all',
    risk_only: false,
    sort: 'growth_desc',
    per_page: 10,
    page: 1,
};

const buildQuery = (filters) => {
    const query = new URLSearchParams();
    Object.entries(filters).forEach(([key, value]) => {
        if (value == null || value === '' || value === DEFAULTS[key]) {
            return;
        }
        query.set(key, typeof value === 'boolean' ? '1' : String(value));
    });

    return query.toString();
};

export default function GymReportsApp({ initialPayload }) {
    const [payload, setPayload] = useState(initialPayload);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState(null);
    const [scheduleOpen, setScheduleOpen] = useState(false);
    const abortRef = useRef(null);
    const tableRef = useRef(null);
    const mode = useThemeMode();
    const palette = useMemo(() => chartPalette(mode), [mode]);

    const dataUrl = payload?.urls?.data;
    const filters = payload?.filters;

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
            const response = await fetch(`${dataUrl}${query ? `?${query}` : ''}`, {
                headers: { Accept: 'application/json' },
                signal: controller.signal,
            });
            if (!response.ok) {
                throw new Error(`HTTP ${response.status}`);
            }
            setPayload(await response.json());
            window.history.replaceState({}, '', `${window.location.pathname}${query ? `?${query}` : ''}`);
        } catch (fetchError) {
            if (fetchError.name !== 'AbortError') {
                console.error('Gym reports refresh failed.', fetchError);
                setError('Could not refresh the figures. The numbers below are from the last successful load.');
            }
        } finally {
            if (abortRef.current === controller) {
                setLoading(false);
            }
        }
    }, [dataUrl]);

    const onChange = useCallback((patch) => {
        setPayload((current) => {
            if (!current) {
                return current;
            }
            const next = { ...current.filters, ...patch };
            load(next);

            return { ...current, filters: next };
        });
    }, [load]);

    // Keep the page current while it sits open on a wall display.
    useEffect(() => {
        if (!filters) {
            return undefined;
        }
        const timer = window.setInterval(() => {
            if (document.visibilityState === 'visible') {
                load(filters, { silent: true });
            }
        }, REFRESH_MS);

        return () => window.clearInterval(timer);
    }, [filters, load]);

    if (!payload) {
        return (
            <div className="admin-gym-reports">
                <section className="agr-card">
                    <h1 className="agr-card-title">Gym reports</h1>
                    <p className="agr-empty">The report data could not be loaded. Refresh the page to try again.</p>
                </section>
            </div>
        );
    }

    const { comparison, options } = payload;
    const exportHref = `${payload.urls.export}?${buildQuery(filters)}`;
    const comparisonNote = comparison
        ? `vs ${formatDateShort(comparison.from)} – ${formatDateShort(comparison.to)}`
        : 'No comparison period';

    return (
        <div className={`admin-gym-reports${loading ? ' is-loading' : ''}`}>
            <header className="agr-header">
                <div className="agr-header-titles">
                    <h1>Gym reports</h1>
                    <p>Members, memberships and churn risk for every gym on the platform.</p>
                </div>

                <div className="agr-header-actions">
                    <span className="agr-live" title={`Refreshes every ${REFRESH_MS / 1000} seconds`}>
                        <span className="agr-live-dot" aria-hidden="true" />
                        Live data
                    </span>

                    <label className="agr-control">
                        <CalendarDays size={14} aria-hidden="true" />
                        <span className="agr-sr">Date range</span>
                        <select
                            value={filters.range}
                            disabled={loading}
                            onChange={(event) => onChange({ range: event.target.value, page: 1 })}
                        >
                            {RANGES.map((range) => (
                                <option key={range.value} value={range.value}>{range.label}</option>
                            ))}
                        </select>
                    </label>

                    <label className="agr-control" title={comparisonNote}>
                        <GitCompareArrows size={14} aria-hidden="true" />
                        <span className="agr-sr">Comparison</span>
                        <select
                            value={filters.compare}
                            disabled={loading}
                            onChange={(event) => onChange({ compare: event.target.value })}
                        >
                            {COMPARISONS.map((option) => (
                                <option key={option.value} value={option.value}>Compare: {option.label}</option>
                            ))}
                        </select>
                    </label>

                    <button type="button" className="agr-control" onClick={() => setScheduleOpen(true)}>
                        <CalendarClock size={14} aria-hidden="true" />
                        Schedule report
                        {payload.schedules.length > 0 && (
                            <span className="agr-control-count">{payload.schedules.length}</span>
                        )}
                    </button>

                    <a className="agr-primary-btn" href={exportHref}>
                        <Download size={14} aria-hidden="true" />
                        Export report
                    </a>

                    <a className="agr-ghost-btn" href={payload.urls.reports}>
                        <ChevronLeft size={14} aria-hidden="true" />
                        Back to reports
                    </a>
                </div>
            </header>

            <FiltersBar
                filters={filters}
                options={options}
                loading={loading}
                onChange={onChange}
                onReset={() => load({ ...DEFAULTS })}
            />

            {error && <div className="agr-card agr-error" role="alert">{error}</div>}

            <div className="agr-kpi-grid">
                {payload.kpis.map((kpi) => (
                    <KpiCard key={kpi.key} kpi={kpi} palette={palette} />
                ))}
            </div>

            <div className="agr-row-upper">
                <GrowthChart growth={payload.growth} palette={palette} reportsHref={payload.urls.reports} />
                <HealthDonut health={payload.health} palette={palette} />
            </div>

            <div className="agr-row-lower">
                <MembershipActivity
                    activity={payload.membershipActivity}
                    palette={palette}
                    reportsHref={payload.urls.reports}
                />
                <TopRegions
                    regions={payload.topRegions}
                    onViewAll={() => tableRef.current?.scrollIntoView({ behavior: 'smooth', block: 'start' })}
                />
            </div>

            <div ref={tableRef}>
                <GymTable
                    table={payload.table}
                    filters={filters}
                    statuses={options.statuses}
                    loading={loading}
                    onChange={onChange}
                    generatedAt={payload.generatedAt}
                />
            </div>

            {scheduleOpen && (
                <ScheduleModal
                    schedules={payload.schedules}
                    filters={filters}
                    filterSummary={payload.filterSummary}
                    storeUrl={payload.urls.schedules}
                    onClose={() => setScheduleOpen(false)}
                    onSchedulesChange={(schedules) => setPayload((current) => ({ ...current, schedules }))}
                />
            )}
        </div>
    );
}
