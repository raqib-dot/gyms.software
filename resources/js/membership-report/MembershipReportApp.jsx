import React, { useCallback, useEffect, useRef, useState } from 'react';
import { AlertCircle, CheckCircle2, Users } from 'lucide-react';
import useThemeMode from '../admin-system-reports/hooks/useThemeMode';
import { chartPalette } from '../reports-overview/helpers';
import ScheduleModal from '../reports-overview/components/ScheduleModal';
import Toolbar from './components/Toolbar';
import Kpis from './components/Kpis';
import {
    GrowthCard, InsightsCard, PlanDonutCard, PlanRevenueCard, StatusCard,
} from './components/charts';
import StatTiles from './components/StatTiles';
import {
    ActivityCard, ExpiringCard, MixCard, PlanTableCard, RenewalsCard,
} from './components/BottomRow';

/**
 * The membership report page (/reports/memberships). The payload arrives
 * with the blade view; every filter change fetches a fresh one from
 * /reports/memberships/data so the widgets always show live rows.
 */
export default function MembershipReportApp({ initialPayload }) {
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
        if (filters.plan) {
            params.plan = String(filters.plan);
        }
        if (filters.status) {
            params.status = filters.status;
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
            <div className="reports-overview membership-report">
                <section className="ro-card">
                    <h1 className="ro-card-title">Membership Report</h1>
                    <p className="ro-card-sub">The page data failed to load. Refresh to try again.</p>
                </section>
            </div>
        );
    }

    const symbol = payload.meta.currency_symbol;
    const compareLabel = payload.filters.compare_label;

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

    const applyFilters = (draft) => {
        const params = { preset: draft.preset };
        if (draft.preset === 'custom') {
            params.from = draft.from;
            params.to = draft.to;
        }
        if (draft.plan) {
            params.plan = String(draft.plan);
        }
        if (draft.status) {
            params.status = draft.status;
        }
        load(params);
    };

    return (
        <div className="reports-overview membership-report">
            <header className="ro-head mr-head">
                <span className="ro-head-icon" aria-hidden="true">
                    <Users size={19} />
                </span>
                <div>
                    <h1>{payload.meta.title}</h1>
                    <p className="ro-page-sub">{payload.meta.subtitle}</p>
                </div>
                <span className="mr-generated">{payload.meta.generated_label}</span>
            </header>

            <Toolbar
                filters={payload.filters}
                onApply={applyFilters}
                exportCsvUrl={withFilters(payload.routes.export_csv)}
                exportPdfUrl={withFilters(payload.routes.export_pdf)}
                onSchedule={() => setScheduleOpen(true)}
            />

            <div className={`ro-body${loading ? ' is-loading' : ''}`} aria-busy={loading}>
                <Kpis kpis={payload.kpis} symbol={symbol} compareLabel={compareLabel} />

                <div className="mr-mid">
                    <GrowthCard growth={payload.growth} palette={palette} />
                    <StatusCard
                        breakdown={payload.status_breakdown}
                        palette={palette}
                        reportUrl={payload.routes.memberships_index}
                    />
                </div>

                <div className="mr-cards3">
                    <PlanDonutCard plans={payload.plans} palette={palette} reportUrl={payload.routes.memberships_index} />
                    <PlanRevenueCard plans={payload.plans} symbol={symbol} palette={palette} />
                    <InsightsCard insights={payload.insights} />
                </div>

                <StatTiles stats={payload.stats} symbol={symbol} compareLabel={compareLabel} />

                <div className="mr-bottom">
                    <PlanTableCard
                        plans={payload.plans}
                        symbol={symbol}
                        palette={palette}
                        reportUrl={payload.routes.memberships_index}
                    />
                    <RenewalsCard renewals={payload.upcoming_renewals} symbol={symbol} indexUrl={payload.routes.memberships_index} />
                    <ExpiringCard expiring={payload.expiring_soon} indexUrl={payload.routes.memberships_index} />
                </div>

                <div className="mr-end">
                    <MixCard mix={payload.mix} palette={palette} />
                    <ActivityCard
                        activity={payload.activity}
                        onManageSchedules={() => setScheduleOpen(true)}
                        onToggleSchedule={(schedule) => scheduleAction(schedule.urls.toggle, 'PUT')}
                        onDeleteSchedule={(schedule) => {
                            if (window.confirm(`Delete "${schedule.name}"? It will stop being emailed.`)) {
                                scheduleAction(schedule.urls.destroy, 'DELETE');
                            }
                        }}
                    />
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
