import React, { useCallback, useMemo, useRef, useState } from 'react';
import { ChartColumnIncreasing, ChevronDown, ChevronLeft, Download, FileText, Printer } from 'lucide-react';
import useThemeMode, { chartPalette } from './hooks/useThemeMode';
import { formatDateShort } from './formatters';
import FiltersBar from './components/FiltersBar';
import KpiCard from './components/KpiCard';
import TrendChart from './components/TrendChart';
import RevenueByGym from './components/RevenueByGym';
import BreakdownDonut from './components/BreakdownDonut';
import RecentActivity from './components/RecentActivity';
import GymTable from './components/GymTable';

const buildQuery = (filters) => {
    const query = new URLSearchParams();
    Object.entries(filters).forEach(([key, value]) => {
        if (value != null && value !== '') {
            query.set(key, String(value));
        }
    });
    return query.toString();
};

function DownloadMenu({ exportHref }) {
    const [open, setOpen] = useState(false);
    const containerRef = useRef(null);

    const onBlur = (event) => {
        if (!containerRef.current?.contains(event.relatedTarget)) {
            setOpen(false);
        }
    };

    return (
        <div className="arr-download" ref={containerRef} onBlur={onBlur}>
            <button type="button" className="arr-ghost-btn" onClick={() => setOpen((value) => !value)} aria-expanded={open}>
                <Download size={14} aria-hidden="true" />
                Download
                <ChevronDown size={13} aria-hidden="true" />
            </button>
            {open && (
                <div className="arr-menu">
                    <a href={exportHref} onClick={() => setOpen(false)}>
                        <FileText size={13} aria-hidden="true" />
                        CSV report
                    </a>
                    <button
                        type="button"
                        onClick={() => {
                            setOpen(false);
                            window.print();
                        }}
                    >
                        <Printer size={13} aria-hidden="true" />
                        Print
                    </button>
                </div>
            )}
        </div>
    );
}

export default function RevenueReportsApp({ initialPayload }) {
    const [payload, setPayload] = useState(initialPayload);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState(null);
    const abortRef = useRef(null);
    const tableRef = useRef(null);
    const mode = useThemeMode();
    const palette = useMemo(() => chartPalette(mode), [mode]);

    const dataUrl = payload?.urls?.data;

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
                console.error('Revenue reports refresh failed.', fetchError);
                setError('Could not refresh the report data. Showing the last loaded figures.');
            }
        } finally {
            if (abortRef.current === controller) {
                setLoading(false);
            }
        }
    }, [dataUrl]);

    if (!payload) {
        return (
            <div className="admin-revenue-reports">
                <div className="arr-card arr-panel">
                    <h2>Revenue Reports</h2>
                    <p className="arr-empty">The report data could not be loaded. Refresh the page to try again.</p>
                </div>
            </div>
        );
    }

    const { filters, comparison } = payload;
    const exportHref = `${payload.urls.export}?${buildQuery(filters)}`;

    const comparisonLabel = filters.compare === 'previous_year' ? 'vs same period last year' : 'vs previous period';
    const comparisonRangeLabel = comparison
        ? `vs ${formatDateShort(comparison.from)} – ${formatDateShort(comparison.to)}`
        : comparisonLabel;

    return (
        <div className={`admin-revenue-reports${loading ? ' is-loading' : ''}`}>
            <header className="arr-header">
                <div className="arr-header-titles">
                    <span className="arr-header-icon" aria-hidden="true">
                        <ChartColumnIncreasing size={22} />
                    </span>
                    <div>
                        <h1>Revenue Reports</h1>
                        <p>Revenue across all gyms for the selected period.</p>
                    </div>
                </div>
                <div className="arr-header-actions">
                    <DownloadMenu exportHref={exportHref} />
                    <a className="arr-ghost-btn" href={payload.urls.reports}>
                        <ChevronLeft size={14} aria-hidden="true" />
                        Back to reports
                    </a>
                </div>
            </header>

            <FiltersBar
                filters={filters}
                currencies={payload.currencies}
                loading={loading}
                onApply={(next) => load(next)}
                onReset={() => load({})}
            />

            {error && (
                <div className="arr-card arr-panel arr-error" role="alert">{error}</div>
            )}

            <div className="arr-kpi-grid">
                {payload.kpis.map((kpi) => (
                    <KpiCard
                        key={kpi.key}
                        kpi={kpi}
                        currency={payload.currency}
                        comparisonLabel={kpi.key === 'totalRevenue' ? comparisonRangeLabel : comparisonLabel}
                    />
                ))}
            </div>

            <div className="arr-row-charts">
                <TrendChart trend={payload.trend} filters={filters} palette={palette} currency={payload.currency} />
                <RevenueByGym
                    gyms={payload.gyms}
                    currency={payload.currency}
                    onViewAll={() => tableRef.current?.scrollIntoView({ behavior: 'smooth', block: 'start' })}
                />
            </div>

            <div className="arr-row-lower">
                <div className="arr-col-left">
                    <BreakdownDonut breakdown={payload.breakdown} palette={palette} currency={payload.currency} />
                    <RecentActivity items={payload.recentActivity} currency={payload.currency} />
                </div>
                <div className="arr-col-right" ref={tableRef}>
                    <GymTable
                        gyms={payload.gyms}
                        currency={payload.currency}
                        hasComparison={comparison != null}
                        gymBaseUrl={payload.urls.gymBase}
                    />
                </div>
            </div>
        </div>
    );
}
