import React, { useState } from 'react';
import { createRoot } from 'react-dom/client';
import {
    AlertTriangle,
    ArrowDown,
    ArrowUp,
    Bookmark,
    Building2,
    CheckCircle2,
    ChevronDown,
    ChevronLeft,
    ChevronRight,
    CircleDollarSign,
    Clock3,
    Download,
    Edit3,
    Eye,
    Filter,
    MoreHorizontal,
    Plus,
    Rocket,
    Search,
    SlidersHorizontal,
} from 'lucide-react';
import { MagicSsoModal } from '../admin-shared/MagicSsoModal.jsx';
import '../../css/admin-gyms.css';

const metricIcons = {
    alert: AlertTriangle,
    building: Building2,
    check: CheckCircle2,
    clock: Clock3,
    money: CircleDollarSign,
    rocket: Rocket,
};

const insightColors = ['#1677ff', '#22c55e', '#8b5cf6'];

const asArray = (value) => (Array.isArray(value) ? value : []);

const readPayload = () => {
    const payloadNode = document.getElementById('admin-gyms-props');
    if (!payloadNode?.textContent) {
        return {};
    }

    try {
        return JSON.parse(payloadNode.textContent);
    } catch {
        return {};
    }
};

const updateQuery = (patch) => {
    const params = new URLSearchParams(window.location.search);

    Object.entries(patch).forEach(([key, value]) => {
        if (value === '' || value === null || value === undefined) {
            params.delete(key);
        } else {
            params.set(key, String(value));
        }
    });

    const query = params.toString();
    window.location.assign(query ? `${window.location.pathname}?${query}` : window.location.pathname);
};

const countryToFlag = (country) => {
    const code = String(country || '').trim().toUpperCase();
    if (!/^[A-Z]{2}$/.test(code)) {
        return '';
    }

    return String.fromCodePoint(...[...code].map((char) => 127397 + char.charCodeAt(0)));
};

const buildPoints = (values, width, height, padding = 4) => {
    const cleanValues = values.length > 0 ? values : [0];
    const max = Math.max(...cleanValues, 1);
    const min = Math.min(...cleanValues, 0);
    const range = Math.max(max - min, 1);
    const step = cleanValues.length > 1 ? (width - padding * 2) / (cleanValues.length - 1) : 0;

    return cleanValues.map((value, index) => {
        const x = padding + index * step;
        const y = height - padding - ((value - min) / range) * (height - padding * 2);

        return `${x.toFixed(2)},${y.toFixed(2)}`;
    }).join(' ');
};

const buildMagicSsoRequest = (gym) => ({
    loginUrl: gym?.actions?.ssoLogin || '',
    gymName: gym?.name || 'Selected Gym',
    gymInitials: gym?.initials || 'GY',
    ownerEmail: gym?.ownerEmail || gym?.email || '',
    tenantHostname: gym?.hostname || '',
    tenantUrl: gym?.hostnameUrl || '',
    serverName: gym?.server || 'Admin (local)',
    serverHealth: gym?.serverTone === 'local' ? 'Local node' : 'No data available',
    region: gym?.location || 'No data available',
    statusLabel: gym?.status?.label || 'Active',
    loginAsName: 'Software Admin',
    loginRoleLabel: 'Super Admin',
});

function ToolbarButton({ children, icon: Icon, primary = false, ...props }) {
    return (
        <button type="button" className={primary ? 'agy-button agy-button-primary' : 'agy-button'} {...props}>
            {Icon ? <Icon size={16} aria-hidden="true" /> : null}
            <span>{children}</span>
        </button>
    );
}

function MetricCard({ metric }) {
    const Icon = metricIcons[metric.icon] || Building2;
    const TrendIcon = metric.direction === 'down' ? ArrowDown : ArrowUp;
    const hasTrend = metric.trend && !['Unavailable', 'No billing data'].includes(metric.trend);

    return (
        <article className={`agy-metric-card tone-${metric.tone || 'blue'}`}>
            <div className="agy-metric-top">
                <span className="agy-metric-icon">
                    <Icon size={21} aria-hidden="true" />
                </span>
                <div>
                    <p>{metric.label}</p>
                    <strong>{metric.value}</strong>
                </div>
            </div>
            <div className={`agy-trend is-${metric.direction || 'flat'}`}>
                {metric.direction !== 'flat' ? <TrendIcon size={14} aria-hidden="true" /> : null}
                <span>{metric.trend}</span>
                <small>{hasTrend ? 'vs last 30 days' : 'real data unavailable'}</small>
            </div>
        </article>
    );
}

function DonutChart({ items }) {
    let cursor = 0;
    const stops = asArray(items).map((item, index) => {
        const start = cursor;
        const end = cursor + Number(item.percent || 0);
        cursor = end;
        const color = insightColors[index % insightColors.length];

        return `${color} ${start}% ${end}%`;
    });

    return (
        <div
            className="agy-donut"
            style={{ '--agy-donut': stops.length > 0 ? stops.join(', ') : '#dbeafe 0% 100%' }}
            aria-hidden="true"
        />
    );
}

function Sparkline({ values, large = false }) {
    const width = large ? 210 : 124;
    const height = large ? 92 : 56;
    const points = buildPoints(asArray(values), width, height, large ? 10 : 6);

    return (
        <svg className={large ? 'agy-sparkline is-large' : 'agy-sparkline'} viewBox={`0 0 ${width} ${height}`} role="img" aria-label="Growth trend">
            {large ? (
                <polygon points={`10,${height - 10} ${points} ${width - 10},${height - 10}`} aria-hidden="true" />
            ) : null}
            <polyline points={points} />
        </svg>
    );
}

function OperationalInsights({ insights }) {
    const distribution = asArray(insights?.serverDistribution);

    return (
        <section className="agy-panel agy-insights" aria-labelledby="agy-insights-title">
            <h2 id="agy-insights-title">Operational Insights</h2>
            <div className="agy-insights-grid">
                <article className="agy-insight-card agy-server-card">
                    <DonutChart items={distribution} />
                    <div>
                        <p>Server Distribution</p>
                        <small>By Region</small>
                        {distribution.length === 0 ? <small>No server data available</small> : (
                            <ul>
                                {distribution.map((item, index) => (
                                <li key={item.label}>
                                    <span style={{ '--dot': insightColors[index % insightColors.length] }} />
                                    <em>{item.label}</em>
                                    <strong>{item.percent}%</strong>
                                </li>
                                ))}
                            </ul>
                        )}
                    </div>
                </article>
                <ProgressInsight title="Custom Domain Adoption" value={insights?.customDomain?.percent ?? 0} label={insights?.customDomain?.label} />
                <ProgressInsight title="BYOD Setup Completion" value={insights?.byod?.percent ?? 0} label={insights?.byod?.label} />
                <article className="agy-insight-card agy-spark-card">
                    <div>
                        <p>Last 24h Signups</p>
                        <strong>{insights?.last24h?.value ?? 0}</strong>
                        <small><ArrowUp size={13} aria-hidden="true" /> {insights?.last24h?.trend ?? '0%'} vs yesterday</small>
                    </div>
                    <Sparkline values={insights?.last24h?.series} />
                </article>
            </div>
        </section>
    );
}

function ProgressInsight({ title, value, label }) {
    const clamped = Math.max(0, Math.min(Number(value || 0), 100));

    return (
        <article className="agy-insight-card agy-progress-card">
            <p>{title}</p>
            <strong>{clamped}%</strong>
            <small>{label || '0 / 0 gyms'}</small>
            <span className="agy-progress">
                <span style={{ width: `${clamped}%` }} />
            </span>
        </article>
    );
}

function FilterSelect({ label, name, value, children }) {
    return (
        <label className="agy-select-field">
            <span>{label}</span>
            <select name={name} defaultValue={value || ''}>
                {children}
            </select>
            <ChevronDown size={14} aria-hidden="true" />
        </label>
    );
}

function Filters({ payload }) {
    const filters = payload.filters || {};
    const routes = payload.routes || {};
    const options = payload.filterOptions || {};

    return (
        <section className="agy-panel agy-filter-panel">
            <form action={routes.index || '/admin/gyms'} method="GET">
                <div className="agy-filter-head">
                    <label className="agy-search-box">
                        <Search size={17} aria-hidden="true" />
                        <input
                            type="search"
                            name="search"
                            defaultValue={filters.search || ''}
                            placeholder="Search gyms, owner email, city, or domain..."
                        />
                    </label>
                    <div className="agy-filter-actions">
                        <button
                            type="button"
                            className="agy-button is-disabled"
                            disabled
                            title="Saved views are unavailable until a backend endpoint is added."
                        >
                            <span>Saved Views</span>
                            <ChevronDown size={15} aria-hidden="true" />
                        </button>
                        <button
                            type="button"
                            className="agy-button is-disabled"
                            disabled
                            title="Saving views is unavailable until a backend endpoint is added."
                        >
                            <Bookmark size={16} aria-hidden="true" />
                            <span>Save View</span>
                        </button>
                    </div>
                </div>

                <div className="agy-filter-grid">
                    <FilterSelect label="Status" name="status" value={filters.status}>
                        <option value="">All Statuses</option>
                        <option value="active">Active</option>
                        <option value="inactive">Inactive</option>
                        <option value="deleted">Soft Deleted</option>
                    </FilterSelect>
                    <FilterSelect label="Plan" name="plan" value={filters.plan}>
                        <option value="">All Plans</option>
                        <option value="pro">Pro</option>
                        <option value="starter">Starter</option>
                    </FilterSelect>
                    <FilterSelect label="Region" name="region" value={filters.region}>
                        <option value="">All Regions</option>
                        {asArray(options.regions).map((region) => (
                            <option value={region.value} key={region.value}>{region.label}</option>
                        ))}
                    </FilterSelect>
                    <FilterSelect label="Hosted On" name="server" value={filters.server}>
                        <option value="">All Servers</option>
                        {asArray(options.servers).map((server) => (
                            <option value={server.value} key={server.value}>{server.label}</option>
                        ))}
                    </FilterSelect>
                    <FilterSelect label="Custom Domain" name="custom_domain" value={filters.custom_domain}>
                        <option value="">All</option>
                        <option value="custom">Custom domain</option>
                        <option value="platform">Platform hostname</option>
                        <option value="missing">Missing hostname</option>
                    </FilterSelect>
                    <FilterSelect label="Subscription" name="subscription" value={filters.subscription}>
                        <option value="">All Types</option>
                        <option value="active">Active</option>
                        <option value="trial">Trial</option>
                        <option value="past_due">Past Due</option>
                        <option value="unpaid">Unpaid</option>
                    </FilterSelect>
                </div>

                <div className="agy-filter-foot">
                    <button
                        type="button"
                        className="agy-quiet-button is-disabled"
                        disabled
                        title="Additional filters require a backend saved-filter endpoint."
                    >
                        <Filter size={14} aria-hidden="true" />
                        <span>More Filters</span>
                        <ChevronDown size={14} aria-hidden="true" />
                    </button>
                    <a href={routes.index || '/admin/gyms'}>Clear all</a>
                    <span>{payload.table?.total ?? 0} results</span>
                    <button type="submit" className="agy-button agy-button-primary">
                        <Filter size={15} aria-hidden="true" />
                        <span>Apply Filters</span>
                    </button>
                </div>
            </form>
        </section>
    );
}

function StatusPill({ status }) {
    return <span className={`agy-pill is-${status?.tone || 'muted'}`}>{status?.label || 'Unknown'}</span>;
}

function PlanPill({ plan }) {
    return <span className={`agy-plan is-${plan?.tone || 'starter'}`}>{plan?.label || 'Starter'}</span>;
}

function GymsTable({ table, pagination, openMagicSso }) {
    const rows = asArray(table?.rows);

    return (
        <section className="agy-panel agy-table-panel">
            <div className="agy-table-scroll">
                <table className="agy-table">
                    <thead>
                        <tr>
                            <th className="agy-check"><input type="checkbox" aria-label="Select all gyms" /></th>
                            <th>Gym</th>
                            <th>Hostname / Server</th>
                            <th>Location</th>
                            <th>Users</th>
                            <th>Memberships</th>
                            <th>Plan</th>
                            <th>Status</th>
                            <th>Created</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        {rows.length > 0 ? rows.map((gym) => (
                            <tr key={gym.id}>
                                <td className="agy-check"><input type="checkbox" aria-label={`Select ${gym.name}`} /></td>
                                <td>
                                    <div className="agy-gym-cell">
                                        <span className="agy-avatar">{gym.initials}</span>
                                        <div>
                                            <strong title={gym.name}>{gym.name}</strong>
                                            <small title={gym.email}>{gym.email}</small>
                                        </div>
                                    </div>
                                </td>
                                <td>
                                    <div className="agy-host-cell">
                                        {gym.hostnameUrl ? (
                                            <a href={gym.hostnameUrl} target="_blank" rel="noreferrer" title={gym.hostname}>{gym.hostname}</a>
                                        ) : (
                                            <span title={gym.hostname || ''}>{gym.hostname || '-'}</span>
                                        )}
                                        <small><span /> <em title={gym.server}>{gym.server}</em></small>
                                    </div>
                                </td>
                                <td>
                                    <span className="agy-location">
                                        <span>{countryToFlag(gym.country)}</span>
                                        <em title={gym.location}>{gym.location}</em>
                                    </span>
                                </td>
                                <td>{gym.users}</td>
                                <td>
                                    <strong className="agy-count">{gym.memberships}</strong>
                                    <small className="agy-subcount">active</small>
                                </td>
                                <td><PlanPill plan={gym.plan} /></td>
                                <td><StatusPill status={gym.status} /></td>
                                <td>{gym.created}</td>
                                <td>
                                    <div className="agy-row-actions">
                                        {gym.actions?.view ? <a href={gym.actions.view}><Eye size={14} aria-hidden="true" /> View</a> : <span>Deleted</span>}
                                        {gym.actions?.edit ? <a href={gym.actions.edit}><Edit3 size={14} aria-hidden="true" /> Edit</a> : null}
                                        {gym.actions?.ssoLogin ? (
                                            <a
                                                className="agy-sso-action"
                                                href={gym.actions.ssoLogin}
                                                onClick={(event) => {
                                                    event.preventDefault();
                                                    openMagicSso(gym);
                                                }}
                                                aria-label={`SSO login for ${gym.name}`}
                                                title="SSO login"
                                            >
                                                <MoreHorizontal size={17} aria-hidden="true" />
                                            </a>
                                        ) : (
                                            <button
                                                type="button"
                                                className="agy-sso-action is-disabled"
                                                aria-label={`SSO login unavailable for ${gym.name}`}
                                                title="No tenant hostname configured"
                                                disabled
                                            >
                                                <MoreHorizontal size={17} aria-hidden="true" />
                                            </button>
                                        )}
                                    </div>
                                </td>
                            </tr>
                        )) : (
                            <tr>
                                <td colSpan="10">
                                    <div className="agy-empty">
                                        <strong>No gyms found</strong>
                                        <span>Adjust the search or filters and try again.</span>
                                    </div>
                                </td>
                            </tr>
                        )}
                    </tbody>
                </table>
            </div>
            <Pagination pagination={pagination} />
        </section>
    );
}

function Pagination({ pagination }) {
    const pages = asArray(pagination?.pages);

    return (
        <div className="agy-pagination">
            <div>
                <span>Show</span>
                <select
                    value={pagination?.perPage || 25}
                    onChange={(event) => updateQuery({ per_page: event.target.value, page: 1 })}
                    aria-label="Rows per page"
                >
                    <option value="10">10</option>
                    <option value="25">25</option>
                    <option value="50">50</option>
                    <option value="100">100</option>
                </select>
                <span>per page</span>
            </div>
            <nav aria-label="Pagination">
                <a className={!pagination?.prevUrl ? 'is-disabled' : ''} href={pagination?.prevUrl || '#'} aria-label="Previous page">
                    <ChevronLeft size={16} aria-hidden="true" />
                </a>
                {pages.map((page) => (
                    <a className={page.current ? 'is-current' : ''} href={page.url} key={page.page}>{page.page}</a>
                ))}
                <a className={!pagination?.nextUrl ? 'is-disabled' : ''} href={pagination?.nextUrl || '#'} aria-label="Next page">
                    <ChevronRight size={16} aria-hidden="true" />
                </a>
            </nav>
        </div>
    );
}

function SidePanel({ sidebar, routes }) {
    const growthValues = asArray(sidebar?.growth?.series).map((point) => point.value);

    return (
        <aside className="agy-side-stack">
            <section className="agy-panel agy-side-card">
                <header>
                    <h2>Recent Signups</h2>
                    <a href={routes?.index || '/admin/gyms'}>View all</a>
                </header>
                <div className="agy-signup-list">
                    {asArray(sidebar?.recentSignups).length === 0 ? (
                        <div className="agy-empty is-compact">No recent signups.</div>
                    ) : asArray(sidebar?.recentSignups).map((signup) => (
                        <div className="agy-signup" key={`${signup.name}-${signup.relative}`}>
                            <span className="agy-avatar is-small">{signup.initials}</span>
                            <div>
                                <strong>{signup.name}</strong>
                                <small>{signup.location}</small>
                            </div>
                            <time>{signup.relative}</time>
                        </div>
                    ))}
                </div>
            </section>

            <section className="agy-panel agy-side-card">
                <header>
                    <h2>Action Required <span>{sidebar?.actionRequired?.badge ?? 0}</span></h2>
                    <ChevronRight size={17} aria-hidden="true" />
                </header>
                <div className="agy-action-list">
                    {asArray(sidebar?.actionRequired?.items).map((item) => (
                        <div className={`agy-action-item tone-${item.tone || 'orange'}`} key={item.label}>
                            <AlertTriangle size={16} aria-hidden="true" />
                            <div>
                                <strong>{item.label}</strong>
                                <small>{item.description}</small>
                            </div>
                        </div>
                    ))}
                </div>
            </section>

            <section className="agy-panel agy-side-card">
                <h2>Infrastructure Health</h2>
                <p className="agy-good">{sidebar?.infrastructure?.status || 'All systems operational'}</p>
                <div className="agy-health-list">
                    {asArray(sidebar?.infrastructure?.items).map((item) => (
                        <div className="agy-health-row" key={item.label}>
                            <span />
                            <strong>{item.label}</strong>
                            <em>{item.status}</em>
                        </div>
                    ))}
                </div>
                <a className="agy-panel-link" href={routes?.infrastructure || '/admin/servers'}>View Infrastructure <ChevronRight size={14} aria-hidden="true" /></a>
            </section>

            <section className="agy-panel agy-side-card agy-growth-card">
                <header>
                    <h2>Gym Growth (30 Days)</h2>
                    <span className={`agy-trend is-${sidebar?.growth?.direction || 'flat'}`}>
                        <ArrowUp size={13} aria-hidden="true" /> {sidebar?.growth?.trend || '0%'}
                    </span>
                </header>
                <strong>{sidebar?.growth?.total || '0'}</strong>
                <small>Total Gyms</small>
                <Sparkline values={growthValues} large />
                <div className="agy-chart-labels">
                    {asArray(sidebar?.growth?.series).slice(0, 3).map((point) => <span key={point.label}>{point.label}</span>)}
                </div>
            </section>
        </aside>
    );
}

function AdminGymsPage({ payload = {} }) {
    const routes = payload.routes || {};
    const [magicSsoRequest, setMagicSsoRequest] = useState(null);
    const scrollToFilters = () => {
        document.querySelector('.agy-filter-panel input[name="search"]')?.focus();
    };
    const openMagicSso = (gym) => {
        if (!gym?.actions?.ssoLogin) {
            return;
        }

        setMagicSsoRequest(buildMagicSsoRequest(gym));
    };

    return (
        <div className="admin-gyms-react">
            <header className="agy-page-header">
                <div>
                    <h1>{payload.meta?.title || 'All Gyms'}</h1>
                    <p>{payload.meta?.subtitle || 'Manage and monitor all signed-up gyms across the platform.'}</p>
                </div>
                <div className="agy-header-actions">
                    <ToolbarButton icon={Download} disabled title="All-gyms export endpoint is not available yet.">
                        Export
                    </ToolbarButton>
                    <ToolbarButton icon={SlidersHorizontal} onClick={scrollToFilters}>Filters</ToolbarButton>
                    <a className="agy-button agy-button-primary" href={routes.create || '/admin/gyms/create'}>
                        <Plus size={16} aria-hidden="true" />
                        <span>Add New Gym</span>
                    </a>
                </div>
            </header>

            <section className="agy-metric-grid" aria-label="Gym metrics">
                {asArray(payload.metrics).map((metric) => <MetricCard metric={metric} key={metric.id} />)}
            </section>

            <main className="agy-main-stack">
                <Filters payload={payload} />
                <GymsTable table={payload.table || {}} pagination={payload.pagination || {}} openMagicSso={openMagicSso} />
            </main>

            <OperationalInsights insights={payload.insights || {}} />
            <SidePanel sidebar={payload.sidebar || {}} routes={routes} />
            <MagicSsoModal request={magicSsoRequest} onClose={() => setMagicSsoRequest(null)} />
        </div>
    );
}

export const mountAdminGyms = (mountNode = document.getElementById('admin-gyms-root')) => {
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<AdminGymsPage payload={readPayload()} />);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => mountAdminGyms());
} else {
    mountAdminGyms();
}
