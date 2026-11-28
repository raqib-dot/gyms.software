import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { CalendarDays, ChevronDown, Download, Info, RefreshCw } from 'lucide-react';
import useThemeMode, { chartPalette } from './hooks/useThemeMode';
import { formatDate } from './formatters';
import KpiCard from './components/KpiCard';
import QuickAccess from './components/QuickAccess';
import OverviewChart from './components/OverviewChart';
import TopGyms from './components/TopGyms';
import ReportsSummary from './components/ReportsSummary';
import AlertsPanel from './components/AlertsPanel';
import RevenueOverview from './components/RevenueOverview';
import SystemHealth from './components/SystemHealth';

const REFRESH_INTERVAL_MS = 5 * 60 * 1000;

const toDateString = (date) => date.toISOString().slice(0, 10);

const presets = [
    { key: 'last_7', label: 'Last 7 days', days: 7 },
    { key: 'last_30', label: 'Last 30 days', days: 30 },
    { key: 'last_90', label: 'Last 90 days', days: 90 },
];

const presetRange = (days) => {
    const to = new Date();
    const from = new Date();
    from.setDate(from.getDate() - (days - 1));
    return { from: toDateString(from), to: toDateString(to) };
};

const buildQuery = (filters) => {
    const query = new URLSearchParams();
    Object.entries(filters).forEach(([key, value]) => {
        if (value != null && value !== '') {
            query.set(key, String(value));
        }
    });
    return query.toString();
};

function DateRangeControl({ filters, onApply }) {
    const [open, setOpen] = useState(false);
    const [customFrom, setCustomFrom] = useState(filters.from);
    const [customTo, setCustomTo] = useState(filters.to);
    const containerRef = useRef(null);

    useEffect(() => {
        setCustomFrom(filters.from);
        setCustomTo(filters.to);
    }, [filters.from, filters.to]);

    useEffect(() => {
        if (!open) {
            return undefined;
        }
        const onClickOutside = (event) => {
            if (containerRef.current && !containerRef.current.contains(event.target)) {
                setOpen(false);
            }
        };
        document.addEventListener('mousedown', onClickOutside);
        return () => document.removeEventListener('mousedown', onClickOutside);
    }, [open]);

    const activePreset = presets.find((preset) => {
        const range = presetRange(preset.days);
        return range.from === filters.from && range.to === filters.to;
    });

    return (
        <div className="asr-daterange" ref={containerRef}>
            <button type="button" className="asr-control" onClick={() => setOpen((value) => !value)} aria-expanded={open}>
                <CalendarDays size={15} aria-hidden="true" />
                {formatDate(filters.from)} – {formatDate(filters.to)}
                <ChevronDown size={14} className="asr-caret" aria-hidden="true" />
            </button>
            {open && (
                <div className="asr-popover">
                    <ul className="asr-popover-presets">
                        {presets.map((preset) => (
                            <li key={preset.key}>
                                <button
                                    type="button"
                                    className={activePreset?.key === preset.key ? 'is-active' : ''}
                                    onClick={() => {
                                        onApply(presetRange(preset.days));
                                        setOpen(false);
                                    }}
                                >
                                    {preset.label}
                                </button>
                            </li>
                        ))}
                    </ul>
                    <div className="asr-popover-custom">
                        <label>
                            From
                            <input type="date" value={customFrom} max={customTo} onChange={(e) => setCustomFrom(e.target.value)} />
                        </label>
                        <label>
                            To
                            <input type="date" value={customTo} min={customFrom} onChange={(e) => setCustomTo(e.target.value)} />
                        </label>
                        <button
                            type="button"
                            className="asr-popover-apply"
                            onClick={() => {
                                if (customFrom && customTo) {
                                    onApply({ from: customFrom, to: customTo });
                                    setOpen(false);
                                }
                            }}
                        >
                            Apply
                        </button>
                    </div>
                </div>
            )}
        </div>
    );
}

export default function SystemReportsApp({ initialPayload }) {
    const [payload, setPayload] = useState(initialPayload);
    const [refreshing, setRefreshing] = useState(false);
    const [error, setError] = useState(null);
    const abortRef = useRef(null);
    const mode = useThemeMode();
    const palette = useMemo(() => chartPalette(mode), [mode]);

    const filters = payload?.filters ?? { from: '', to: '', granularity: 'daily', revenue_month: 'this_month' };
    const dataUrl = payload?.urls?.data;

    const load = useCallback(async (nextFilters) => {
        if (!dataUrl) {
            return;
        }
        abortRef.current?.abort();
        const controller = new AbortController();
        abortRef.current = controller;
        setRefreshing(true);
        setError(null);

        try {
            const response = await fetch(`${dataUrl}?${buildQuery(nextFilters)}`, {
                headers: { Accept: 'application/json' },
                signal: controller.signal,
            });
            if (!response.ok) {
                throw new Error(`HTTP ${response.status}`);
            }
            setPayload(await response.json());
        } catch (fetchError) {
            if (fetchError.name !== 'AbortError') {
                console.error('System reports refresh failed.', fetchError);
                setError('Could not refresh the report data. Showing the last loaded figures.');
            }
        } finally {
            if (abortRef.current === controller) {
                setRefreshing(false);
            }
        }
    }, [dataUrl]);

    const filtersRef = useRef(filters);
    filtersRef.current = filters;

    useEffect(() => {
        const timer = setInterval(() => load(filtersRef.current), REFRESH_INTERVAL_MS);
        return () => clearInterval(timer);
    }, [load]);

    if (!payload) {
        return (
            <div className="admin-system-reports">
                <div className="asr-card">
                    <h1 className="asr-card-title">System Reports</h1>
                    <p className="asr-card-sub">The report data could not be loaded. Refresh the page to try again.</p>
                </div>
            </div>
        );
    }

    const applyFilters = (changes) => load({ ...filtersRef.current, ...changes });
    const exportHref = `${payload.urls.export}?${buildQuery(filters)}`;

    return (
        <div className={`admin-system-reports${refreshing ? ' is-refreshing' : ''}`}>
            <header className="asr-header">
                <div className="asr-header-titles">
                    <h1>
                        System Reports
                        <Info size={16} aria-hidden="true" />
                    </h1>
                    <p className="asr-header-sub">Overview of platform performance, usage and system health.</p>
                </div>
                <div className="asr-header-actions">
                    <DateRangeControl filters={filters} onApply={applyFilters} />
                    <span className="asr-control asr-compare" title="Comparison window for the change figures">
                        Compare: {formatDate(payload.comparison.from)} – {formatDate(payload.comparison.to)}
                    </span>
                    <a className="asr-export-btn" href={exportHref}>
                        <Download size={15} aria-hidden="true" />
                        Export Report
                    </a>
                </div>
            </header>

            {error && (
                <div className="asr-card" role="alert" style={{ padding: '12px 16px', color: 'var(--asr-warn)', fontSize: 13 }}>
                    {error}
                </div>
            )}

            <div className="asr-kpi-grid">
                {payload.kpis.map((kpi) => (
                    <KpiCard
                        key={kpi.key}
                        kpi={kpi}
                        currency={payload.currency}
                        otherCurrencies={payload.otherCurrencies}
                        palette={palette}
                    />
                ))}
            </div>

            <QuickAccess items={payload.quickAccess} />

            <div className="asr-row-middle">
                <OverviewChart
                    overview={payload.overview}
                    granularity={filters.granularity}
                    onGranularityChange={(granularity) => applyFilters({ granularity })}
                    currency={payload.currency}
                    palette={palette}
                />
                <TopGyms
                    gyms={payload.topGyms}
                    gymsReportHref={payload.quickAccess.find((item) => item.key === 'gyms')?.href}
                />
                <ReportsSummary summary={payload.reportsSummary} palette={palette} />
            </div>

            <div className="asr-row-bottom">
                <AlertsPanel
                    alerts={payload.alerts}
                    serversHref={payload.quickAccess.find((item) => item.key === 'servers')?.href}
                />
                <RevenueOverview
                    revenue={payload.revenueOverview}
                    currency={payload.currency}
                    otherCurrencies={payload.otherCurrencies}
                    palette={palette}
                    onMonthChange={(month) => applyFilters({ revenue_month: month })}
                />
                <SystemHealth health={payload.systemHealth} />
            </div>

            <footer className="asr-footer">
                <p>All times shown in {payload.timezone}</p>
                <p>
                    <RefreshCw size={12} aria-hidden="true" />
                    Reports auto-refresh every 5 minutes
                </p>
            </footer>
        </div>
    );
}
