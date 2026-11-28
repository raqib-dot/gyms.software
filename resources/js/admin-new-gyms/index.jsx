import React, { useState } from 'react';
import { createRoot } from 'react-dom/client';
import {
    ArrowDown,
    ArrowUp,
    Building2,
    CheckCircle2,
    ChevronDown,
    ChevronRight,
    CircleCheck,
    Clock3,
    Download,
    Eye,
    FileText,
    Filter,
    Gem,
    Info,
    Leaf,
    Mail,
    Minus,
    MoreVertical,
    Plus,
    PoundSterling,
    Search,
    ShieldCheck,
    UserRound,
} from 'lucide-react';
import { MagicSsoModal } from '../admin-shared/MagicSsoModal.jsx';
import '../../css/admin-new-gyms.css';

const asArray = (value) => (Array.isArray(value) ? value : []);

const readPayload = () => {
    const payloadNode = document.getElementById('admin-new-gyms-props');
    if (!payloadNode?.textContent) {
        return {};
    }

    try {
        return JSON.parse(payloadNode.textContent);
    } catch (error) {
        console.error('Unable to parse admin new gyms payload.', error);
        return {};
    }
};

const metricIcons = {
    building: Building2,
    check: CheckCircle2,
    clock: Clock3,
    pound: PoundSterling,
};

const funnelIcons = {
    check: CircleCheck,
    clock: Clock3,
    document: FileText,
    mail: Mail,
    user: UserRound,
};

const packageIcons = {
    crown: ShieldCheck,
    diamond: Gem,
    leaf: Leaf,
};

const activityIcons = {
    check: CircleCheck,
    clock: Clock3,
    document: FileText,
};

const toneClass = (tone) => `tone-${tone || 'blue'}`;

const hasPositiveValue = (values) => asArray(values).some((value) => Number(value) > 0);

const isZeroValue = (value) => {
    const normalized = Number(String(value ?? '').replace(/[^0-9.-]/g, ''));

    return Number.isFinite(normalized) && normalized === 0;
};

const buildPoints = (values, width, height, padding = 6, scaleMax = null) => {
    const cleanValues = values.length > 0 ? values.map((value) => Number(value) || 0) : [0];
    const max = Math.max(...cleanValues, Number(scaleMax) || 1);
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
    const sparkValues = asArray(values);
    const isEmpty = !hasPositiveValue(sparkValues);
    const points = buildPoints(sparkValues, 96, 34, 3);

    return (
        <svg className={`ang-sparkline${isEmpty ? ' is-empty' : ''}`} viewBox="0 0 96 34" role="img" aria-label={isEmpty ? 'No metric trend yet' : 'Metric trend'}>
            {isEmpty ? <line x1="5" x2="91" y1="18" y2="18" /> : <polyline points={points} />}
        </svg>
    );
}

const currencySparkClass = (currency) => `ang-spark-${String(currency || '').toLowerCase()}`;

// One line per billing currency, all drawn against a shared scale so the
// currencies can be compared at a glance.
function CurrencySparkline({ series }) {
    const cleanSeries = asArray(series).map((entry) => ({ ...entry, values: asArray(entry.values) }));
    const isEmpty = !cleanSeries.some((entry) => hasPositiveValue(entry.values));
    const max = Math.max(1, ...cleanSeries.flatMap((entry) => entry.values.map((value) => Number(value) || 0)));

    return (
        <svg className={`ang-sparkline${isEmpty ? ' is-empty' : ''}`} viewBox="0 0 96 34" role="img" aria-label={isEmpty ? 'No metric trend yet' : 'Metric trend by currency'}>
            {isEmpty
                ? <line x1="5" x2="91" y1="18" y2="18" />
                : cleanSeries.map((entry) => (
                    <polyline
                        key={entry.currency}
                        className={currencySparkClass(entry.currency)}
                        points={buildPoints(entry.values, 96, 34, 3, max)}
                    />
                ))}
        </svg>
    );
}

function CurrencyLegend({ series }) {
    const entries = asArray(series);
    if (entries.length < 2) {
        return null;
    }

    return (
        <span className="ang-currency-legend">
            {entries.map((entry) => (
                <span className="ang-currency-legend-item" key={entry.currency}>
                    <i className={`ang-currency-dot ${currencySparkClass(entry.currency)}`} aria-hidden="true" />
                    {entry.currency} {entry.totalLabel}
                </span>
            ))}
        </span>
    );
}

function MetricCard({ metric }) {
    const Icon = metricIcons[metric.icon] || Building2;
    const trend = metric.trend || {};
    const direction = trend.direction || 'flat';
    const TrendIcon = direction === 'down' ? ArrowDown : direction === 'up' ? ArrowUp : Minus;
    const isZero = isZeroValue(metric.value);

    return (
        <article className={`ang-metric-card ${toneClass(metric.tone)}${isZero ? ' is-zero' : ''}`}>
            <span className="ang-info-icon" title={metric.label}>
                <Info size={16} aria-hidden="true" />
            </span>
            <div className="ang-metric-main">
                <span className="ang-metric-icon">
                    <Icon size={25} aria-hidden="true" />
                </span>
                <div>
                    <p>{metric.label}</p>
                    <strong>{metric.value}</strong>
                    <span className={`ang-trend is-${direction}`}>
                        <TrendIcon size={12} strokeWidth={2.8} aria-hidden="true" />
                        {trend.label || '0%'}
                        <small>vs last 30 days</small>
                    </span>
                    <CurrencyLegend series={metric.sparklineSeries} />
                </div>
            </div>
            {asArray(metric.sparklineSeries).length > 0
                ? <CurrencySparkline series={metric.sparklineSeries} />
                : <Sparkline values={metric.sparkline} />}
        </article>
    );
}

function PageHeader({ meta, routes }) {
    return (
        <header className="ang-page-header">
            <div>
                <div className="ang-title-row">
                    <h1>{meta?.title || 'New Gyms'}</h1>
                    <span>{meta?.badge || 'Last 30 days'}</span>
                </div>
                <p>{meta?.subtitle || 'Monitor and manage newly registered gyms and their onboarding progress.'}</p>
            </div>
            <div className="ang-page-actions">
                <a className="ang-button is-secondary" href={routes?.index || '/admin/gyms'}>
                    <Eye size={17} aria-hidden="true" />
                    <span>View All Gyms</span>
                </a>
                <a className="ang-button is-primary" href={routes?.create || '/admin/gyms/create'}>
                    <Plus size={18} aria-hidden="true" />
                    <span>Add New Gym</span>
                </a>
            </div>
        </header>
    );
}

function SignupChart({ chart }) {
    const series = asArray(chart?.series);
    const values = series.map((point) => Number(point.value) || 0);
    const hasSignupData = values.some((value) => value > 0);
    const max = hasSignupData ? Math.max(4, ...values) : 4;
    const width = 720;
    const height = 150;
    const padding = 18;
    const chartValues = hasSignupData ? values : values.map(() => 0);
    const points = buildPoints(chartValues, width, height, padding, max);
    const areaPoints = `${padding},${height - padding} ${points} ${width - padding},${height - padding}`;
    const tickValues = [max, Math.round(max * 0.75), Math.round(max * 0.5), Math.round(max * 0.25), 0];
    const labelIndexes = [0, 5, 10, 15, 20, 25, 30].filter((index) => index < series.length);

    return (
        <section className="ang-panel ang-signups-panel" aria-labelledby="ang-signups-title">
            <header className="ang-panel-header">
                <h2 id="ang-signups-title">New Gym Signups</h2>
                <Info size={16} aria-hidden="true" />
                <select defaultValue="30" aria-label="Signup chart range">
                    <option value="30">{chart?.rangeLabel || 'Last 30 days'}</option>
                </select>
            </header>
            <div className="ang-chart-wrap">
                <div className="ang-y-axis" aria-hidden="true">
                    {tickValues.map((value, index) => (
                        <span key={`${value}-${index}`}>{value}</span>
                    ))}
                </div>
                <svg className="ang-line-chart" viewBox={`0 0 ${width} ${height}`} role="img" aria-label="New gym signups over the last 30 days">
                    <defs>
                        <linearGradient id="angSignupFill" x1="0" x2="0" y1="0" y2="1">
                            <stop offset="0%" stopColor="currentColor" stopOpacity="0.22" />
                            <stop offset="100%" stopColor="currentColor" stopOpacity="0" />
                        </linearGradient>
                    </defs>
                    <g className="ang-grid-lines">
                        {[0.18, 0.38, 0.58, 0.78].map((ratio) => (
                            <line key={ratio} x1={padding} x2={width - padding} y1={height * ratio} y2={height * ratio} />
                        ))}
                    </g>
                    {hasSignupData ? <polygon points={areaPoints} /> : null}
                    <polyline className={hasSignupData ? undefined : 'is-zero-line'} points={points} />
                    {hasSignupData ? points.split(' ').map((point) => {
                        const [x, y] = point.split(',');
                        return <circle key={point} cx={x} cy={y} r="3.4" />;
                    }) : null}
                </svg>
                {!hasSignupData ? (
                    <div className="ang-chart-empty">
                        <strong>No signups recorded for this period</strong>
                        <span>New gym registrations will appear here as soon as they arrive.</span>
                    </div>
                ) : null}
                <div className="ang-x-axis" aria-hidden="true">
                    {labelIndexes.map((index) => (
                        <span key={series[index]?.label || index}>{series[index]?.label}</span>
                    ))}
                </div>
            </div>
        </section>
    );
}

function OnboardingFunnel({ steps }) {
    const stepList = asArray(steps);

    return (
        <section className="ang-panel ang-funnel-panel" aria-labelledby="ang-funnel-title">
            <header className="ang-panel-header">
                <h2 id="ang-funnel-title">Onboarding Funnel</h2>
                <Info size={16} aria-hidden="true" />
            </header>
            <div className="ang-funnel-steps">
                {stepList.map((step, index) => {
                    const Icon = funnelIcons[step.icon] || UserRound;
                    const hasConnector = index < stepList.length - 1;

                    return (
                        <article className={`ang-funnel-step tone-${index}`} key={step.label}>
                            <span className="ang-funnel-icon">
                                <Icon size={24} aria-hidden="true" />
                            </span>
                            {hasConnector ? (
                                <span className="ang-funnel-connector" aria-hidden="true">
                                    <span />
                                    <ChevronRight size={15} strokeWidth={2.6} />
                                </span>
                            ) : null}
                            <p>{step.label}</p>
                            <strong>{step.value}</strong>
                            <small>{step.percent}%</small>
                        </article>
                    );
                })}
            </div>
        </section>
    );
}

function SelectControl({ name, value, options, label }) {
    return (
        <label className="ang-select-control">
            <span className="sr-only">{label}</span>
            <select
                name={name}
                defaultValue={value || ''}
                onChange={(event) => event.currentTarget.form?.requestSubmit()}
            >
                {asArray(options).map((option) => (
                    <option value={option.value} key={`${name}-${option.value}`}>{option.label}</option>
                ))}
            </select>
            <ChevronDown size={15} aria-hidden="true" />
        </label>
    );
}

function FiltersBar({ payload }) {
    const routes = payload.routes || {};
    const filters = payload.filters || {};
    const options = payload.filterOptions || {};
    const activeFilterCount = ['search', 'plan', 'region', 'status'].filter((key) => String(filters[key] || '').trim() !== '').length;

    return (
        <section className="ang-panel ang-filters-panel">
            <form action={routes.new || '/admin/gyms/new'} method="GET" className="ang-filters-form">
                <label className="ang-search-control">
                    <Search size={17} aria-hidden="true" />
                    <input
                        type="search"
                        name="search"
                        defaultValue={filters.search || ''}
                        placeholder="Search gyms, emails, locations..."
                    />
                </label>
                <SelectControl name="plan" value={filters.plan} options={options.plans} label="Plan" />
                <SelectControl name="region" value={filters.region} options={options.regions} label="Region" />
                <SelectControl name="status" value={filters.status} options={options.statuses} label="Status" />
                <SelectControl name="sort" value={filters.sort || 'newest'} options={options.sorts} label="Sort" />
                <button type="submit" className="ang-button is-filter">
                    <Filter size={16} aria-hidden="true" />
                    <span>Filters</span>
                    {activeFilterCount > 0 ? <em>{activeFilterCount}</em> : null}
                </button>
                <button type="button" className="ang-button is-secondary is-disabled" disabled title="New gyms export needs a backend export endpoint.">
                    <Download size={16} aria-hidden="true" />
                    <span>Export</span>
                </button>
            </form>
        </section>
    );
}

function PackagePill({ pack }) {
    const Icon = packageIcons[pack?.icon] || Leaf;

    return (
        <span className={`ang-package-pill ${toneClass(pack?.tone)}`}>
            <Icon size={16} aria-hidden="true" />
            {pack?.label || 'Starter'}
        </span>
    );
}

function StatusPill({ status }) {
    const label = status?.label || 'Setup in Progress';

    return <span className={`ang-status-pill ${toneClass(status?.tone)}`} title={label}>{label}</span>;
}

function Pagination({ pagination, table }) {
    const pages = asArray(pagination?.pages);

    return (
        <footer className="ang-table-footer">
            <p>Showing {table?.from || 0} to {table?.to || 0} of {table?.total || 0} results</p>
            <nav aria-label="New gyms pagination">
                {pages.map((page) => (
                    <a className={page.current ? 'is-current' : ''} href={page.url} key={page.page}>{page.page}</a>
                ))}
                {pagination?.nextUrl ? <a href={pagination.nextUrl} aria-label="Next page"><ChevronRight size={16} aria-hidden="true" /></a> : null}
            </nav>
            <label>
                <span>Rows per page</span>
                <select
                    defaultValue={pagination?.perPage || 10}
                    onChange={(event) => {
                        const url = new URL(window.location.href);
                        url.searchParams.set('per_page', event.target.value);
                        url.searchParams.set('page', '1');
                        window.location.assign(url.toString());
                    }}
                >
                    <option value="10">10</option>
                    <option value="15">15</option>
                    <option value="25">25</option>
                    <option value="50">50</option>
                </select>
            </label>
        </footer>
    );
}

function NewGymsTable({ table, pagination, filters, routes, openMagicSso }) {
    const rows = asArray(table?.rows);
    const hasActiveFilters = ['search', 'plan', 'region', 'status'].some((key) => String(filters?.[key] || '').trim() !== '');

    return (
        <section className="ang-panel ang-table-panel">
            <div className="ang-table-scroll">
                <table className="ang-table">
                    <colgroup>
                        <col className="ang-col-gym" />
                        <col className="ang-col-location" />
                        <col className="ang-col-package" />
                        <col className="ang-col-users" />
                        <col className="ang-col-onboarding" />
                        <col className="ang-col-billing" />
                        <col className="ang-col-created" />
                        <col className="ang-col-actions" />
                    </colgroup>
                    <thead>
                        <tr>
                            <th>Gym</th>
                            <th>Location</th>
                            <th>Package</th>
                            <th>Users</th>
                            <th>Onboarding Status</th>
                            <th>Billing Status</th>
                            <th>Created</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        {rows.length > 0 ? rows.map((gym) => (
                            <tr key={gym.id}>
                                <td>
                                    <div className="ang-identity-cell">
                                        <span className="ang-avatar">{gym.initials}</span>
                                        <div>
                                            <strong title={gym.name}>{gym.name}</strong>
                                            <small title={gym.email}>{gym.email}</small>
                                        </div>
                                    </div>
                                </td>
                                <td>{gym.location}</td>
                                <td><PackagePill pack={gym.package} /></td>
                                <td>{gym.users}</td>
                                <td><StatusPill status={gym.onboardingStatus} /></td>
                                <td><StatusPill status={gym.billingStatus} /></td>
                                <td>
                                    <div className="ang-created-cell">
                                        <strong>{gym.created?.date}</strong>
                                        <small>{gym.created?.relative}</small>
                                    </div>
                                </td>
                                <td>
                                    <div className="ang-row-actions">
                                        <a href={gym.actions?.view}>View</a>
                                        <a href={gym.actions?.edit}>Edit</a>
                                        {gym.actions?.ssoLogin ? <a className="ang-sso-action" href={gym.actions.ssoLogin} onClick={(event) => openMagicSso(event, gym)}>Magic SSO</a> : null}
                                        {gym.actions?.ssoLogin ? (
                                            <details className="ang-row-menu">
                                                <summary title={`More actions for ${gym.name}`} aria-label={`More actions for ${gym.name}`}>
                                                    <MoreVertical size={17} aria-hidden="true" />
                                                </summary>
                                                <div>
                                                    <a className="ang-menu-sso-action" href={gym.actions.ssoLogin} onClick={(event) => openMagicSso(event, gym)}>Magic SSO</a>
                                                </div>
                                            </details>
                                        ) : (
                                            <button type="button" title={`More actions for ${gym.name}`} aria-label={`More actions for ${gym.name}`}>
                                                <MoreVertical size={17} aria-hidden="true" />
                                            </button>
                                        )}
                                    </div>
                                </td>
                            </tr>
                        )) : (
                            <tr>
                                <td colSpan="8">
                                    <div className="ang-empty-state">
                                        <strong>No new gyms found</strong>
                                        <span>Adjust the search or filters and try again.</span>
                                        {hasActiveFilters ? <a href={routes?.new || '/admin/gyms/new'}>Clear filters</a> : null}
                                    </div>
                                </td>
                            </tr>
                        )}
                    </tbody>
                </table>
            </div>
            <Pagination pagination={pagination} table={table} />
        </section>
    );
}

function RecentActivity({ items }) {
    const activityItems = asArray(items);

    return (
        <aside className="ang-panel ang-activity-panel" aria-labelledby="ang-activity-title">
            <header>
                <h2 id="ang-activity-title">Recent Activity</h2>
                <a href="/admin/gyms">View All</a>
            </header>
            <div className="ang-activity-list">
                {activityItems.length > 0 ? activityItems.map((item) => {
                    const Icon = activityIcons[item.icon] || FileText;

                    return (
                        <article className={`ang-activity-item ${toneClass(item.tone)}`} key={`${item.label}-${item.time}`}>
                            <span>
                                <Icon size={17} aria-hidden="true" />
                            </span>
                            <div>
                                <strong>{item.label}</strong>
                                <small>{item.description}</small>
                            </div>
                            <time>{item.time}</time>
                        </article>
                    );
                }) : (
                    <div className="ang-activity-empty">
                        <span>
                            <Clock3 size={22} aria-hidden="true" />
                        </span>
                        <strong>No recent activity yet</strong>
                        <small>New gym actions will appear here.</small>
                    </div>
                )}
            </div>
            <a className="ang-activity-footer" href="/admin/gyms">
                View all activity
                <ChevronRight size={16} aria-hidden="true" />
            </a>
        </aside>
    );
}

const buildMagicSsoRequest = (gym) => ({
    loginUrl: gym?.actions?.ssoLogin || '',
    gymName: gym?.name || 'Selected Gym',
    gymInitials: gym?.initials || 'GY',
    ownerEmail: gym?.owner?.email || gym?.email || '',
    tenantUrl: gym?.hostnameUrl || '',
    serverName: gym?.server || 'Admin (local)',
});

function AdminNewGymsPage({ payload = {} }) {
    const [magicSsoRequest, setMagicSsoRequest] = useState(null);
    // The link in the row is signed for ten minutes from page load, so open
    // the modal, which asks for a fresh one, instead of following it.
    const openMagicSso = (event, gym) => {
        event.preventDefault();
        setMagicSsoRequest(buildMagicSsoRequest(gym));
    };

    return (
        <div className="admin-new-gyms-react">
            <PageHeader meta={payload.meta} routes={payload.routes} />

            <section className="ang-metrics-grid" aria-label="New gyms metrics">
                {asArray(payload.metrics).map((metric) => <MetricCard metric={metric} key={metric.id} />)}
            </section>

            <div className="ang-analytics-grid">
                <SignupChart chart={payload.signupChart} />
                <OnboardingFunnel steps={payload.onboardingFunnel} />
            </div>

            <div className="ang-content-grid">
                <main className="ang-main-stack">
                    <FiltersBar payload={payload} />
                    <NewGymsTable table={payload.table || {}} pagination={payload.pagination || {}} filters={payload.filters || {}} routes={payload.routes || {}} openMagicSso={openMagicSso} />
                </main>
                <RecentActivity items={payload.recentActivity} />
            </div>
            <MagicSsoModal request={magicSsoRequest} onClose={() => setMagicSsoRequest(null)} />
        </div>
    );
}

export const mountAdminNewGyms = (mountNode = document.getElementById('admin-new-gyms-root')) => {
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<AdminNewGymsPage payload={readPayload()} />);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => mountAdminNewGyms());
} else {
    mountAdminNewGyms();
}
