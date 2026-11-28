import React, { useCallback, useEffect, useRef, useState } from 'react';
import { AlertCircle, CheckCircle2, Dumbbell, RefreshCw } from 'lucide-react';
import useThemeMode from '../admin-system-reports/hooks/useThemeMode';
import { chartPalette } from '../reports-overview/helpers';
import ScheduleModal from '../reports-overview/components/ScheduleModal';
import Toolbar from './components/Toolbar';
import Kpis from './components/Kpis';
import { CapacityHeatmapCard, OverTimeCard, StatusDonutCard } from './components/charts';
import PopularClassesCard from './components/PopularClasses';
import { ClassTableCard, InstructorsCard } from './components/Tables';
import { ExportsCard, InsightsCard, SchedulesCard, UpcomingCard } from './components/Rail';

/**
 * The classes report page (/reports/classes). The payload arrives with the
 * blade view; every filter change fetches a fresh one from
 * /reports/classes/data so the widgets always show live rows.
 */
export default function ClassesReportApp({ initialPayload }) {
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
        if (filters.category) {
            params.category = filters.category;
        }
        if (filters.instructor) {
            params.instructor = filters.instructor;
        }
        if (filters.location) {
            params.location = filters.location;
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
            <div className="reports-overview membership-report classes-report">
                <section className="ro-card">
                    <h1 className="ro-card-title">Classes Report</h1>
                    <p className="ro-card-sub">The page data failed to load. Refresh to try again.</p>
                </section>
            </div>
        );
    }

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
        if (draft.category) {
            params.category = draft.category;
        }
        if (draft.instructor) {
            params.instructor = draft.instructor;
        }
        if (draft.location) {
            params.location = draft.location;
        }
        load(params);
    };

    return (
        <div className="reports-overview membership-report classes-report">
            <header className="ro-head mr-head">
                <span className="ro-head-icon" aria-hidden="true">
                    <Dumbbell size={19} />
                </span>
                <div>
                    <h1>{payload.meta.title}</h1>
                    <p className="ro-page-sub">{payload.meta.subtitle}</p>
                </div>
                <span className="mr-generated cr-generated">
                    {payload.meta.generated_label}
                    <button
                        type="button"
                        className="ro-icon-button"
                        title="Refresh the data"
                        aria-label="Refresh the data"
                        onClick={() => load(currentParams())}
                    >
                        <RefreshCw size={14} className={loading ? 'animate-spin' : undefined} />
                    </button>
                </span>
            </header>

            <Toolbar
                filters={payload.filters}
                onApply={applyFilters}
                exportCsvUrl={withFilters(payload.routes.export_csv)}
                exportPdfUrl={withFilters(payload.routes.export_pdf)}
                onSchedule={() => setScheduleOpen(true)}
            />

            <div className={`ro-body${loading ? ' is-loading' : ''}`} aria-busy={loading}>
                <Kpis kpis={payload.kpis} compareLabel={compareLabel} palette={palette} />

                <div className="cr-row-charts">
                    <OverTimeCard overTime={payload.over_time} palette={palette} />
                    <CapacityHeatmapCard heatmap={payload.heatmap} palette={palette} />
                    <InsightsCard insights={payload.insights} />
                </div>

                <div className="cr-row-mid">
                    <StatusDonutCard donut={payload.status_donut} palette={palette} />
                    <PopularClassesCard
                        classes={payload.popular_classes}
                        palette={palette}
                        allClassesUrl={payload.routes.classes_index}
                    />
                    <UpcomingCard upcoming={payload.upcoming} scheduleUrl={payload.routes.classes_schedule} />
                </div>

                <div className="cr-row-tables">
                    <InstructorsCard
                        instructors={payload.instructors}
                        palette={palette}
                        trainersUrl={payload.routes.trainers_index}
                    />
                    <ClassTableCard classes={payload.class_table} allClassesUrl={payload.routes.classes_index} />
                </div>

                <div className="cr-row-activity">
                    <ExportsCard exports={payload.activity.exports} />
                    <SchedulesCard
                        schedules={payload.activity.schedules}
                        onManageSchedules={() => setScheduleOpen(true)}
                        onToggleSchedule={(schedule) => scheduleAction(schedule.urls.toggle, 'PUT')}
                        onDeleteSchedule={(schedule) => {
                            if (window.confirm(`Delete "${schedule.name}"? It will stop being emailed.`)) {
                                scheduleAction(schedule.urls.destroy, 'DELETE');
                            }
                        }}
                    />
                </div>

                <p className="cr-tz-note">{payload.meta.timezone_note}</p>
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
