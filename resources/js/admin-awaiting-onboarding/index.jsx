import React, { useEffect, useMemo, useState } from 'react';
import { createRoot } from 'react-dom/client';
import {
    Activity,
    AlertTriangle,
    ArrowUpRight,
    Building2,
    CalendarDays,
    Check,
    CheckCircle2,
    ChevronDown,
    ChevronLeft,
    ChevronRight,
    Circle,
    CircleDashed,
    CreditCard,
    Download,
    Filter,
    Mail,
    MoreVertical,
    Plus,
    RefreshCw,
    Search,
    Send,
    SlidersHorizontal,
    Timer,
    Users,
    XCircle,
} from 'lucide-react';
import { MagicSsoModal } from '../admin-shared/MagicSsoModal.jsx';
import { useAwaitingOnboarding } from './hooks/useAwaitingOnboarding.js';
import '../../css/admin-awaiting-onboarding.css';

const THEME_KEY = 'gym-software-theme';
const LEGACY_THEME_KEY = 'theme';

const asArray = (value) => (Array.isArray(value) ? value : []);

const readPayload = () => {
    const payloadNode = document.getElementById('admin-awaiting-onboarding-props');
    if (!payloadNode?.textContent) {
        return {};
    }

    try {
        return JSON.parse(payloadNode.textContent);
    } catch (error) {
        console.error('Unable to parse awaiting onboarding payload.', error);
        return { error: true };
    }
};

const storageGet = (key) => {
    try {
        return window.localStorage.getItem(key);
    } catch {
        return null;
    }
};

const getReactTheme = () => {
    const storedTheme = storageGet(THEME_KEY) ?? storageGet(LEGACY_THEME_KEY);
    const hasStoredTheme = storedTheme !== null && storedTheme !== 'system' && storedTheme !== '';

    if (storedTheme === 'dark' || (!hasStoredTheme && window.matchMedia('(prefers-color-scheme: dark)').matches)) {
        return 'dark';
    }

    return 'light';
};

function useThemeState() {
    const [theme, setTheme] = useState(() => getReactTheme());

    useEffect(() => {
        const syncTheme = (event) => {
            setTheme(event?.detail?.theme === 'dark' ? 'dark' : getReactTheme());
        };
        const media = window.matchMedia('(prefers-color-scheme: dark)');
        const syncFromMedia = () => setTheme(getReactTheme());

        window.addEventListener('theme:changed', syncTheme);

        if (media.addEventListener) {
            media.addEventListener('change', syncFromMedia);
        } else {
            media.addListener(syncFromMedia);
        }

        return () => {
            window.removeEventListener('theme:changed', syncTheme);
            if (media.removeEventListener) {
                media.removeEventListener('change', syncFromMedia);
            } else {
                media.removeListener(syncFromMedia);
            }
        };
    }, []);

    return theme;
}

const metricIcons = {
    building: Building2,
    check: CheckCircle2,
    card: CreditCard,
    timer: Timer,
};

const quickIcons = {
    send: Send,
    mail: Mail,
    card: CreditCard,
};

const attentionIcons = {
    card: CreditCard,
    warning: AlertTriangle,
    alert: XCircle,
};

const blockerIcons = {
    warning: AlertTriangle,
    users: Users,
};

const activityIcons = {
    check: CheckCircle2,
    warning: AlertTriangle,
};

const stepIcons = {
    complete: Check,
    active: Circle,
    warning: AlertTriangle,
    missing: AlertTriangle,
    not_started: CircleDashed,
};

const buildPoints = (values, width, height, padding = 4) => {
    const cleanValues = asArray(values).map((value) => Number(value) || 0);
    if (cleanValues.length === 0) {
        const y = height - padding;
        return `${padding},${y} ${width / 2},${y} ${width - padding},${y}`;
    }

    const max = Math.max(...cleanValues, 1);
    const min = Math.min(...cleanValues, 0);
    const range = Math.max(max - min, 1);
    const step = cleanValues.length > 1 ? (width - padding * 2) / (cleanValues.length - 1) : 0;

    return cleanValues
        .map((value, index) => {
            const x = padding + index * step;
            const y = height - padding - ((value - min) / range) * (height - padding * 2);

            return `${x.toFixed(2)},${y.toFixed(2)}`;
        })
        .join(' ');
};

function Sparkline({ values }) {
    const empty = asArray(values).length === 0;

    return (
        <svg className={`aob-sparkline${empty ? ' is-muted' : ''}`} viewBox="0 0 104 36" aria-hidden="true">
            <polyline points={buildPoints(values, 104, 36)} />
        </svg>
    );
}

const filterCount = (filters = {}) => [
    filters.billing_status,
    filters.domain_status,
    filters.plan,
    filters.activity,
    filters.date_from,
    filters.date_to,
].filter(Boolean).length;

const primaryActionKey = (gym = {}) => {
    const label = String(gym.actions?.primaryLabel || '').toLowerCase();

    if (label.includes('go live')) return 'go_live';
    if (label.includes('billing')) return 'review_billing';
    if (label.includes('domain')) return 'fix_domain';
    if (gym.queueStatus === 'not_started') return 'start_onboarding';

    return 'resume_onboarding';
};

const buildMagicSsoRequest = (gym = {}) => {
    const request = gym.actions?.magicSso || {};

    return {
        ...request,
        generateUrl: request.generateUrl || request.loginUrl || '',
        loginUrl: request.loginUrl || request.generateUrl || '',
        gymName: gym.name || 'Selected Gym',
        gymInitials: gym.initials || 'GY',
        ownerEmail: gym.owner?.email || '',
        ownerName: gym.owner?.name || '',
        tenantUrl: request.tenantUrl || '',
        targetUrl: request.targetUrl || '',
        serverName: 'Software Admin',
        serverHealth: 'Super admin access',
        region: gym.location?.label || 'No location provided',
        statusLabel: gym.actions?.primaryLabel || 'Awaiting onboarding',
        loginAsName: 'Software Admin',
        loginRoleLabel: 'Super Admin',
    };
};

function PageHeader({ meta, routes, onExport, exporting = false }) {
    return (
        <header className="aob-page-header">
            <div>
                <div className="aob-title-row">
                    <h1>{meta?.title || 'Awaiting Onboarding'}</h1>
                    <span className={(meta?.badge || '').toLowerCase() === 'all clear' ? 'is-clear' : ''}>
                        {meta?.badge || 'All clear'}
                    </span>
                </div>
                <p>
                    {meta?.subtitle
                        || 'Track gyms that still need setup, billing, domain verification, staff invitations, or go-live approval.'}
                </p>
            </div>
            <button
                type="button"
                className="aob-button is-secondary"
                onClick={onExport}
                disabled={exporting}
                aria-label="Export awaiting onboarding gyms"
                title={routes?.export ? 'Export current awaiting onboarding list' : 'Export awaiting onboarding gyms'}
            >
                <Download size={16} aria-hidden="true" />
                <span>{exporting ? 'Exporting' : 'Export'}</span>
            </button>
        </header>
    );
}

function MetricCard({ metric }) {
    const Icon = metricIcons[metric.icon] || Building2;
    const hasTrend = Boolean(metric.trend?.label);
    const hasSparkline = Array.isArray(metric.sparkline) && metric.sparkline.length > 1;
    const hasRing = typeof metric.percent === 'number';
    const cardClassName = `aob-metric-card tone-${metric.tone || 'blue'}${metric.trend ? '' : ' is-neutral'}${hasSparkline || hasRing ? ' has-visual' : ''}`;

    return (
        <article className={cardClassName}>
            <div className="aob-metric-main">
                <span className="aob-metric-icon">
                    <Icon size={24} strokeWidth={2.25} aria-hidden="true" />
                </span>
                <div>
                    <p>{metric.label}</p>
                    <strong>{metric.value}</strong>
                    <span className={`aob-trend${hasTrend ? ` is-${metric.trend.direction || 'flat'}` : ' is-flat'}`}>
                        {hasTrend ? (
                            <>
                                <ArrowUpRight size={12} aria-hidden="true" />
                                {metric.trend.label}
                                <em>{metric.trend.suffix}</em>
                            </>
                        ) : (
                            metric.caption
                        )}
                    </span>
                </div>
            </div>
            {hasRing ? (
                <div className="aob-ring-mini" style={{ '--value': `${metric.percent}%` }}>
                    <span>{metric.percent}%</span>
                </div>
            ) : (
                hasSparkline ? <Sparkline values={metric.sparkline} /> : null
            )}
        </article>
    );
}

function OnboardingMetricCards({ metrics }) {
    return (
        <section className="aob-metrics-grid" aria-label="Awaiting onboarding metrics">
            {asArray(metrics).map((metric) => <MetricCard metric={metric} key={metric.id} />)}
        </section>
    );
}

function OnboardingStatusTabs({ tabs, onStatus }) {
    return (
        <nav className="aob-tabs" aria-label="Awaiting onboarding status filters">
            {asArray(tabs).map((tab) => (
                <a
                    className={tab.active ? 'is-active' : ''}
                    href={tab.url || '#'}
                    key={tab.value}
                    onClick={(event) => {
                        event.preventDefault();
                        onStatus?.(tab.value);
                    }}
                >
                    <span>{tab.label}</span>
                    <em>{tab.count}</em>
                </a>
            ))}
        </nav>
    );
}

function SelectControl({ name, value, options, icon: Icon, label, onChange }) {
    const controlClassName = `aob-select-control${name ? ` is-${name}` : ''}`;

    return (
        <label className={controlClassName}>
            {Icon ? <Icon size={15} aria-hidden="true" /> : null}
            <span className="sr-only">{label}</span>
            <select name={name} value={value || ''} aria-label={label} onChange={(event) => onChange?.(event.target.value)}>
                {asArray(options).map((option) => (
                    <option value={option.value} key={`${name}-${option.value}`}>{option.label}</option>
                ))}
            </select>
            <ChevronDown size={14} aria-hidden="true" />
        </label>
    );
}

function OnboardingToolbar({
    payload,
    filters,
    activeFilterCount = 0,
    onSearch,
    onStatus,
    onSort,
    onDateRange,
    onFilterChange,
}) {
    const routes = payload.routes || {};
    const currentFilters = filters || payload.filters || {};
    const options = payload.filterOptions || {};
    const billingOptions = asArray(options.billingStatuses);
    const domainOptions = asArray(options.domainStatuses);
    const planOptions = asArray(options.plans);
    const activityOptions = asArray(options.activity);
    const resetAdvancedFilters = () => onFilterChange?.({
        billing_status: '',
        domain_status: '',
        plan: '',
        activity: '',
        date_from: '',
        date_to: '',
    });

    return (
        <section className="aob-filters-panel">
            <OnboardingStatusTabs tabs={payload.tabs} onStatus={onStatus} />
            <form
                action={routes.index || '/admin/gyms/awaiting-onboarding'}
                method="GET"
                className="aob-filters-form"
                onSubmit={(event) => event.preventDefault()}
            >
                <label className="aob-search-control">
                    <Search size={16} aria-hidden="true" />
                    <input
                        type="search"
                        name="search"
                        value={currentFilters.search || ''}
                        onChange={(event) => onSearch?.(event.target.value)}
                        placeholder="Search gyms, owner, email, domain..."
                    />
                </label>
                <input type="hidden" name="status" value={currentFilters.status === 'all' ? '' : currentFilters.status || ''} />
                <details className="aob-filter-menu">
                    <summary className="aob-tool-button" aria-label="Open onboarding filters">
                        <Filter size={15} aria-hidden="true" />
                        <span>Filters</span>
                        {activeFilterCount > 0 ? <em>{activeFilterCount}</em> : null}
                    </summary>
                    <div className="aob-filter-popover">
                        <label>
                            <span>Billing status</span>
                            <select value={currentFilters.billing_status || ''} onChange={(event) => onFilterChange?.({ billing_status: event.target.value })}>
                                {billingOptions.map((option) => <option value={option.value} key={`billing-${option.value}`}>{option.label}</option>)}
                            </select>
                        </label>
                        <label>
                            <span>Domain status</span>
                            <select value={currentFilters.domain_status || ''} onChange={(event) => onFilterChange?.({ domain_status: event.target.value })}>
                                {domainOptions.map((option) => <option value={option.value} key={`domain-${option.value}`}>{option.label}</option>)}
                            </select>
                        </label>
                        <label>
                            <span>Plan</span>
                            <select value={currentFilters.plan || ''} onChange={(event) => onFilterChange?.({ plan: event.target.value })}>
                                {planOptions.map((option) => <option value={option.value} key={`plan-${option.value}`}>{option.label}</option>)}
                            </select>
                        </label>
                        <label>
                            <span>Activity</span>
                            <select value={currentFilters.activity || ''} onChange={(event) => onFilterChange?.({ activity: event.target.value })}>
                                {activityOptions.map((option) => <option value={option.value} key={`activity-${option.value}`}>{option.label}</option>)}
                            </select>
                        </label>
                        <button type="button" className="aob-filter-reset" onClick={resetAdvancedFilters}>Reset filters</button>
                    </div>
                </details>
                <SelectControl
                    icon={SlidersHorizontal}
                    name="sort"
                    value={currentFilters.sort}
                    options={options.sorts}
                    label="Sort"
                    onChange={onSort}
                />
                <label className="aob-date-chip aob-date-range-control">
                    <CalendarDays size={15} aria-hidden="true" />
                    <span className="aob-date-range-fields">
                        <input
                            type="date"
                            name="date_from"
                            value={currentFilters.date_from || ''}
                            aria-label="Start date"
                            onChange={(event) => onDateRange?.({ date_from: event.target.value, date_to: currentFilters.date_to || '' })}
                        />
                        <input
                            type="date"
                            name="date_to"
                            value={currentFilters.date_to || ''}
                            aria-label="End date"
                            onChange={(event) => onDateRange?.({ date_from: currentFilters.date_from || '', date_to: event.target.value })}
                        />
                    </span>
                    <ChevronDown size={14} aria-hidden="true" />
                </label>
                <a className="aob-button is-primary" href={routes.create || '/admin/gyms/create'}>
                    <Plus size={16} aria-hidden="true" />
                    <span>Invite Gym</span>
                </a>
            </form>
        </section>
    );
}

function Avatar({ initials, tone }) {
    return <span className={`aob-avatar tone-${tone || 'blue'}`}>{initials || 'G'}</span>;
}

function PlanPill({ plan }) {
    return <span className={`aob-plan-pill tone-${plan?.tone || 'muted'}`}>{plan?.label || 'Not Selected'}</span>;
}

function StatusPill({ status }) {
    return <span className={`aob-status-pill tone-${status?.tone || 'muted'}`}>{status?.label || 'Not Started'}</span>;
}

function OnboardingProgressSteps({ progress }) {
    const steps = asArray(progress?.steps);

    return (
        <div className="aob-progress-cell">
            <div className="aob-step-dots" aria-label={`${progress?.completedSteps || 0} of ${progress?.totalSteps || 0} onboarding steps complete`}>
                {steps.map((step) => {
                    const Icon = stepIcons[step.status] || CircleDashed;

                    return (
                        <span className={`is-${step.status}`} title={`${step.label}: ${step.status.replace('_', ' ')}`} key={step.id}>
                            <Icon size={15} aria-hidden="true" />
                        </span>
                    );
                })}
            </div>
            <div className="aob-progress-meta">
                <span>{progress?.completedSteps || 0} / {progress?.totalSteps || 0} steps</span>
                <em><i style={{ width: `${progress?.percent || 0}%` }} /></em>
            </div>
        </div>
    );
}

function DomainStatus({ domain }) {
    return (
        <span className={`aob-domain tone-${domain?.tone || 'muted'}`}>
            {domain?.label || 'Not Added'}
            {domain?.verified ? <CheckCircle2 size={13} aria-hidden="true" /> : null}
        </span>
    );
}

function DateStack({ date }) {
    return (
        <div className="aob-date-stack">
            <strong>{date?.date || '-'}</strong>
            <small>{date?.relative || ''}</small>
        </div>
    );
}

function RowActionMenu({ gym, onRowAction }) {
    return (
        <details className="aob-row-menu">
            <summary aria-label={`More actions for ${gym.name}`}>
                <MoreVertical size={16} aria-hidden="true" />
            </summary>
            <div>
                <a href={gym.actions?.view || '#'}>View gym</a>
                <a href={gym.actions?.edit || '#'}>Edit gym</a>
                <a href={gym.actions?.checklist || gym.actions?.onboarding || '#'}>Open checklist</a>
                {/* No "Send reminder": no reminder email exists yet, and the old button said "sent" anyway. */}
                <button type="button" onClick={() => onRowAction?.('magic_sso', gym)} disabled={!gym.actions?.magicSso}>Magic SSO</button>
                <button type="button" onClick={() => onRowAction?.('mark_reviewed', gym)}>Mark as reviewed</button>
            </div>
        </details>
    );
}

function OnboardingEmptyState({ emptyState }) {
    return (
        <div className="aob-empty-state">
            <span className="aob-empty-icon">
                <CheckCircle2 size={34} aria-hidden="true" />
            </span>
            <strong>{emptyState?.title || 'All gyms are active'}</strong>
            <p>{emptyState?.description || 'There are no gyms waiting to complete onboarding right now.'}</p>
            <div className="aob-empty-actions">
                <a className="aob-button is-primary" href={emptyState?.primaryAction?.url || '/admin/gyms/create'}>
                    <Plus size={15} aria-hidden="true" />
                    {emptyState?.primaryAction?.label || 'Invite Gym'}
                </a>
                <a className="aob-button is-secondary" href={emptyState?.secondaryAction?.url || '/admin/gyms'}>
                    {emptyState?.secondaryAction?.label || 'View All Gyms'}
                </a>
            </div>
        </div>
    );
}

function RowPrimaryAction({ gym, onRowAction }) {
    const action = primaryActionKey(gym);
    const label = gym.actions?.primaryLabel || (action === 'start_onboarding' ? 'Start Onboarding' : 'Resume');
    const href = gym.actions?.onboarding || gym.actions?.checklist || '#';

    if (action === 'start_onboarding' || action === 'resume_onboarding') {
        return <a href={href}>{label}</a>;
    }

    return (
        <button type="button" onClick={() => onRowAction?.(action, gym)}>
            {label}
        </button>
    );
}

function OnboardingGymsTable({
    table,
    pagination,
    selectedIds,
    onToggleGym,
    onToggleAllGyms,
    onPageChange,
    onPerPageChange,
    onRowAction,
}) {
    const rows = asArray(table?.rows);
    const hasRows = rows.length > 0;
    const tableScrollClassName = hasRows ? 'aob-table-scroll' : 'aob-table-scroll is-empty';
    const selected = selectedIds || new Set();
    const allSelected = hasRows && rows.every((gym) => selected.has(gym.id));

    return (
        <section className="aob-table-panel">
            <div className={tableScrollClassName}>
                {hasRows ? (
                    <table className="aob-table">
                        <thead>
                            <tr>
                                <th className="aob-check-col">
                                    <input
                                        type="checkbox"
                                        aria-label="Select all awaiting onboarding gyms"
                                        checked={allSelected}
                                        onChange={(event) => onToggleAllGyms?.(event.target.checked)}
                                    />
                                </th>
                                <th>Gym</th>
                                <th>Owner</th>
                                <th>Location</th>
                                <th>Plan</th>
                                <th>Onboarding Progress</th>
                                <th>Billing Setup</th>
                                <th>Domain</th>
                                <th>Users</th>
                                <th>Created</th>
                                <th>Last Activity</th>
                                <th className="aob-actions-col">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            {rows.map((gym) => (
                                <tr className="aob-data-row" key={gym.id}>
                                    <td className="aob-check-col">
                                        <input
                                            type="checkbox"
                                            aria-label={`Select ${gym.name}`}
                                            checked={selected.has(gym.id)}
                                            onChange={() => onToggleGym?.(gym.id)}
                                        />
                                    </td>
                                    <td>
                                        <div className="aob-identity-cell">
                                            <Avatar initials={gym.initials} tone={gym.owner?.avatarTone} />
                                            <div>
                                                <strong>{gym.name}</strong>
                                                <small>{gym.email}</small>
                                            </div>
                                        </div>
                                    </td>
                                    <td>
                                        <div className="aob-owner-cell">
                                            <Avatar initials={gym.owner?.initials} tone={gym.owner?.avatarTone} />
                                            <div>
                                                <strong>{gym.owner?.name}</strong>
                                                <small>{gym.owner?.email}</small>
                                            </div>
                                        </div>
                                    </td>
                                    <td>{gym.location?.label}</td>
                                    <td><PlanPill plan={gym.plan} /></td>
                                    <td><OnboardingProgressSteps progress={gym.progress} /></td>
                                    <td><StatusPill status={gym.billingSetup} /></td>
                                    <td><DomainStatus domain={gym.domain} /></td>
                                    <td>{gym.users}</td>
                                    <td><DateStack date={gym.created} /></td>
                                    <td><DateStack date={gym.lastActivity} /></td>
                                    <td>
                                        <div className="aob-row-actions">
                                            <RowPrimaryAction gym={gym} onRowAction={onRowAction} />
                                            <RowActionMenu gym={gym} onRowAction={onRowAction} />
                                        </div>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                ) : (
                    <OnboardingEmptyState emptyState={table?.emptyState} />
                )}
            </div>
            <Pagination table={table} pagination={pagination} onPageChange={onPageChange} onPerPageChange={onPerPageChange} />
        </section>
    );
}

function Pagination({ table, pagination, onPageChange, onPerPageChange }) {
    if ((table?.total || 0) <= 0) {
        return (
            <footer className="aob-pagination is-empty">
                <p>No onboarding gyms found</p>
            </footer>
        );
    }

    const pages = asArray(pagination?.pages);
    const currentPage = Number(pagination?.currentPage || 1);
    const lastPage = Number(pagination?.lastPage || 1);

    return (
        <footer className="aob-pagination">
            <p>Showing {table?.from || 0} to {table?.to || 0} of {table?.total || 0} results</p>
            {pagination?.shouldRender ? (
                <nav aria-label="Awaiting onboarding pagination">
                    <button
                        type="button"
                        className={!pagination?.prevUrl ? 'is-disabled' : ''}
                        disabled={!pagination?.prevUrl}
                        onClick={() => onPageChange?.(currentPage - 1)}
                        aria-label="Previous page"
                    >
                        <ChevronLeft size={15} aria-hidden="true" />
                    </button>
                    {pages.map((page) => (
                        <button
                            type="button"
                            className={page.current ? 'is-current' : ''}
                            key={page.page}
                            onClick={() => onPageChange?.(page.page)}
                            aria-current={page.current ? 'page' : undefined}
                        >
                            {page.page}
                        </button>
                    ))}
                    <button
                        type="button"
                        className={!pagination?.nextUrl ? 'is-disabled' : ''}
                        disabled={!pagination?.nextUrl}
                        onClick={() => onPageChange?.(currentPage + 1)}
                        aria-label="Next page"
                    >
                        <ChevronRight size={15} aria-hidden="true" />
                    </button>
                </nav>
            ) : null}
            <label>
                <span className="sr-only">Rows per page</span>
                <select
                    value={pagination?.perPage || 8}
                    onChange={(event) => onPerPageChange?.(Number(event.target.value))}
                >
                    {[8, 10, 20, 50].map((value) => <option value={value} key={value}>{value} / page</option>)}
                </select>
            </label>
            <span className="aob-page-count">{currentPage} / {lastPage}</span>
        </footer>
    );
}

function ChecklistHealthCard({ data }) {
    const items = asArray(data?.items);
    const empty = (data?.totalSteps || 0) <= 0;

    return (
        <section className={`aob-side-card aob-health-card${empty ? ' is-empty' : ''}`}>
            <h2>Onboarding Checklist Health</h2>
            <div className="aob-health-body">
                <div className="aob-donut" style={{ '--completed': `${data?.completionPercent || 0}%` }}>
                    <span>{data?.completionPercent || 0}%</span>
                </div>
                <div className="aob-health-list">
                    {items.map((item) => (
                        <div className={`tone-${item.tone}`} key={item.label}>
                            <span>{item.label}</span>
                            <strong>{item.value} ({item.percent}%)</strong>
                        </div>
                    ))}
                </div>
            </div>
            <p>{data?.helperText || 'No onboarding steps are currently pending.'}</p>
        </section>
    );
}

function NextUpCard({ items }) {
    const list = asArray(items);

    return (
        <section className="aob-side-card">
            <h2>Next Up - Close to Completion</h2>
            {list.length > 0 ? (
                <div className="aob-next-list">
                    {list.map((item) => (
                        <article key={item.id}>
                            <Avatar initials={item.initials} tone="green" />
                            <div>
                                <strong>{item.name}</strong>
                                <small>{item.completedSteps} / {item.totalSteps} steps</small>
                                <span className="aob-next-progress"><i style={{ width: `${item.percent || 0}%` }} /></span>
                            </div>
                            <a href={item.url}>Continue</a>
                        </article>
                    ))}
                </div>
            ) : (
                <div className="aob-card-empty">
                    <CircleDashed size={18} aria-hidden="true" />
                    <span>No gyms are close to completion right now.</span>
                </div>
            )}
        </section>
    );
}

function NeedsAttentionCard({ items, onApplyFilter }) {
    const list = asArray(items);
    const allClear = list.every((item) => Number(item.value || 0) === 0);

    return (
        <section className="aob-side-card">
            <h2>Needs Your Attention</h2>
            {allClear ? (
                <div className="aob-success-note">
                    <CheckCircle2 size={17} aria-hidden="true" />
                    <span>No blockers detected.</span>
                </div>
            ) : null}
            <div className="aob-attention-list">
                {list.map((item) => {
                    const Icon = attentionIcons[item.icon] || AlertTriangle;

                    return (
                        <button
                            type="button"
                            className={`tone-${item.tone || 'orange'}${Number(item.value || 0) === 0 ? ' is-muted' : ''}`}
                            key={item.label}
                            onClick={() => onApplyFilter?.(item.filter || {})}
                        >
                            <Icon size={16} aria-hidden="true" />
                            <span>{item.label}</span>
                            <strong>{item.value} gyms</strong>
                            <ChevronRight size={14} aria-hidden="true" />
                        </button>
                    );
                })}
            </div>
        </section>
    );
}

function QuickActionsCard({ items, onAction }) {
    return (
        <section className="aob-side-card">
            <h2>Quick Actions</h2>
            <div className="aob-quick-list">
                {asArray(items).map((item) => {
                    const Icon = quickIcons[item.icon] || Send;
                    const disabledReason = item.disabledReason || (item.disabled ? 'No pending gyms available.' : null);

                    return (
                        <button
                            type="button"
                            key={item.id}
                            disabled={Boolean(item.disabled)}
                            title={disabledReason || item.label}
                            onClick={() => onAction?.(item.id)}
                        >
                            <span><Icon size={18} aria-hidden="true" /></span>
                            <div>
                                <strong>{item.loading ? 'Working...' : item.label}</strong>
                                <small>{disabledReason || item.description}</small>
                            </div>
                        </button>
                    );
                })}
            </div>
        </section>
    );
}

function RecentOnboardingActivityCard({ activity }) {
    const items = asArray(activity?.items);

    return (
        <section className="aob-panel">
            <h2>Recent Onboarding Activity</h2>
            {items.length > 0 ? (
                <div className="aob-activity-list">
                    {items.map((item) => {
                        const Icon = activityIcons[item.icon] || Activity;

                        return (
                            <article className={`tone-${item.tone || 'blue'}`} key={`${item.id}-${item.label}`}>
                                <span><Icon size={15} aria-hidden="true" /></span>
                                <div>
                                    <strong>{item.label}</strong>
                                    <small>{item.description}</small>
                                </div>
                            </article>
                        );
                    })}
                </div>
            ) : (
                <div className="aob-card-empty">
                    <Activity size={18} aria-hidden="true" />
                    <span>{activity?.emptyMessage || 'No recent onboarding activity.'}</span>
                </div>
            )}
            {activity?.showLink ? (
                <a className="aob-panel-link" href={activity.url || '/admin/gyms'}>
                    View all activity <ChevronRight size={15} aria-hidden="true" />
                </a>
            ) : null}
        </section>
    );
}

function OnboardingFunnelCard({ items }) {
    const list = asArray(items);
    const muted = list.every((item) => Number(item.value || 0) === 0);

    return (
        <section className={`aob-panel${muted ? ' is-muted' : ''}`}>
            <h2>Onboarding Funnel</h2>
            <div className="aob-funnel">
                {list.map((item, index) => (
                    <React.Fragment key={item.id}>
                        <article>
                            <span>{item.value}</span>
                            <strong>{item.label}</strong>
                            <small>{item.percent}%</small>
                        </article>
                        {index < list.length - 1 ? <ChevronRight size={18} aria-hidden="true" /> : null}
                    </React.Fragment>
                ))}
            </div>
            <a className="aob-panel-link" href="/admin/gyms/new">View full funnel analytics <ChevronRight size={15} aria-hidden="true" /></a>
        </section>
    );
}

function CommonBlockersCard({ items, onApplyFilter }) {
    const list = asArray(items);
    const allClear = list.every((item) => Number(item.value || 0) === 0);

    return (
        <section className="aob-panel" id="common-blockers">
            <h2>Common Blockers</h2>
            {allClear ? (
                <div className="aob-success-note">
                    <CheckCircle2 size={17} aria-hidden="true" />
                    <span>No common blockers found.</span>
                </div>
            ) : null}
            <div className="aob-blocker-list">
                {list.map((item) => {
                    const Icon = blockerIcons[item.icon] || AlertTriangle;

                    return (
                        <button
                            type="button"
                            className={`tone-${item.tone || 'orange'}${Number(item.value || 0) === 0 ? ' is-muted' : ''}`}
                            key={item.label}
                            onClick={() => onApplyFilter?.(item.filter || {})}
                        >
                            <Icon size={17} aria-hidden="true" />
                            <span>{item.label}</span>
                            <strong>{item.value} gyms</strong>
                        </button>
                    );
                })}
            </div>
            <a className="aob-panel-link" href="/admin/gyms/awaiting-onboarding?status=billing_missing">View all blockers <ChevronRight size={15} aria-hidden="true" /></a>
        </section>
    );
}

function LoadingSkeleton() {
    return (
        <div className="aob-skeleton" aria-label="Loading awaiting onboarding dashboard">
            <div className="aob-skeleton-header" />
            <div className="aob-skeleton-metrics">
                {[1, 2, 3, 4].map((item) => <span key={item} />)}
            </div>
            <div className="aob-skeleton-grid">
                <span />
                <span />
            </div>
        </div>
    );
}

function ErrorState({ onRetry }) {
    return (
        <section className="aob-error-state">
            <XCircle size={30} aria-hidden="true" />
            <strong>Unable to load onboarding gyms</strong>
            <p>Refresh the page or try again later.</p>
            <button type="button" className="aob-button is-primary" onClick={onRetry}>
                <RefreshCw size={15} aria-hidden="true" />
                Retry
            </button>
        </section>
    );
}

function ConfirmationModal({ confirmation, loading = false, onCancel, onConfirm }) {
    useEffect(() => {
        if (!confirmation) {
            return undefined;
        }

        const handleKeyDown = (event) => {
            if (event.key === 'Escape') {
                onCancel?.();
            }
        };
        const previousOverflow = document.body.style.overflow;

        document.body.style.overflow = 'hidden';
        document.addEventListener('keydown', handleKeyDown);

        return () => {
            document.body.style.overflow = previousOverflow;
            document.removeEventListener('keydown', handleKeyDown);
        };
    }, [confirmation, onCancel]);

    if (!confirmation) {
        return null;
    }

    return (
        <div className="aob-confirm-backdrop" role="presentation" onMouseDown={(event) => {
            if (event.target === event.currentTarget && !loading) {
                onCancel?.();
            }
        }}>
            <section className="aob-confirm-modal" role="dialog" aria-modal="true" aria-labelledby="aob-confirm-title">
                <header>
                    <span><AlertTriangle size={20} aria-hidden="true" /></span>
                    <div>
                        <h2 id="aob-confirm-title">{confirmation.title}</h2>
                        <p>{confirmation.description}</p>
                    </div>
                </header>
                {confirmation.detail ? <p className="aob-confirm-detail">{confirmation.detail}</p> : null}
                <footer>
                    <button type="button" className="aob-button is-secondary" onClick={onCancel} disabled={loading}>Cancel</button>
                    <button type="button" className="aob-button is-primary" onClick={onConfirm} disabled={loading}>
                        {loading ? 'Working...' : confirmation.confirmLabel || 'Confirm'}
                    </button>
                </footer>
            </section>
        </div>
    );
}

function AwaitingOnboardingPage({ payload = {} }) {
    const theme = useThemeState();
    const onboarding = useAwaitingOnboarding(payload);
    const view = onboarding.payload;
    const metrics = useMemo(() => asArray(view.metrics), [view.metrics]);
    const [magicSsoRequest, setMagicSsoRequest] = useState(null);
    const [confirmation, setConfirmation] = useState(null);
    const confirmationLoading = Boolean(confirmation?.loadingKey && onboarding.actionLoading[confirmation.loadingKey]);
    const activeFilterCount = filterCount(onboarding.filters);
    const hasInitialPayload = Boolean(payload.table || payload.data);
    const requestConfirmation = (nextConfirmation) => setConfirmation(nextConfirmation);
    const closeConfirmation = () => {
        if (!confirmationLoading) {
            setConfirmation(null);
        }
    };
    const confirmAction = async () => {
        if (!confirmation?.onConfirm) {
            setConfirmation(null);
            return;
        }

        try {
            await confirmation.onConfirm();
            setConfirmation(null);
        } catch {
            // runAction already surfaces action failures through the page toast.
        }
    };
    const applyFilter = (patch) => onboarding.setFilter(patch);
    const runQuickAction = (action) => {
        const selectedLabel = onboarding.selectedCount > 0
            ? `${onboarding.selectedCount} selected ${onboarding.selectedCount === 1 ? 'gym' : 'gyms'}`
            : 'the current filtered list';
        // The reminder and domain email buttons are switched off: no email
        // exists to send yet.
        const titles = {
            review_billing: 'Review billing setup?',
        };
        const descriptions = {
            review_billing: `This will open billing setup review for ${selectedLabel}.`,
        };

        requestConfirmation({
            title: titles[action] || 'Run onboarding action?',
            description: descriptions[action] || `This will apply the action to ${selectedLabel}.`,
            confirmLabel: 'Continue',
            loadingKey: action,
            onConfirm: () => onboarding.runAction(action),
        });
    };
    const runRowAction = (action, gym) => {
        if (action === 'magic_sso') {
            setMagicSsoRequest(buildMagicSsoRequest(gym));
            return;
        }

        if (action === 'review_billing') {
            window.location.assign(gym.actions?.review_billing || gym.actions?.edit || '#');
            return;
        }

        if (action === 'fix_domain') {
            window.location.assign(gym.actions?.fix_domain || gym.actions?.edit || '#');
            return;
        }

        if (action === 'start_onboarding' || action === 'resume_onboarding') {
            window.location.assign(gym.actions?.onboarding || gym.actions?.checklist || '#');
            return;
        }

        const config = {
            mark_reviewed: {
                title: 'Mark gym as reviewed?',
                description: `${gym.name} will be marked as reviewed in the onboarding queue.`,
                confirmLabel: 'Mark Reviewed',
                url: gym.actions?.reviewed,
            },
            go_live: {
                title: 'Move gym to go-live?',
                description: `${gym.name} will be activated and removed from the awaiting onboarding queue.`,
                confirmLabel: 'Go Live',
                url: gym.actions?.go_live,
            },
        }[action];

        if (!config?.url) {
            return;
        }

        requestConfirmation({
            title: config.title,
            description: config.description,
            confirmLabel: config.confirmLabel,
            loadingKey: `${action}-${gym.id}`,
            onConfirm: () => onboarding.runAction(action, {
                url: config.url,
                ids: [gym.id],
                loadingKey: `${action}-${gym.id}`,
            }),
        });
    };

    if (payload.loading) {
        return (
            <div className="admin-awaiting-onboarding-react" data-theme={theme}>
                <LoadingSkeleton />
            </div>
        );
    }

    if (payload.error) {
        return (
            <div className="admin-awaiting-onboarding-react" data-theme={theme}>
                <ErrorState onRetry={onboarding.refetch} />
            </div>
        );
    }

    if (onboarding.isError && !hasInitialPayload) {
        return (
            <div className="admin-awaiting-onboarding-react" data-theme={theme}>
                <ErrorState onRetry={onboarding.refetch} />
            </div>
        );
    }

    return (
        <div className="admin-awaiting-onboarding-react" data-theme={theme}>
            {onboarding.isLoading && !hasInitialPayload ? <LoadingSkeleton /> : null}
            <PageHeader
                meta={view.meta}
                routes={view.routes}
                onExport={() => { void onboarding.runAction('export'); }}
                exporting={Boolean(onboarding.actionLoading.export)}
            />
            <OnboardingMetricCards metrics={metrics} />

            <div className="aob-dashboard-grid">
                <main className="aob-main-stack">
                    <OnboardingToolbar
                        payload={view}
                        filters={onboarding.filters}
                        activeFilterCount={activeFilterCount}
                        onSearch={onboarding.setSearch}
                        onStatus={onboarding.setStatus}
                        onSort={onboarding.setSort}
                        onDateRange={onboarding.setDateRange}
                        onFilterChange={onboarding.setFilter}
                    />
                    <OnboardingGymsTable
                        table={view.table || {}}
                        pagination={view.pagination || {}}
                        selectedIds={onboarding.selectedIds}
                        onToggleGym={onboarding.toggleGym}
                        onToggleAllGyms={onboarding.toggleAllGyms}
                        onPageChange={onboarding.setPage}
                        onPerPageChange={onboarding.setPerPage}
                        onRowAction={runRowAction}
                    />
                    <section className="aob-bottom-grid">
                        <RecentOnboardingActivityCard activity={view.recentActivity} />
                        <OnboardingFunnelCard items={view.funnel} />
                        <CommonBlockersCard items={view.commonBlockers} onApplyFilter={applyFilter} />
                    </section>
                </main>
                <aside className="aob-side-stack">
                    <ChecklistHealthCard data={view.checklistHealth} />
                    <NextUpCard items={view.nextUp} />
                    <NeedsAttentionCard items={view.attentionItems} onApplyFilter={applyFilter} />
                    <QuickActionsCard items={view.quickActions} onAction={runQuickAction} />
                </aside>
            </div>
            <MagicSsoModal request={magicSsoRequest} onClose={() => setMagicSsoRequest(null)} />
            <ConfirmationModal
                confirmation={confirmation}
                loading={confirmationLoading}
                onCancel={closeConfirmation}
                onConfirm={confirmAction}
            />
        </div>
    );
}

export const mountAdminAwaitingOnboarding = (mountNode = document.getElementById('admin-awaiting-onboarding-root')) => {
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<AwaitingOnboardingPage payload={readPayload()} />);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => mountAdminAwaitingOnboarding());
} else {
    mountAdminAwaitingOnboarding();
}
