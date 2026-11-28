import React, { useCallback, useEffect, useRef, useState } from 'react';
import { AlertCircle, BarChart3, CheckCircle2 } from 'lucide-react';
import useThemeMode from '../admin-system-reports/hooks/useThemeMode';
import { chartPalette } from '../reports-overview/helpers';
import ScheduleModal from '../reports-overview/components/ScheduleModal';
import Toolbar from './components/Toolbar';
import Kpis from './components/Kpis';
import TrendChart from './components/TrendChart';
import Donuts from './components/Donuts';
import StatsRow from './components/StatsRow';
import BreakdownTable from './components/BreakdownTable';
import { ExportsCard, InsightsCard, SchedulesCard } from './components/SidePanels';

export default function RevenueReportApp({ initialPayload }) {
    const [payload, setPayload] = useState(initialPayload);
    const [loading, setLoading] = useState(false);
    const [scheduleOpen, setScheduleOpen] = useState(false);
    const [toast, setToast] = useState(null);
    const requestRef = useRef(0);
    const toastTimer = useRef(null);
    const mode = useThemeMode();
    const palette = chartPalette(mode);

    useEffect(() => () => clearTimeout(toastTimer.current), []);

    const showToast = useCallback((message, tone = 'ok') => {
        clearTimeout(toastTimer.current);
        setToast({ message, tone });
        toastTimer.current = setTimeout(() => setToast(null), 4500);
    }, []);

    const currentParams = useCallback(() => {
        const filters = payload.filters;
        const params = { preset: filters.preset };
        if (filters.preset === 'custom') {
            params.from = filters.from;
            params.to = filters.to;
        }
        if (filters.method) {
            params.method = filters.method;
        }
        if (filters.category) {
            params.category = filters.category;
        }
        if (filters.scope && filters.scope !== 'all') {
            params.scope = filters.scope;
        }
        if (filters.currency && filters.currency !== filters.options.currencies?.[0]?.value) {
            params.currency = filters.currency;
        }

        return params;
    }, [payload]);

    const load = useCallback(async (params) => {
        const query = new URLSearchParams(params);
        const id = ++requestRef.current;
        setLoading(true);

        try {
            const response = await fetch(`${payload.routes.data}?${query.toString()}`, {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
            });

            if (!response.ok) {
                throw new Error('The report data could not be loaded.');
            }

            const next = await response.json();

            if (id === requestRef.current) {
                setPayload(next);
                window.history.replaceState(null, '', `${window.location.pathname}?${query.toString()}`);
            }
        } catch (error) {
            if (id === requestRef.current) {
                showToast(error.message || 'The report data could not be loaded.', 'error');
            }
        } finally {
            if (id === requestRef.current) {
                setLoading(false);
            }
        }
    }, [payload, showToast]);

    if (!payload) {
        return (
            <div className="revenue-report reports-overview">
                <section className="ro-card">
                    <h1 className="ro-card-title">Revenue Report</h1>
                    <p className="ro-card-sub">The page data failed to load. Refresh to try again.</p>
                </section>
            </div>
        );
    }

    const filters = payload.filters;
    const symbol = payload.meta.currency_symbol;

    const applyDraft = (draft) => {
        const params = { preset: draft.preset };
        if (draft.preset === 'custom') {
            params.from = draft.from;
            params.to = draft.to;
        }
        if (draft.method) {
            params.method = draft.method;
        }
        if (draft.category) {
            params.category = draft.category;
        }
        if (draft.scope && draft.scope !== 'all') {
            params.scope = draft.scope;
        }
        if (draft.currency && draft.currency !== filters.options.currencies?.[0]?.value) {
            params.currency = draft.currency;
        }
        load(params);
    };

    const withFilters = (url) => {
        const params = new URLSearchParams(currentParams());

        return `${url}${url.includes('?') ? '&' : '?'}${params.toString()}`;
    };

    const scheduleAction = async (url, method) => {
        try {
            const response = await fetch(url, {
                method,
                headers: { Accept: 'application/json', 'X-CSRF-TOKEN': payload.csrf },
                credentials: 'same-origin',
            });
            const body = await response.json().catch(() => ({}));
            if (!response.ok) {
                throw new Error(body.message || 'That did not work. Try again.');
            }
            showToast(body.message || 'Done.');
            load(currentParams());
        } catch (error) {
            showToast(error.message || 'That did not work. Try again.', 'error');
        }
    };

    return (
        <div className="revenue-report reports-overview">
            <header className="rr-head">
                <span className="ro-head-icon" aria-hidden="true">
                    <BarChart3 size={19} />
                </span>
                <div>
                    <h1>{payload.meta.title}</h1>
                    <p className="ro-page-sub">{payload.meta.subtitle}</p>
                </div>
                <span className="rr-head-meta">{payload.meta.generated_label}</span>
            </header>

            <Toolbar
                filters={filters}
                onApply={applyDraft}
                exportCsvUrl={withFilters(payload.routes.export_csv)}
                exportPdfUrl={withFilters(payload.routes.export_pdf)}
                onSchedule={() => setScheduleOpen(true)}
            />

            <div className={`rr-body${loading ? ' is-loading' : ''}`} aria-busy={loading}>
                <Kpis kpis={payload.kpis} symbol={symbol} compareLabel={filters.compare_label} />

                <div className="rr-layout">
                    <div className="rr-main">
                        <TrendChart trend={payload.trend} symbol={symbol} palette={palette} />
                        <Donuts
                            method={payload.method_breakdown}
                            category={payload.category_breakdown}
                            source={payload.source_breakdown}
                            symbol={symbol}
                            palette={palette}
                            paymentsUrl={payload.routes.payments_index}
                        />
                        <StatsRow stats={payload.stats} symbol={symbol} />
                        <BreakdownTable rows={payload.breakdown_rows} symbol={symbol} />
                    </div>
                    <div className="rr-side">
                        <InsightsCard insights={payload.insights} />
                        <ExportsCard exports={payload.activity.exports} />
                        <SchedulesCard
                            schedules={payload.activity.schedules}
                            onSchedule={() => setScheduleOpen(true)}
                            onToggle={(schedule) => scheduleAction(schedule.urls.toggle, 'PUT')}
                            onDelete={(schedule) => {
                                if (window.confirm(`Delete "${schedule.name}"? It will stop being emailed.`)) {
                                    scheduleAction(schedule.urls.destroy, 'DELETE');
                                }
                            }}
                        />
                    </div>
                </div>
            </div>

            <ScheduleModal
                open={scheduleOpen}
                form={payload.schedule_form}
                storeUrl={payload.routes.schedules_store}
                csrf={payload.csrf}
                onClose={() => setScheduleOpen(false)}
                onSaved={(message) => {
                    setScheduleOpen(false);
                    showToast(message);
                    load(currentParams());
                }}
            />

            {toast && (
                <div className={`ro-toast${toast.tone === 'error' ? ' is-error' : ''}`} role="status">
                    {toast.tone === 'error'
                        ? <AlertCircle size={16} className="is-bad" />
                        : <CheckCircle2 size={16} className="is-ok" />}
                    {toast.message}
                </div>
            )}
        </div>
    );
}
