import React, { useEffect, useMemo, useState } from 'react';
import { CalendarDays, Filter, Moon, RefreshCw, ShieldCheck, Sparkles, Sun } from 'lucide-react';
import AdminNodeSelector from '../../components/super-admin/AdminNodeSelector';
import BillingSnapshotPanel from '../../components/super-admin/BillingSnapshotPanel';
import DashboardFiltersDrawer from '../../components/super-admin/DashboardFiltersDrawer';
import DashboardKpiCard from '../../components/super-admin/DashboardKpiCard';
import DashboardSearch from '../../components/super-admin/DashboardSearch';
import HeaderQuickActions from '../../components/super-admin/HeaderQuickActions';
import LanguageSelector from '../../components/super-admin/LanguageSelector';
import NotificationsDropdown from '../../components/super-admin/NotificationsDropdown';
import PlatformGrowthChart from '../../components/super-admin/PlatformGrowthChart';
import PlatformHealthPanel from '../../components/super-admin/PlatformHealthPanel';
import ProfileDropdown from '../../components/super-admin/ProfileDropdown';
import QuickActionsPanel from '../../components/super-admin/QuickActionsPanel';
import RecentActivityPanel from '../../components/super-admin/RecentActivityPanel';
import RecentGymsTable from '../../components/super-admin/RecentGymsTable';
import SupportTicketsPanel from '../../components/super-admin/SupportTicketsPanel';
import TopGymsPanel from '../../components/super-admin/TopGymsPanel';
import { fetchAdminNodes, resolveApi } from '../../services/superAdminDashboardApi';
import { useAdminNotifications } from '../../hooks/useAdminNotifications';
import { useDashboardFilters } from '../../hooks/useDashboardFilters';
import { useGlobalSearch } from '../../hooks/useGlobalSearch';
import { useSuperAdminDashboard } from '../../hooks/useSuperAdminDashboard';
import { useThemePreference } from '../../hooks/useThemePreference';

const kpiOrder = ['totalGyms', 'totalMembers', 'activeMemberships', 'monthlyRevenue', 'churnRate'];

const formatRange = (filters) => {
    if (!filters.from || !filters.to) {
        return 'Last 30 days';
    }

    const formatter = new Intl.DateTimeFormat('en-GB', { day: 'numeric', month: 'short', year: 'numeric' });

    return `${formatter.format(new Date(filters.from))} - ${formatter.format(new Date(filters.to))}`;
};

export default function SuperAdminDashboard({ bootstrap = {} }) {
    const api = useMemo(() => resolveApi(bootstrap.api), [bootstrap.api]);
    const { filters, setFilters, resetFilters, setDatePreset } = useDashboardFilters(bootstrap.defaults);
    const dashboard = useSuperAdminDashboard(api, filters);
    const search = useGlobalSearch(api);
    const notifications = useAdminNotifications(api);
    const theme = useThemePreference(bootstrap.themeStorageKey);
    const [filtersOpen, setFiltersOpen] = useState(false);
    const [nodes, setNodes] = useState([]);

    useEffect(() => {
        const controller = new AbortController();
        fetchAdminNodes(api, controller.signal)
            .then((payload) => setNodes(Array.isArray(payload?.nodes) ? payload.nodes : []))
            .catch(() => setNodes([{ id: null, name: 'Global (All Gyms)' }]));

        return () => controller.abort();
    }, [api]);

    const data = dashboard.data;
    const loading = dashboard.isLoading;
    const isRefetching = dashboard.isRefetching;

    return (
        <div className="admin-dashboard-react" data-refetching={isRefetching ? 'true' : 'false'}>
            <div className="ad-appbar">
                <DashboardSearch search={search} />
                <div className="ad-appbar-actions">
                    <HeaderQuickActions api={api} filters={filters} canExport={data?.permissions?.export_reports !== false} />
                    <NotificationsDropdown notifications={notifications} />
                    <button type="button" className="ad-icon-button" onClick={theme.toggleTheme} aria-label="Toggle theme">
                        {theme.theme === 'dark' ? <Sun size={18} aria-hidden="true" /> : <Moon size={18} aria-hidden="true" />}
                    </button>
                    <LanguageSelector
                        locale={bootstrap.locale}
                        languages={bootstrap.languages}
                        localeUpdateUrl={bootstrap.localeUpdateUrl}
                    />
                    <ProfileDropdown user={bootstrap.user} />
                </div>
            </div>

            <header className="ad-page-header">
                <div className="ad-page-heading">
                    <div className="ad-platform-pill">
                        <Sparkles size={14} aria-hidden="true" />
                        Global platform view
                    </div>
                    <div className="ad-title-row">
                        <h1>Super Admin Dashboard</h1>
                        <span aria-label="Verified platform"><ShieldCheck size={20} /></span>
                    </div>
                    <p>Real-time overview of your gym network, revenue, support, and platform health.</p>
                    <AdminNodeSelector
                        api={api}
                        value={filters.node_id}
                        onChange={(nodeId) => setFilters({ node_id: nodeId })}
                        compact
                    />
                </div>
                <div className="ad-header-actions">
                    <button type="button" className="ad-shell-button" onClick={() => setFiltersOpen(true)}>
                        <CalendarDays size={17} aria-hidden="true" />
                        <span>{formatRange(filters)}</span>
                    </button>
                    <button type="button" className="ad-shell-button" onClick={() => setFiltersOpen(true)}>
                        <Filter size={17} aria-hidden="true" />
                        <span>Filters</span>
                    </button>
                    <button type="button" className="ad-shell-button" onClick={dashboard.refresh} aria-busy={isRefetching}>
                        <RefreshCw className={isRefetching ? 'is-spinning' : ''} size={17} aria-hidden="true" />
                        <span>Refresh</span>
                    </button>
                </div>
            </header>

            {dashboard.isError && (
                <div className="ad-error-banner" role="alert">
                    <strong>Dashboard data could not be loaded.</strong>
                    <span>{dashboard.error?.message ?? 'Please try again.'}</span>
                    <button type="button" onClick={dashboard.refresh}>Retry</button>
                </div>
            )}

            <section className="ad-metric-grid" aria-label="Platform metrics">
                {kpiOrder.map((key) => (
                    <DashboardKpiCard metricKey={key} kpi={data?.kpis?.[key]} loading={loading} key={key} />
                ))}
            </section>

            <section className="ad-dashboard-grid" aria-label="Dashboard panels">
                <div className="ad-grid-growth">
                    <PlatformGrowthChart
                        data={data?.growthChart}
                        loading={loading}
                        onDatePresetChange={(preset) => {
                            if (preset === 'custom') {
                                setFiltersOpen(true);
                            } else {
                                setDatePreset(preset);
                            }
                        }}
                    />
                </div>
                <div className="ad-grid-gyms">
                    <RecentGymsTable gyms={data?.recentGyms ?? []} loading={loading} />
                </div>
                <div className="ad-grid-health">
                    <PlatformHealthPanel data={data?.platformHealth} loading={loading} />
                </div>
                <div className="ad-grid-billing">
                    <BillingSnapshotPanel
                        data={data?.billingSnapshot}
                        loading={loading}
                        error={dashboard.isError && !data?.billingSnapshot ? dashboard.error : null}
                        onRetry={dashboard.refresh}
                    />
                </div>
                <div className="ad-grid-activity">
                    <RecentActivityPanel activities={data?.recentActivity ?? []} loading={loading} />
                </div>
                <div className="ad-grid-top-gyms">
                    <TopGymsPanel initialGyms={data?.topGyms ?? []} filters={filters} api={api} loading={loading} />
                </div>
                <div className="ad-grid-support">
                    <SupportTicketsPanel data={data?.supportTickets} loading={loading} />
                </div>
            </section>

            <div className="ad-grid-quick-actions">
                <QuickActionsPanel
                    actions={data?.quickActions ?? []}
                    permissions={data?.permissions ?? {}}
                    loading={loading}
                />
            </div>

            <DashboardFiltersDrawer
                isOpen={filtersOpen}
                filters={filters}
                filterOptions={data?.filterOptions ?? {}}
                nodes={nodes}
                onApply={setFilters}
                onReset={resetFilters}
                onClose={() => setFiltersOpen(false)}
            />
        </div>
    );
}
