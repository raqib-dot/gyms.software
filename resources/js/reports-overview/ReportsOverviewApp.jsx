import React, { useCallback, useEffect, useRef, useState } from 'react';
import {
    AlertCircle, BarChart3, CalendarCheck, CheckCircle2, RefreshCw,
    TrendingUp, UserCheck, Users, Zap,
} from 'lucide-react';
import useThemeMode from '../admin-system-reports/hooks/useThemeMode';
import { chartPalette, formatKpiValue } from './helpers';
import Toolbar from './components/Toolbar';
import { CheckinsCard, RevenueTrendCard } from './components/charts';
import Highlights, { Delta } from './components/Highlights';
import {
    ActivityCard, MembershipBreakdownCard, PeakHoursCard, TopClassesCard,
} from './components/BottomRow';
import ScheduleModal from './components/ScheduleModal';

/* Which section of the "All Report Types" filter each KPI belongs to. */
const KPI_SECTIONS = {
    revenue: 'revenue',
    check_ins: 'attendance',
    active_memberships: 'memberships',
    class_bookings: 'classes',
    attendance_rate: 'classes',
    renewals_due: 'memberships',
};

const KPI_STYLE = {
    revenue: { tone: 'is-green' },
    check_ins: { tone: 'is-blue', icon: UserCheck },
    active_memberships: { tone: 'is-purple', icon: Users },
    class_bookings: { tone: 'is-amber', icon: CalendarCheck },
    attendance_rate: { tone: 'is-teal', icon: TrendingUp },
    renewals_due: { tone: 'is-pink', icon: RefreshCw },
};

function KpiTile({ kpi, symbol, compareLabel }) {
    const style = KPI_STYLE[kpi.key] ?? { tone: 'is-blue', icon: Users };
    const Icon = style.icon;

    return (
        <section className="ro-card ro-kpi">
            <div className="ro-kpi-head">
                <span className="ro-kpi-label">{kpi.label}</span>
                <span className={`ro-kpi-icon ${style.tone}`} aria-hidden="true">
                    {Icon ? <Icon size={15} /> : symbol.trim()}
                </span>
            </div>
            <div className="ro-kpi-value">{formatKpiValue(kpi, symbol)}</div>
            <div className="ro-kpi-delta">
                <Delta delta={kpi.delta} compareLabel={compareLabel} />
            </div>
        </section>
    );
}

function QuickReports({ reports }) {
    return (
        <section className="ro-card">
            <div className="ro-quick-head">
                <span className="ro-quick-head-icon" aria-hidden="true">
                    <Zap size={16} />
                </span>
                <div>
                    <h2 className="ro-card-title">Quick Reports</h2>
                    <p className="ro-card-sub">Run the most commonly used reports with a single click.</p>
                </div>
            </div>
            <div className="ro-quick-grid">
                {reports.map((report) => (
                    <a key={report.key} className="ro-quick-tile" href={report.href}>
                        <span className={`ro-quick-icon is-${report.tone}`} aria-hidden="true">
                            <BarChart3 size={16} />
                        </span>
                        <span>
                            <h3>{report.title}</h3>
                            <p>{report.sub}</p>
                        </span>
                    </a>
                ))}
            </div>
        </section>
    );
}

export default function ReportsOverviewApp({ initialPayload }) {
    const [payload, setPayload] = useState(initialPayload);
    const [section, setSection] = useState('all');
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
        if (filters.trainer) {
            params.trainer = String(filters.trainer);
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
            <div className="reports-overview">
                <section className="ro-card">
                    <h1 className="ro-card-title">Reports & Analytics</h1>
                    <p className="ro-card-sub">The page data failed to load. Refresh to try again.</p>
                </section>
            </div>
        );
    }

    const filters = payload.filters;
    const symbol = payload.meta.currency_symbol;
    const compareLabel = filters.compare_label;

    const visible = {
        revenue: section === 'all' || section === 'revenue',
        attendance: section === 'all' || section === 'attendance',
        memberships: section === 'all' || section === 'memberships',
        classes: section === 'all' || section === 'classes',
    };

    const kpis = payload.kpis.filter((kpi) => visible[KPI_SECTIONS[kpi.key] ?? 'revenue']);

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
        <div className="reports-overview">
            <header className="ro-head">
                <span className="ro-head-icon" aria-hidden="true">
                    <BarChart3 size={19} />
                </span>
                <div>
                    <h1>{payload.meta.title}</h1>
                    <p className="ro-page-sub">{payload.meta.subtitle}</p>
                </div>
            </header>

            <Toolbar
                filters={filters}
                section={section}
                onSectionChange={setSection}
                onPreset={(preset) => {
                    const params = currentParams();
                    delete params.from;
                    delete params.to;
                    load({ ...params, preset });
                }}
                onCustomRange={(from, to) => load({ ...currentParams(), preset: 'custom', from, to })}
                onScopeChange={(location, trainer) => {
                    const params = currentParams();
                    delete params.location;
                    delete params.trainer;
                    if (location) {
                        params.location = location;
                    }
                    if (trainer) {
                        params.trainer = String(trainer);
                    }
                    load(params);
                }}
                exportCsvUrl={withFilters(payload.routes.export_csv)}
                exportPdfUrl={withFilters(payload.routes.export_pdf)}
                onSchedule={() => setScheduleOpen(true)}
            />

            <div className={`ro-body${loading ? ' is-loading' : ''}`} aria-busy={loading}>
                <div className="ro-kpis">
                    {kpis.map((kpi) => (
                        <KpiTile key={kpi.key} kpi={kpi} symbol={symbol} compareLabel={compareLabel} />
                    ))}
                </div>

                {(visible.revenue || visible.attendance) && (
                    <div className="ro-charts" style={!(visible.revenue && visible.attendance) ? { gridTemplateColumns: 'minmax(0, 1fr)' } : undefined}>
                        {visible.revenue && <RevenueTrendCard trend={payload.revenue_trend} symbol={symbol} palette={palette} />}
                        {visible.attendance && <CheckinsCard checkins={payload.checkins_by_day} palette={palette} />}
                    </div>
                )}

                <Highlights
                    highlights={payload.highlights}
                    compareLabel={compareLabel}
                    symbol={symbol}
                    palette={palette}
                    visible={visible}
                />

                <QuickReports reports={payload.quick_reports} />

                <div className="ro-bottom">
                    {visible.classes && (
                        <TopClassesCard classes={payload.top_classes} reportUrl={payload.routes.classes_report} />
                    )}
                    {visible.attendance && <PeakHoursCard peakHours={payload.peak_hours} palette={palette} />}
                    {visible.memberships && (
                        <MembershipBreakdownCard
                            breakdown={payload.membership_breakdown}
                            palette={palette}
                            reportUrl={payload.routes.memberships_report}
                        />
                    )}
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
