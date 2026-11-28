import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { createRoot } from 'react-dom/client';
import {
    AlertCircle,
    BarChart3,
    Calendar,
    ChevronLeft,
    ChevronRight,
    Copy,
    Edit3,
    ExternalLink,
    Filter,
    Loader2,
    Mail,
    MessageSquare,
    MoreHorizontal,
    Pause,
    Play,
    Plus,
    Save,
    Search,
    SlidersHorizontal,
    Trash2,
    TrendingUp,
    X,
    Zap,
} from 'lucide-react';
import {
    Area,
    AreaChart,
    CartesianGrid,
    Cell,
    Pie,
    PieChart,
    ResponsiveContainer,
    Tooltip as RechartsTooltip,
    XAxis,
    YAxis,
} from 'recharts';
import '../../css/reach-automations.css';

const asArray = (value) => (Array.isArray(value) ? value : []);
const asObject = (value) => (value && typeof value === 'object' && !Array.isArray(value) ? value : {});

const readPayload = () => {
    const payloadNode = document.getElementById('reach-automations-props');
    if (!payloadNode?.textContent) {
        return {};
    }

    try {
        return JSON.parse(payloadNode.textContent);
    } catch (error) {
        console.error('Unable to parse Reach Automations payload.', error);
        return {};
    }
};

const readCurrentTheme = () => {
    try {
        const stored = window.localStorage.getItem('gym-software-theme') || window.localStorage.getItem('theme');
        if (stored === 'dark' || stored === 'light') {
            return stored;
        }
    } catch {
        // Storage can be unavailable in private contexts.
    }

    return document.documentElement.classList.contains('dark') ? 'dark' : 'light';
};

function useThemeName() {
    const [theme, setTheme] = useState(readCurrentTheme);

    useEffect(() => {
        const syncTheme = (event) => {
            setTheme(event?.detail?.theme || readCurrentTheme());
        };

        window.addEventListener('theme:changed', syncTheme);

        return () => window.removeEventListener('theme:changed', syncTheme);
    }, []);

    return theme;
}

const formatNumber = (value) => new Intl.NumberFormat().format(Number(value || 0));
const formatPercent = (value) => `${Number(value || 0).toFixed(1)}%`;

const formatShowingRange = (page, perPage, total) => {
    if (total <= 0) {
        return 'Showing 0 results';
    }

    const start = (page - 1) * perPage + 1;
    const end = Math.min(total, page * perPage);

    return `Showing ${start} to ${end} of ${total} results`;
};

const slugifyKey = (value) => String(value || '')
    .trim()
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, '_')
    .replace(/^_+|_+$/g, '')
    .replace(/_+/g, '_');

const trendLabel = (trend) => {
    if (!trend) {
        return 'No prior data';
    }

    if (typeof trend === 'string') {
        return trend;
    }

    return trend.label || 'No prior data';
};

const api = async (method, url, data = undefined) => {
    if (!url || url === '#') {
        throw new Error('This action is not wired to a backend route.');
    }

    if (window.axios) {
        const response = await window.axios.request({ method, url, data });

        return response.data;
    }

    const response = await fetch(url, {
        method: method.toUpperCase(),
        headers: {
            'Content-Type': 'application/json',
            'Accept': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '',
        },
        body: data === undefined ? undefined : JSON.stringify(data),
    });

    const payload = await response.json().catch(() => ({}));
    if (!response.ok) {
        const error = new Error(payload.message || 'Request failed.');
        error.response = { data: payload, status: response.status };
        throw error;
    }

    return payload;
};

const errorMessage = (error) => {
    const errors = error?.response?.data?.errors;
    if (errors && typeof errors === 'object') {
        const first = Object.values(errors)[0];
        if (Array.isArray(first)) {
            return first[0];
        }
    }

    return error?.response?.data?.message || error?.message || 'Something went wrong.';
};

const normalizePayload = (payload) => {
    const templates = asObject(payload.templates);
    const emailTemplates = Array.isArray(payload.templates)
        ? payload.templates
        : asArray(templates.email);
    const automations = asArray(payload.automations).length > 0
        ? asArray(payload.automations)
        : asArray(payload.workflows);

    return {
        ...payload,
        automations,
        templates: {
            email: emailTemplates,
            sms: asArray(templates.sms),
        },
    };
};

function ActionButton({ children, icon: Icon, primary = false, danger = false, iconOnly = false, className = '', ...props }) {
    return (
        <button
            type="button"
            className={`ra-button ${primary ? 'is-primary' : ''} ${danger ? 'is-danger' : ''} ${iconOnly ? 'is-icon' : ''} ${className}`}
            {...props}
        >
            {Icon ? <Icon size={16} aria-hidden="true" /> : null}
            {iconOnly ? null : <span>{children}</span>}
        </button>
    );
}

function EmptyState({ title = 'Nothing here yet', detail = 'Records will appear here when they exist.' }) {
    return (
        <div className="ra-empty-state">
            <strong>{title}</strong>
            <span>{detail}</span>
        </div>
    );
}

function LoadingState({ label = 'Loading automations' }) {
    return (
        <div className="ra-state-panel">
            <Loader2 size={18} aria-hidden="true" />
            <span>{label}</span>
        </div>
    );
}

function ErrorState({ message, onRetry }) {
    return (
        <div className="ra-state-panel is-error" role="alert">
            <AlertCircle size={18} aria-hidden="true" />
            <span>{message || 'Unable to load automations.'}</span>
            {onRetry ? (
                <button type="button" onClick={onRetry}>Retry</button>
            ) : null}
        </div>
    );
}

function AutomationMetricCards({ metrics }) {
    const metricObject = asObject(metrics);
    const legacyMetrics = Array.isArray(metrics) ? metrics : null;
    const cards = legacyMetrics || [
        {
            id: 'active',
            label: 'Active Automations',
            value: formatNumber(metricObject.activeAutomations),
            helper: trendLabel(metricObject.activeAutomationsTrend),
            icon: Zap,
            tone: 'blue',
        },
        {
            id: 'email',
            label: 'Emails Sent',
            value: formatNumber(metricObject.emailsSent),
            helper: trendLabel(metricObject.emailsSentTrend),
            icon: Mail,
            tone: 'blue',
        },
        {
            id: 'sms',
            label: 'SMS Sent',
            value: formatNumber(metricObject.smsSent),
            helper: trendLabel(metricObject.smsSentTrend),
            icon: MessageSquare,
            tone: 'green',
        },
        {
            id: 'engagement',
            label: 'Engagement Rate',
            value: formatPercent(metricObject.engagementRate),
            helper: metricObject.hasOpenTracking ? trendLabel(metricObject.engagementRateTrend) : 'No open tracking yet',
            icon: TrendingUp,
            tone: 'purple',
        },
    ];

    return (
        <section className="ra-metric-grid" aria-label="Automation summary">
            {cards.map((metric) => {
                const iconLookup = { mail: Mail, message: MessageSquare, trend: TrendingUp, zap: Zap };
                const Icon = typeof metric.icon === 'function' ? metric.icon : iconLookup[metric.icon] || Zap;

                return (
                    <article className={`ra-metric-card tone-${metric.tone || 'blue'}`} key={metric.id || metric.label}>
                        <div>
                            <p>{metric.label}</p>
                            <strong>{metric.value}</strong>
                            <small className={metric.helper?.startsWith('-') ? 'is-negative' : ''}>{metric.helper}</small>
                        </div>
                        <span className="ra-metric-icon">
                            <Icon size={20} aria-hidden="true" />
                        </span>
                    </article>
                );
            })}
        </section>
    );
}

const CHART_SERIES = [
    { key: 'emailsSent', label: 'Emails Sent', color: 'var(--ra-chart-1)' },
    { key: 'opened', label: 'Opens', color: 'var(--ra-chart-2)' },
    { key: 'smsSent', label: 'SMS Sent', color: 'var(--ra-chart-3)' },
    { key: 'failed', label: 'Failed', color: 'var(--ra-chart-4)' },
];

const STATUS_DONUT_COLORS = {
    active: 'var(--ra-green)',
    paused: 'var(--ra-amber)',
    draft: 'var(--ra-faint)',
};

const shortChartDate = (value) => {
    const date = new Date(`${value}T00:00:00`);

    return Number.isNaN(date.getTime())
        ? value
        : date.toLocaleDateString('en-GB', { day: 'numeric', month: 'short' });
};

function PerformanceChartTooltip({ active, payload, label }) {
    if (!active || !payload?.length) {
        return null;
    }

    return (
        <div className="ra-chart-tooltip" role="status">
            <p>{shortChartDate(label)}</p>
            {payload.map((entry) => (
                <div key={entry.dataKey}>
                    <span className="ra-legend-dot" style={{ background: entry.stroke }} aria-hidden="true" />
                    <span>{CHART_SERIES.find((series) => series.key === entry.dataKey)?.label || entry.dataKey}</span>
                    <strong>{formatNumber(entry.value)}</strong>
                </div>
            ))}
        </div>
    );
}

function AutomationPerformancePanel({ series, rangeDays, onRangeChange, loading }) {
    const days = asArray(series?.days);
    const totals = asObject(series?.totals);
    const hasData = days.some((day) => CHART_SERIES.some((entry) => Number(day[entry.key] || 0) > 0));

    return (
        <article className="ra-chart-card">
            <header className="ra-chart-head">
                <h2>Automation Performance</h2>
                <label className="ra-range-select">
                    <span className="sr-only">Date range</span>
                    <select
                        value={rangeDays}
                        disabled={loading}
                        onChange={(event) => onRangeChange(Number(event.target.value))}
                    >
                        <option value={7}>Last 7 days</option>
                        <option value={30}>Last 30 days</option>
                        <option value={90}>Last 90 days</option>
                    </select>
                </label>
            </header>
            <ul className="ra-chart-legend">
                {CHART_SERIES.map((entry) => (
                    <li key={entry.key}>
                        <span className="ra-legend-dot" style={{ background: entry.color }} aria-hidden="true" />
                        <span>{entry.label}</span>
                        <strong>{formatNumber(totals[entry.key])}</strong>
                    </li>
                ))}
            </ul>
            {hasData ? (
                <ResponsiveContainer width="100%" height={230}>
                    <AreaChart data={days} margin={{ top: 6, right: 4, bottom: 0, left: 4 }}>
                        <defs>
                            {CHART_SERIES.map((entry) => (
                                <linearGradient id={`ra-fill-${entry.key}`} x1="0" y1="0" x2="0" y2="1" key={entry.key}>
                                    <stop offset="0%" stopColor={entry.color} stopOpacity={0.18} />
                                    <stop offset="100%" stopColor={entry.color} stopOpacity={0.02} />
                                </linearGradient>
                            ))}
                        </defs>
                        <CartesianGrid strokeDasharray="3 3" stroke="var(--ra-border)" vertical={false} />
                        <XAxis
                            dataKey="date"
                            tickFormatter={shortChartDate}
                            tick={{ fill: 'var(--ra-faint)', fontSize: 11 }}
                            tickLine={false}
                            axisLine={false}
                            minTickGap={32}
                        />
                        <YAxis
                            allowDecimals={false}
                            tick={{ fill: 'var(--ra-faint)', fontSize: 11 }}
                            tickLine={false}
                            axisLine={false}
                            width={44}
                        />
                        <RechartsTooltip
                            content={<PerformanceChartTooltip />}
                            cursor={{ stroke: 'var(--ra-faint)', strokeDasharray: '3 3' }}
                        />
                        {CHART_SERIES.map((entry) => (
                            <Area
                                type="monotone"
                                dataKey={entry.key}
                                stroke={entry.color}
                                strokeWidth={2}
                                fill={`url(#ra-fill-${entry.key})`}
                                isAnimationActive={false}
                                key={entry.key}
                            />
                        ))}
                    </AreaChart>
                </ResponsiveContainer>
            ) : (
                <EmptyState title="No sends in this period" detail="Email and SMS activity will chart here once automations run." />
            )}
        </article>
    );
}

function StatusBreakdownPanel({ breakdown }) {
    const segments = asArray(breakdown?.segments);
    const total = Number(breakdown?.total || 0);
    const chartSegments = segments.filter((segment) => segment.count > 0);
    const donutData = chartSegments.length > 0
        ? chartSegments
        : [{ key: 'none', label: 'None yet', count: 1, pct: 0 }];

    return (
        <article className="ra-chart-card ra-donut-card">
            <header className="ra-chart-head">
                <h2>By Status</h2>
            </header>
            <div className="ra-donut-wrap">
                <ResponsiveContainer width="100%" height={180}>
                    <PieChart>
                        <Pie
                            data={donutData}
                            dataKey="count"
                            nameKey="label"
                            innerRadius="72%"
                            outerRadius="100%"
                            paddingAngle={chartSegments.length > 1 ? 2 : 0}
                            stroke="none"
                            isAnimationActive={false}
                        >
                            {donutData.map((segment) => (
                                <Cell
                                    key={segment.key}
                                    fill={STATUS_DONUT_COLORS[segment.key] || 'var(--ra-border-strong)'}
                                />
                            ))}
                        </Pie>
                    </PieChart>
                </ResponsiveContainer>
                <div className="ra-donut-center">
                    <strong>{formatNumber(total)}</strong>
                    <span>Total</span>
                </div>
            </div>
            <ul className="ra-donut-legend">
                {segments.map((segment) => (
                    <li key={segment.key}>
                        <span
                            className="ra-legend-dot"
                            style={{ background: STATUS_DONUT_COLORS[segment.key] || 'var(--ra-border-strong)' }}
                            aria-hidden="true"
                        />
                        <span>{segment.label}</span>
                        <strong>{segment.count} ({segment.pct}%)</strong>
                    </li>
                ))}
            </ul>
        </article>
    );
}

function AutomationTabs({ tabs, activeTab, onChange }) {
    return (
        <nav className="ra-tabs" aria-label="Automation filters">
            {asArray(tabs).map((tab) => (
                <button
                    type="button"
                    className={activeTab === tab.id ? 'is-active' : ''}
                    onClick={() => onChange(tab.id)}
                    key={tab.id}
                >
                    <span>{tab.label}</span>
                    <em>{tab.count}</em>
                </button>
            ))}
        </nav>
    );
}

function AutomationFilters({
    activeTab,
    channelFilter,
    dateFrom,
    dateTo,
    filters,
    filtersOpen,
    search,
    statusFilter,
    triggerFilter,
    tabs,
    onActiveTabChange,
    onApplyDateRange,
    onChannelFilterChange,
    onDateFromChange,
    onDateToChange,
    onFiltersOpenChange,
    onSearchChange,
    onStatusFilterChange,
    onTriggerFilterChange,
}) {
    return (
        <div className="ra-workflows-toolbar">
            <div className="ra-toolbar-main">
                <AutomationTabs tabs={tabs} activeTab={activeTab} onChange={onActiveTabChange} />
                <div className="ra-toolbar-controls">
                    <label className="ra-search">
                        <Search size={15} aria-hidden="true" />
                        <input
                            type="search"
                            value={search}
                            placeholder="Search automations..."
                            onChange={(event) => onSearchChange(event.target.value)}
                        />
                    </label>
                    <ActionButton
                        icon={Filter}
                        className={filtersOpen ? 'is-selected' : ''}
                        onClick={() => onFiltersOpenChange(!filtersOpen)}
                    >
                        Filters
                    </ActionButton>
                </div>
            </div>
            {filtersOpen ? (
                <div className="ra-filter-strip">
                    <label>
                        <span>Status</span>
                        <select value={statusFilter} onChange={(event) => onStatusFilterChange(event.target.value)}>
                            {asArray(filters.availableStatuses).map((status) => (
                                <option value={status.id} key={status.id}>{status.label}</option>
                            ))}
                        </select>
                    </label>
                    <label>
                        <span>Channel</span>
                        <select value={channelFilter} onChange={(event) => onChannelFilterChange(event.target.value)}>
                            {asArray(filters.availableChannels).map((channel) => (
                                <option value={channel.id} key={channel.id}>{channel.label}</option>
                            ))}
                        </select>
                    </label>
                    <label>
                        <span>Trigger</span>
                        <select value={triggerFilter} onChange={(event) => onTriggerFilterChange(event.target.value)}>
                            <option value="all">All triggers</option>
                            {asArray(filters.availableTriggers).map((trigger) => (
                                <option value={trigger.id} key={trigger.id}>{trigger.label}</option>
                            ))}
                        </select>
                    </label>
                    <label>
                        <span>From</span>
                        <input type="date" value={dateFrom} onChange={(event) => onDateFromChange(event.target.value)} />
                    </label>
                    <label>
                        <span>To</span>
                        <input type="date" value={dateTo} onChange={(event) => onDateToChange(event.target.value)} />
                    </label>
                    <ActionButton icon={Calendar} onClick={onApplyDateRange}>Apply</ActionButton>
                </div>
            ) : null}
        </div>
    );
}

function AutomationChannelBadge({ channel }) {
    const Icon = channel === 'sms' ? MessageSquare : Mail;

    return (
        <span className={`ra-channel-pill is-${channel}`} title={channel.toUpperCase()}>
            <Icon size={13} aria-hidden="true" />
            <span>{channel.toUpperCase()}</span>
        </span>
    );
}

function AutomationStatusBadge({ workflow, isSaving, onToggle }) {
    const statusClass = workflow.is_wired === false ? 'not-wired' : workflow.status;
    const label = workflow.statusLabel || (workflow.enabled ? 'Active' : 'Paused');

    return (
        <button
            type="button"
            className={`ra-status-pill is-${statusClass}`}
            aria-pressed={workflow.enabled}
            disabled={isSaving}
            onClick={() => onToggle(workflow)}
        >
            {isSaving ? 'Saving...' : label}
        </button>
    );
}

function AutomationTemplateSelect({ workflow, templates, isSaving, onChange, onEditTemplate }) {
    const channels = asArray(workflow.channels);
    const showEmail = channels.includes('email');
    const showSms = channels.includes('sms');

    return (
        <div className="ra-template-selectors">
            {showEmail ? (
                <label>
                    <span>Email template</span>
                    <select
                        value={workflow.email_template_id || ''}
                        disabled={isSaving}
                        onChange={(event) => onChange(workflow, {
                            email_template_id: event.target.value ? Number(event.target.value) : null,
                        })}
                    >
                        <option value="">No email template</option>
                        {asArray(templates.email).map((template) => (
                            <option value={template.id} key={template.id}>{template.name}</option>
                        ))}
                    </select>
                </label>
            ) : null}
            {showSms ? (
                <label>
                    <span>SMS template</span>
                    <select
                        value={workflow.sms_template_id || ''}
                        disabled={isSaving}
                        onChange={(event) => onChange(workflow, {
                            sms_template_id: event.target.value ? Number(event.target.value) : null,
                        })}
                    >
                        <option value="">No SMS template</option>
                        {asArray(templates.sms).map((template) => (
                            <option value={template.id} key={template.id}>{template.name}</option>
                        ))}
                    </select>
                </label>
            ) : null}
            <button type="button" className="ra-template-edit" onClick={() => onEditTemplate(workflow)}>
                <ExternalLink size={13} aria-hidden="true" />
                <span>Edit template</span>
            </button>
        </div>
    );
}

function AutomationRowActions({
    isMenuOpen,
    isSaving,
    onAnalytics,
    onDelete,
    onDuplicate,
    onMenuToggle,
    onToggle,
    workflow,
}) {
    return (
        <div className="ra-row-actions">
            <ActionButton
                icon={BarChart3}
                iconOnly
                aria-label={`${workflow.name || workflow.title} analytics`}
                title={`${workflow.name || workflow.title} analytics`}
                onClick={() => onAnalytics(workflow)}
            />
            <ActionButton
                icon={workflow.enabled ? Pause : Play}
                iconOnly
                disabled={isSaving}
                aria-label={workflow.enabled ? `Pause ${workflow.name || workflow.title}` : `Resume ${workflow.name || workflow.title}`}
                title={workflow.enabled ? 'Pause automation' : 'Resume automation'}
                onClick={() => onToggle(workflow)}
            />
            <ActionButton
                icon={MoreHorizontal}
                iconOnly
                aria-label={`${workflow.name || workflow.title} options`}
                title={`${workflow.name || workflow.title} options`}
                onClick={() => onMenuToggle(isMenuOpen ? '' : workflow.key)}
            />
            {isMenuOpen ? (
                <div className="ra-action-menu">
                    <a href={workflow.routes?.edit || '#'}><Edit3 size={14} aria-hidden="true" /> Edit automation</a>
                    <button type="button" onClick={() => onDuplicate(workflow)} disabled={isSaving}>
                        <Copy size={14} aria-hidden="true" /> Duplicate automation
                    </button>
                    <button type="button" onClick={() => onToggle(workflow)} disabled={isSaving}>
                        {workflow.enabled ? <Pause size={14} aria-hidden="true" /> : <Play size={14} aria-hidden="true" />}
                        {workflow.enabled ? 'Pause automation' : 'Resume automation'}
                    </button>
                    <a href={workflow.routes?.logs || '#'}><SlidersHorizontal size={14} aria-hidden="true" /> View logs</a>
                    <button
                        type="button"
                        className="is-danger"
                        disabled={Boolean(workflow.is_system) || isSaving}
                        title={workflow.deleteDisabledReason || ''}
                        onClick={() => onDelete(workflow)}
                    >
                        <Trash2 size={14} aria-hidden="true" /> Delete automation
                    </button>
                </div>
            ) : null}
        </div>
    );
}

function AutomationPerformanceCell({ performance }) {
    const stats = asObject(performance);
    const hasSends = Number(stats.sent || 0) > 0;

    return (
        <div className="ra-performance-stats">
            <div>
                <span>Sent</span>
                <strong>{hasSends ? formatNumber(stats.sent) : '-'}</strong>
            </div>
            <div>
                <span>Open Rate</span>
                <strong>{hasSends && stats.openRate !== null ? formatPercent(stats.openRate) : '-'}</strong>
            </div>
            <div>
                <span>Delivered</span>
                <strong>{hasSends && stats.deliveredRate !== null ? formatPercent(stats.deliveredRate) : '-'}</strong>
            </div>
        </div>
    );
}

function AutomationWorkflowTable({
    automations,
    isAdmin,
    openMenuKey,
    savingKeys,
    templates,
    onAnalytics,
    onDelete,
    onDuplicate,
    onEditTemplate,
    onMenuToggle,
    onTemplateChange,
    onToggle,
}) {
    const columnCount = 7;

    return (
        <div className="ra-table-scroll">
            <table className={`ra-workflows-table ${isAdmin ? 'is-admin' : ''}`}>
                <thead>
                    <tr>
                        <th>Automation</th>
                        <th>Channel</th>
                        <th>Status</th>
                        <th>Trigger</th>
                        {isAdmin ? <th>Performance</th> : <th>Templates</th>}
                        {isAdmin ? <th>Last Edited</th> : <th>Performance</th>}
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    {automations.length > 0 ? automations.map((workflow) => (
                        <tr key={workflow.id || workflow.key}>
                            <td>
                                <strong>{workflow.name || workflow.title}</strong>
                                <span>{workflow.description}</span>
                                <small>{workflow.key}</small>
                                {workflow.is_wired === false || workflow.wired === false ? <em>Not wired yet</em> : null}
                            </td>
                            <td>
                                <div className="ra-channel-stack">
                                    {asArray(workflow.channels).map((channel) => (
                                        <AutomationChannelBadge channel={channel} key={channel} />
                                    ))}
                                </div>
                            </td>
                            <td>
                                <AutomationStatusBadge
                                    workflow={workflow}
                                    isSaving={savingKeys.has(workflow.key)}
                                    onToggle={onToggle}
                                />
                            </td>
                            <td>{workflow.trigger || workflow.trigger_event}</td>
                            {isAdmin ? null : (
                                <td>
                                    <AutomationTemplateSelect
                                        workflow={workflow}
                                        templates={templates}
                                        isSaving={savingKeys.has(workflow.key)}
                                        onChange={onTemplateChange}
                                        onEditTemplate={onEditTemplate}
                                    />
                                </td>
                            )}
                            {isAdmin ? (
                                <td>
                                    <AutomationPerformanceCell performance={workflow.performance} />
                                </td>
                            ) : (
                                <td>
                                    <div className="ra-performance">
                                        <strong>{workflow.performance?.value || '-'}</strong>
                                        <span>{workflow.performance?.label || 'No data'}</span>
                                    </div>
                                </td>
                            )}
                            {isAdmin ? (
                                <td>
                                    <div className="ra-last-edited">
                                        <strong>{workflow.lastEditedLabel || '-'}</strong>
                                        <span>by {workflow.lastEditedBy || 'System'}</span>
                                    </div>
                                </td>
                            ) : null}
                            <td>
                                <AutomationRowActions
                                    workflow={workflow}
                                    isMenuOpen={openMenuKey === workflow.key}
                                    isSaving={savingKeys.has(workflow.key)}
                                    onAnalytics={onAnalytics}
                                    onDelete={onDelete}
                                    onDuplicate={onDuplicate}
                                    onMenuToggle={onMenuToggle}
                                    onToggle={onToggle}
                                />
                            </td>
                        </tr>
                    )) : (
                        <tr>
                            <td colSpan={columnCount}>
                                <EmptyState title="No automations found" detail="Try another search or filter." />
                            </td>
                        </tr>
                    )}
                </tbody>
            </table>
        </div>
    );
}

function PaginationControls({ page, perPage, total, onPageChange }) {
    const pageCount = Math.max(1, Math.ceil(total / perPage));

    return (
        <div className="ra-table-footer">
            <span>{formatShowingRange(page, perPage, total)}</span>
            <div className="ra-pagination">
                <button
                    type="button"
                    className="ra-pagination-button"
                    disabled={page <= 1}
                    aria-label="Previous page"
                    onClick={() => onPageChange(Math.max(1, page - 1))}
                >
                    <ChevronLeft size={15} aria-hidden="true" />
                </button>
                {Array.from({ length: Math.min(pageCount, 5) }).map((_, index) => {
                    const nextPage = index + 1;

                    return (
                        <button
                            type="button"
                            className={`ra-pagination-button ${page === nextPage ? 'is-active' : ''}`}
                            onClick={() => onPageChange(nextPage)}
                            key={nextPage}
                        >
                            {nextPage}
                        </button>
                    );
                })}
                <button
                    type="button"
                    className="ra-pagination-button"
                    disabled={page >= pageCount}
                    aria-label="Next page"
                    onClick={() => onPageChange(Math.min(pageCount, page + 1))}
                >
                    <ChevronRight size={15} aria-hidden="true" />
                </button>
            </div>
        </div>
    );
}

function RecentActivityPanel({ activity, routes, isAdmin = false }) {
    const rows = asArray(activity);

    return (
        <section className="ra-recent-activity">
            <header>
                <div>
                    <h2>Recent Activity</h2>
                    <p>Latest automation executions</p>
                </div>
                <a href={routes?.activity || '#'}>View all activity</a>
            </header>
            {isAdmin ? (
                <div className="ra-table-scroll">
                    <table className="ra-workflows-table ra-recent-table">
                        <thead>
                            <tr>
                                <th>Automation</th>
                                <th>Type</th>
                                <th>Recipient</th>
                                <th>Gym</th>
                                <th>Status</th>
                                <th>Executed At</th>
                            </tr>
                        </thead>
                        <tbody>
                            {rows.length > 0 ? rows.map((item) => (
                                <tr key={item.id}>
                                    <td>
                                        <div className="ra-activity-name">
                                            <span className={`ra-activity-icon tone-${item.tone || 'blue'}`}>
                                                {item.channel === 'sms' ? <MessageSquare size={14} aria-hidden="true" /> : <Mail size={14} aria-hidden="true" />}
                                            </span>
                                            <strong>{item.title || item.automationName}</strong>
                                        </div>
                                    </td>
                                    <td>{item.channel === 'sms' ? 'SMS' : 'Email'}</td>
                                    <td>{item.recipient || '-'}</td>
                                    <td>{item.gym || '-'}</td>
                                    <td><span className={`ra-log-status tone-${item.tone || 'neutral'}`}>{item.statusLabel || item.status}</span></td>
                                    <td>{item.time || '-'}</td>
                                </tr>
                            )) : (
                                <tr>
                                    <td colSpan={6}>
                                        <EmptyState title="No recent activity" detail="Automation executions will appear here." />
                                    </td>
                                </tr>
                            )}
                        </tbody>
                    </table>
                </div>
            ) : (
                <div className="ra-activity-list">
                    {rows.length > 0 ? rows.map((item) => (
                        <article className="ra-activity-row" key={item.id}>
                            <span className={`ra-activity-icon tone-${item.tone || 'blue'}`}>
                                {item.channel === 'sms' ? <MessageSquare size={14} aria-hidden="true" /> : <Mail size={14} aria-hidden="true" />}
                            </span>
                            <div>
                                <strong>{item.title || item.automationName}</strong>
                                <small>{item.detail}</small>
                            </div>
                            <em className={`tone-${item.tone || 'neutral'}`}>{item.statusLabel || item.status}</em>
                            <time>{item.time}</time>
                        </article>
                    )) : (
                        <EmptyState title="No recent activity" detail="Automation executions will appear here." />
                    )}
                </div>
            )}
        </section>
    );
}

function AutomationAnalyticsDrawer({ analytics, loading, error, onClose }) {
    if (!analytics && !loading && !error) {
        return null;
    }

    const summary = asObject(analytics?.summary);

    return (
        <div className="ra-drawer-backdrop" role="presentation" onClick={onClose}>
            <aside className="ra-analytics-drawer" role="dialog" aria-modal="true" aria-label="Automation analytics" onClick={(event) => event.stopPropagation()}>
                <header>
                    <div>
                        <h2>{analytics?.automation?.name || 'Automation analytics'}</h2>
                        <p>{analytics?.automation?.key || 'Real send, delivery, open, and failure data'}</p>
                    </div>
                    <button type="button" aria-label="Close analytics" onClick={onClose}>
                        <X size={18} aria-hidden="true" />
                    </button>
                </header>
                {loading ? <LoadingState label="Loading analytics" /> : null}
                {error ? <ErrorState message={error} /> : null}
                {!loading && !error && analytics ? (
                    <>
                        <div className="ra-analytics-grid">
                            <article><span>Sends</span><strong>{formatNumber(summary.sends)}</strong></article>
                            <article><span>Delivered</span><strong>{formatNumber(summary.delivered)}</strong></article>
                            <article><span>Opened</span><strong>{formatNumber(summary.opened)}</strong></article>
                            <article><span>Failed</span><strong>{formatNumber(summary.failed)}</strong></article>
                            <article><span>Failure rate</span><strong>{formatPercent(summary.failureRate)}</strong></article>
                            <article><span>Bounce rate</span><strong>{formatPercent(summary.bounceRate)}</strong></article>
                        </div>
                        {analytics.empty ? (
                            <EmptyState title="No analytics yet" detail="This automation has no send logs yet." />
                        ) : (
                            <>
                                <section className="ra-drawer-section">
                                    <h3>Recent Recipients</h3>
                                    {asArray(analytics.recentRecipients).map((recipient) => (
                                        <div className="ra-drawer-row" key={`${recipient.provider_message_id}-${recipient.recipient}`}>
                                            <span>{recipient.recipient}</span>
                                            <em>{recipient.status}</em>
                                            <small>{recipient.gym || recipient.channel}</small>
                                        </div>
                                    ))}
                                </section>
                                <section className="ra-drawer-section">
                                    <h3>Latest Errors</h3>
                                    {asArray(analytics.latestErrors).length > 0 ? asArray(analytics.latestErrors).map((item) => (
                                        <div className="ra-drawer-row" key={`${item.provider_message_id}-${item.when}`}>
                                            <span>{item.recipient}</span>
                                            <small>{item.failure_reason || 'No provider reason available'}</small>
                                        </div>
                                    )) : <EmptyState title="No latest errors" detail="Failures and bounces will appear here." />}
                                </section>
                            </>
                        )}
                    </>
                ) : null}
            </aside>
        </div>
    );
}

function ToastNotice({ message, tone = 'neutral', onDismiss }) {
    if (!message) {
        return null;
    }

    return (
        <div className={`ra-toast tone-${tone}`} role="status">
            <span>{message}</span>
            <button type="button" aria-label="Dismiss notification" onClick={onDismiss}>
                <X size={14} aria-hidden="true" />
            </button>
        </div>
    );
}

function LegacyAutomationSaveForm({ csrfToken, routes, workflows }) {
    return (
        <form id="reach-automations-save-form" action={routes?.update || routes?.store || '#'} method="POST" hidden>
            <input type="hidden" name="_token" value={csrfToken || ''} />
            {workflows.map((workflow) => (
                <React.Fragment key={workflow.key}>
                    {workflow.enabled ? (
                        <input type="hidden" name={`automations[${workflow.key}][enabled]`} value="1" />
                    ) : null}
                    <input
                        type="hidden"
                        name={`automations[${workflow.key}][template_uuid]`}
                        value={workflow.selectedTemplateUuid || workflow.emailTemplate?.uuid || ''}
                    />
                </React.Fragment>
            ))}
        </form>
    );
}

function AutomationCreateEditForm({ payload }) {
    const automation = asObject(payload.automation);
    const templates = asObject(payload.templates);
    const isEdit = payload.mode === 'edit';
    const [form, setForm] = useState(() => ({
        name: automation.name || '',
        key: automation.key || '',
        description: automation.description || '',
        channel: automation.channel || 'email',
        trigger_event: automation.trigger_event || '',
        email_template_id: automation.email_template_id || '',
        sms_template_id: automation.sms_template_id || '',
        enabled: Boolean(automation.enabled ?? true),
        status: automation.status || 'draft',
        delay_mode: automation.delay_amount ? 'after' : 'immediate',
        delay_amount: automation.delay_amount || '',
        delay_unit: automation.delay_unit || 'minutes',
        audience_rules: JSON.stringify(automation.audience_rules || {}, null, 2),
    }));
    const keyEditedRef = useRef(Boolean(automation.key));
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState('');

    const updateField = (field, value) => {
        setForm((current) => {
            const next = { ...current, [field]: value };
            if (field === 'name' && !keyEditedRef.current) {
                next.key = slugifyKey(value);
            }
            if (field === 'key') {
                keyEditedRef.current = true;
                next.key = slugifyKey(value);
            }

            return next;
        });
    };

    const submit = async (status) => {
        setSaving(true);
        setError('');

        let audienceRules = {};
        try {
            audienceRules = form.audience_rules.trim() ? JSON.parse(form.audience_rules) : {};
        } catch {
            setSaving(false);
            setError('Audience rules must be valid JSON.');
            return;
        }

        const requestPayload = {
            name: form.name,
            key: form.key,
            description: form.description,
            channel: form.channel,
            trigger_event: form.trigger_event,
            email_template_id: form.email_template_id ? Number(form.email_template_id) : null,
            sms_template_id: form.sms_template_id ? Number(form.sms_template_id) : null,
            enabled: status === 'active',
            status,
            delay_amount: form.delay_mode === 'after' && form.delay_amount !== '' ? Number(form.delay_amount) : null,
            delay_unit: form.delay_mode === 'after' ? form.delay_unit : null,
            audience_rules: audienceRules,
        };

        try {
            const url = isEdit ? automation.routes?.update : payload.routes?.store;
            await api(isEdit ? 'put' : 'post', url, requestPayload);
            window.location.href = payload.routes?.index || '/admin/reach/automations';
        } catch (saveError) {
            setError(errorMessage(saveError));
            setSaving(false);
        }
    };

    const channelIncludesEmail = ['email', 'both'].includes(form.channel);
    const channelIncludesSms = ['sms', 'both'].includes(form.channel);

    return (
        <div className="reach-automations-react" data-scope="admin" data-view="form">
            <header className="ra-page-header">
                <div>
                    <h1>{payload.title || (isEdit ? 'Edit Automation' : 'New Automation')}</h1>
                    <p>{payload.subtitle || 'Configure workflow settings and templates.'}</p>
                </div>
                <div className="ra-header-actions">
                    <a className="ra-button" href={payload.routes?.index || '#'}>Cancel</a>
                </div>
            </header>

            <section className="ra-form-panel">
                {error ? <ErrorState message={error} /> : null}
                <div className="ra-form-grid">
                    <label>
                        <span>Automation name</span>
                        <input value={form.name} onChange={(event) => updateField('name', event.target.value)} />
                    </label>
                    <label>
                        <span>Internal key</span>
                        <input value={form.key} onChange={(event) => updateField('key', event.target.value)} />
                    </label>
                    <label className="is-wide">
                        <span>Description</span>
                        <textarea value={form.description} onChange={(event) => updateField('description', event.target.value)} />
                    </label>
                    <label>
                        <span>Channel</span>
                        <select value={form.channel} onChange={(event) => updateField('channel', event.target.value)}>
                            <option value="email">Email</option>
                            <option value="sms">SMS</option>
                            <option value="both">Email + SMS</option>
                        </select>
                    </label>
                    <label>
                        <span>Trigger event</span>
                        <input value={form.trigger_event} onChange={(event) => updateField('trigger_event', event.target.value)} />
                    </label>
                    {channelIncludesEmail ? (
                        <label>
                            <span>Email template</span>
                            <select value={form.email_template_id || ''} onChange={(event) => updateField('email_template_id', event.target.value)}>
                                <option value="">Select email template</option>
                                {asArray(templates.email).map((template) => (
                                    <option value={template.id} key={template.id}>{template.name}</option>
                                ))}
                            </select>
                        </label>
                    ) : null}
                    {channelIncludesSms ? (
                        <label>
                            <span>SMS template</span>
                            <select value={form.sms_template_id || ''} onChange={(event) => updateField('sms_template_id', event.target.value)}>
                                <option value="">Select SMS template</option>
                                {asArray(templates.sms).map((template) => (
                                    <option value={template.id} key={template.id}>{template.name}</option>
                                ))}
                            </select>
                        </label>
                    ) : null}
                    <label>
                        <span>Delay</span>
                        <select value={form.delay_mode} onChange={(event) => updateField('delay_mode', event.target.value)}>
                            <option value="immediate">Immediate</option>
                            <option value="after">After delay</option>
                        </select>
                    </label>
                    {form.delay_mode === 'after' ? (
                        <div className="ra-delay-row">
                            <label>
                                <span>Amount</span>
                                <input type="number" min="0" value={form.delay_amount} onChange={(event) => updateField('delay_amount', event.target.value)} />
                            </label>
                            <label>
                                <span>Unit</span>
                                <select value={form.delay_unit} onChange={(event) => updateField('delay_unit', event.target.value)}>
                                    <option value="minutes">Minutes</option>
                                    <option value="hours">Hours</option>
                                    <option value="days">Days</option>
                                </select>
                            </label>
                        </div>
                    ) : null}
                    <label>
                        <span>Enabled by default</span>
                        <select value={form.enabled ? '1' : '0'} onChange={(event) => updateField('enabled', event.target.value === '1')}>
                            <option value="1">Enabled</option>
                            <option value="0">Disabled</option>
                        </select>
                    </label>
                    <label className="is-wide">
                        <span>Audience rules</span>
                        <textarea value={form.audience_rules} onChange={(event) => updateField('audience_rules', event.target.value)} />
                    </label>
                </div>
                <footer className="ra-form-actions">
                    <button type="button" className="ra-button" disabled={saving} onClick={() => submit('draft')}>Save draft</button>
                    <button type="button" className="ra-button is-primary" disabled={saving} onClick={() => submit('active')}>
                        <Save size={16} aria-hidden="true" />
                        <span>{saving ? 'Saving...' : 'Save and activate'}</span>
                    </button>
                </footer>
            </section>
        </div>
    );
}

function AutomationActivityPage({ payload }) {
    const [rows, setRows] = useState(() => asArray(payload.activity));
    const [meta, setMeta] = useState({ page: 1, per_page: 15, total: asArray(payload.activity).length, last_page: 1 });
    const [filters, setFilters] = useState({ search: '', status: 'all', channel: 'all', automation: '' });
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState('');

    const loadActivity = useCallback(async (page = 1) => {
        setLoading(true);
        setError('');
        try {
            const params = new URLSearchParams({
                page: String(page),
                search: filters.search,
                status: filters.status,
                channel: filters.channel,
                automation: filters.automation,
            });
            const response = await api('get', `${payload.routes?.activityData}?${params.toString()}`);
            setRows(asArray(response.data));
            setMeta(asObject(response.meta));
        } catch (activityError) {
            setError(errorMessage(activityError));
        } finally {
            setLoading(false);
        }
    }, [filters, payload.routes]);

    return (
        <div className="reach-automations-react" data-scope="admin" data-view="activity">
            <header className="ra-page-header">
                <div>
                    <h1>{payload.title || 'Automation Activity'}</h1>
                    <p>{payload.subtitle || 'Search and filter automation executions.'}</p>
                </div>
                <div className="ra-header-actions">
                    <a className="ra-button" href={payload.routes?.index || '#'}>Automations</a>
                </div>
            </header>
            <section className="ra-workflows-panel">
                <div className="ra-filter-strip is-always-open">
                    <label>
                        <span>Search</span>
                        <input value={filters.search} onChange={(event) => setFilters((current) => ({ ...current, search: event.target.value }))} />
                    </label>
                    <label>
                        <span>Status</span>
                        <select value={filters.status} onChange={(event) => setFilters((current) => ({ ...current, status: event.target.value }))}>
                            {asArray(payload.filters?.availableStatuses).map((status) => (
                                <option value={status.id} key={status.id}>{status.label}</option>
                            ))}
                        </select>
                    </label>
                    <label>
                        <span>Channel</span>
                        <select value={filters.channel} onChange={(event) => setFilters((current) => ({ ...current, channel: event.target.value }))}>
                            {asArray(payload.filters?.availableChannels).map((channel) => (
                                <option value={channel.id} key={channel.id}>{channel.label}</option>
                            ))}
                        </select>
                    </label>
                    <ActionButton icon={Search} onClick={() => loadActivity(1)}>Search</ActionButton>
                </div>
                {loading ? <LoadingState label="Loading activity" /> : null}
                {error ? <ErrorState message={error} onRetry={() => loadActivity(meta.page || 1)} /> : null}
                <div className="ra-table-scroll">
                    <table className="ra-workflows-table ra-activity-table">
                        <thead>
                            <tr>
                                <th>When</th>
                                <th>Automation</th>
                                <th>Channel</th>
                                <th>Recipient</th>
                                <th>Gym</th>
                                <th>Status</th>
                                <th>Provider</th>
                            </tr>
                        </thead>
                        <tbody>
                            {rows.length > 0 ? rows.map((row) => (
                                <tr key={row.id}>
                                    <td>{row.time || row.occurred_at}</td>
                                    <td><strong>{row.automationName || row.title}</strong><span>{row.subject || row.preview}</span></td>
                                    <td><AutomationChannelBadge channel={row.channel} /></td>
                                    <td>{row.recipient}</td>
                                    <td>{row.gym || '-'}</td>
                                    <td><span className={`ra-log-status tone-${row.tone || 'neutral'}`}>{row.statusLabel || row.status}</span></td>
                                    <td><span>{row.provider_message_id || '-'}</span><small>{row.failure_reason || row.provider}</small></td>
                                </tr>
                            )) : (
                                <tr><td colSpan={7}><EmptyState title="No activity found" detail="Try another search or filter." /></td></tr>
                            )}
                        </tbody>
                    </table>
                </div>
                <PaginationControls page={meta.page || 1} perPage={meta.per_page || 15} total={meta.total || rows.length} onPageChange={loadActivity} />
            </section>
        </div>
    );
}

function ReachAutomationsPage({ payload = {} }) {
    const theme = useThemeName();
    const initial = useMemo(() => normalizePayload(payload), [payload]);

    if (initial.view === 'form') {
        return <AutomationCreateEditForm payload={initial} />;
    }

    if (initial.view === 'activity') {
        return <AutomationActivityPage payload={initial} />;
    }

    const isLiveAdmin = initial.scope === 'admin' && Boolean(initial.routes?.data);
    const [data, setData] = useState(initial);
    const [automations, setAutomations] = useState(() => asArray(initial.automations));
    const [activeTab, setActiveTab] = useState('all');
    const [search, setSearch] = useState('');
    const [statusFilter, setStatusFilter] = useState('all');
    const [channelFilter, setChannelFilter] = useState('all');
    const [triggerFilter, setTriggerFilter] = useState('all');
    const [dateFrom, setDateFrom] = useState(initial.metrics?.dateRange?.from || '');
    const [dateTo, setDateTo] = useState(initial.metrics?.dateRange?.to || '');
    const [filtersOpen, setFiltersOpen] = useState(false);
    const [openMenuKey, setOpenMenuKey] = useState('');
    const [savingKeys, setSavingKeys] = useState(() => new Set());
    const [page, setPage] = useState(Number(initial.pagination?.page || 1));
    const [notice, setNotice] = useState({ message: initial.flash?.success || '', tone: 'neutral' });
    const [loadError, setLoadError] = useState('');
    const [loading, setLoading] = useState(false);
    const [analyticsState, setAnalyticsState] = useState({ data: null, loading: false, error: '' });
    const [rangeDays, setRangeDays] = useState(30);
    const perPage = Number(initial.pagination?.perPage || 8);
    const templates = asObject(data.templates);

    const markSaving = (key, saving) => {
        setSavingKeys((current) => {
            const next = new Set(current);
            if (saving) {
                next.add(key);
            } else {
                next.delete(key);
            }

            return next;
        });
    };

    const replaceAutomation = (updated) => {
        setAutomations((current) => current.map((automation) => (
            automation.key === updated.key || automation.id === updated.id ? updated : automation
        )));
    };

    const refreshData = useCallback(async (dateParams = {}) => {
        if (!isLiveAdmin) {
            return;
        }

        setLoading(true);
        setLoadError('');
        try {
            const params = new URLSearchParams();
            if (dateParams.date_from || dateFrom) {
                params.set('date_from', dateParams.date_from || dateFrom);
            }
            if (dateParams.date_to || dateTo) {
                params.set('date_to', dateParams.date_to || dateTo);
            }
            const url = params.toString() ? `${data.routes.data}?${params.toString()}` : data.routes.data;
            const response = normalizePayload(await api('get', url));
            setData(response);
            setAutomations(asArray(response.automations));
        } catch (refreshError) {
            setLoadError(errorMessage(refreshError));
        } finally {
            setLoading(false);
        }
    }, [data.routes, dateFrom, dateTo, isLiveAdmin]);

    useEffect(() => {
        setPage(1);
    }, [activeTab, channelFilter, search, statusFilter, triggerFilter]);

    const tabs = useMemo(() => {
        if (asArray(data.tabs).length > 0) {
            return data.tabs.map((tab) => {
                if (tab.id === 'all') return { ...tab, count: automations.length };
                if (tab.id === 'email') return { ...tab, count: automations.filter((workflow) => asArray(workflow.channels).includes('email')).length };
                if (tab.id === 'sms') return { ...tab, count: automations.filter((workflow) => asArray(workflow.channels).includes('sms')).length };
                if (tab.id === 'active') return { ...tab, count: automations.filter((workflow) => workflow.status === 'active').length };
                if (tab.id === 'paused') return { ...tab, count: automations.filter((workflow) => workflow.status === 'paused').length };
                if (tab.id === 'draft') return { ...tab, count: automations.filter((workflow) => workflow.status === 'draft').length };
                return tab;
            });
        }

        return [
            { id: 'all', label: 'All Automations', count: automations.length },
            { id: 'email', label: 'Email', count: automations.filter((workflow) => asArray(workflow.channels).includes('email')).length },
            { id: 'sms', label: 'SMS', count: automations.filter((workflow) => asArray(workflow.channels).includes('sms')).length },
        ];
    }, [automations, data.tabs]);

    const filteredAutomations = useMemo(() => {
        const normalizedSearch = search.trim().toLowerCase();
        const activeChannel = channelFilter !== 'all' ? channelFilter : (['email', 'sms'].includes(activeTab) ? activeTab : 'all');

        return automations.filter((workflow) => {
            const searchable = `${workflow.name || workflow.title} ${workflow.description || ''} ${workflow.key} ${workflow.trigger || ''} ${workflow.trigger_event || ''}`.toLowerCase();
            const matchesSearch = !normalizedSearch || searchable.includes(normalizedSearch);
            const matchesTabStatus = ['active', 'paused', 'draft'].includes(activeTab)
                ? workflow.status === activeTab
                : true;
            const matchesChannel = activeChannel === 'all' || workflow.channel === activeChannel || asArray(workflow.channels).includes(activeChannel);
            const matchesStatus = statusFilter === 'all'
                || workflow.status === statusFilter
                || (statusFilter === 'not_wired' && workflow.is_wired === false);
            const matchesTrigger = triggerFilter === 'all' || workflow.trigger_event === triggerFilter;

            return matchesSearch && matchesTabStatus && matchesChannel && matchesStatus && matchesTrigger;
        });
    }, [activeTab, automations, channelFilter, search, statusFilter, triggerFilter]);

    const pageCount = Math.max(1, Math.ceil(filteredAutomations.length / perPage));
    const safePage = Math.min(page, pageCount);
    const visibleAutomations = filteredAutomations.slice((safePage - 1) * perPage, safePage * perPage);

    const toggleWorkflow = async (workflow) => {
        if (!isLiveAdmin) {
            setAutomations((current) => current.map((item) => item.key === workflow.key ? {
                ...item,
                enabled: !item.enabled,
                status: !item.enabled ? 'active' : 'paused',
            } : item));
            return;
        }

        const previous = automations;
        const enabled = !workflow.enabled;
        markSaving(workflow.key, true);
        setAutomations((current) => current.map((item) => item.key === workflow.key ? {
            ...item,
            enabled,
            status: enabled ? 'active' : 'paused',
            statusLabel: enabled ? 'Active' : 'Paused',
        } : item));

        try {
            const response = await api('patch', workflow.routes?.toggle, { enabled });
            replaceAutomation(response.automation);
            setNotice({ message: enabled ? 'Automation activated.' : 'Automation paused.', tone: 'success' });
        } catch (toggleError) {
            setAutomations(previous);
            setNotice({ message: errorMessage(toggleError), tone: 'error' });
        } finally {
            markSaving(workflow.key, false);
        }
    };

    const updateTemplate = async (workflow, patch) => {
        if (!isLiveAdmin) {
            setAutomations((current) => current.map((item) => item.key === workflow.key ? { ...item, ...patch } : item));
            return;
        }

        const previous = automations;
        markSaving(workflow.key, true);
        setAutomations((current) => current.map((item) => item.key === workflow.key ? { ...item, ...patch } : item));

        try {
            const response = await api('patch', workflow.routes?.template, patch);
            replaceAutomation(response.automation);
            setNotice({ message: 'Template selection saved.', tone: 'success' });
        } catch (templateError) {
            setAutomations(previous);
            setNotice({ message: errorMessage(templateError), tone: 'error' });
        } finally {
            markSaving(workflow.key, false);
        }
    };

    const changeRange = (days) => {
        setRangeDays(days);
        const end = new Date();
        const start = new Date();
        start.setDate(end.getDate() - (days - 1));
        const toIsoDate = (value) => `${value.getFullYear()}-${String(value.getMonth() + 1).padStart(2, '0')}-${String(value.getDate()).padStart(2, '0')}`;
        setDateFrom(toIsoDate(start));
        setDateTo(toIsoDate(end));
        refreshData({ date_from: toIsoDate(start), date_to: toIsoDate(end) });
    };

    const openAnalytics = async (workflow) => {
        setAnalyticsState({ data: null, loading: true, error: '' });
        try {
            const response = await api('get', workflow.routes?.analytics);
            setAnalyticsState({ data: response, loading: false, error: '' });
        } catch (analyticsError) {
            setAnalyticsState({ data: null, loading: false, error: errorMessage(analyticsError) });
        }
    };

    const duplicateWorkflow = async (workflow) => {
        if (!isLiveAdmin) return;
        markSaving(workflow.key, true);
        try {
            const response = await api('post', workflow.routes?.duplicate);
            setAutomations((current) => [response.automation, ...current]);
            setOpenMenuKey('');
            setNotice({ message: 'Automation duplicated as a disabled draft.', tone: 'success' });
        } catch (duplicateError) {
            setNotice({ message: errorMessage(duplicateError), tone: 'error' });
        } finally {
            markSaving(workflow.key, false);
        }
    };

    const deleteWorkflow = async (workflow) => {
        if (!isLiveAdmin || workflow.is_system) return;
        if (!window.confirm(`Delete ${workflow.name || workflow.title}?`)) return;

        markSaving(workflow.key, true);
        try {
            await api('delete', workflow.routes?.destroy);
            setAutomations((current) => current.filter((item) => item.key !== workflow.key));
            setOpenMenuKey('');
            setNotice({ message: 'Automation deleted.', tone: 'success' });
        } catch (deleteError) {
            setNotice({ message: errorMessage(deleteError), tone: 'error' });
        } finally {
            markSaving(workflow.key, false);
        }
    };

    const editSelectedTemplate = (workflow) => {
        const emailEditUrl = workflow.emailTemplate?.editUrl || workflow.selectedTemplateEditUrl;
        if (emailEditUrl) {
            window.location.href = emailEditUrl;
            return;
        }

        setNotice({ message: 'Select an email template before opening the template editor.', tone: 'error' });
    };

    return (
        <div className="reach-automations-react" data-theme={theme} data-scope={data.scope || 'owner'}>
            <header className="ra-page-header">
                <div>
                    <h1>{data.title || 'Automations'}</h1>
                    <p>{data.subtitle || 'Create and manage automated workflows.'}</p>
                </div>
                <div className="ra-header-actions">
                    <a className="ra-button" href={data.routes?.campaigns || '#'}>Campaigns</a>
                    <a className="ra-button" href={data.routes?.templates || '#'}>{data.labels?.templatesAction || 'Templates'}</a>
                    {isLiveAdmin ? (
                        <a className="ra-button is-primary" href={data.routes?.create || '#'}><Plus size={16} aria-hidden="true" /> New Automation</a>
                    ) : (
                        <ActionButton icon={Plus} primary onClick={() => setNotice({ message: 'New automation setup is available to software admins.', tone: 'neutral' })}>New Automation</ActionButton>
                    )}
                </div>
            </header>

            {loadError ? <ErrorState message={loadError} onRetry={() => refreshData()} /> : null}
            {loading ? <LoadingState /> : null}

            <AutomationMetricCards metrics={data.metrics} />

            {isLiveAdmin && data.performanceSeries ? (
                <section className="ra-insights-grid" aria-label="Automation performance">
                    <AutomationPerformancePanel
                        series={data.performanceSeries}
                        rangeDays={rangeDays}
                        onRangeChange={changeRange}
                        loading={loading}
                    />
                    <StatusBreakdownPanel breakdown={data.statusBreakdown} />
                </section>
            ) : null}

            <section className="ra-workflows-panel">
                <AutomationFilters
                    activeTab={activeTab}
                    channelFilter={channelFilter}
                    dateFrom={dateFrom}
                    dateTo={dateTo}
                    filters={data.filters || {}}
                    filtersOpen={filtersOpen}
                    search={search}
                    statusFilter={statusFilter}
                    triggerFilter={triggerFilter}
                    tabs={tabs}
                    onActiveTabChange={setActiveTab}
                    onApplyDateRange={() => refreshData({ date_from: dateFrom, date_to: dateTo })}
                    onChannelFilterChange={setChannelFilter}
                    onDateFromChange={setDateFrom}
                    onDateToChange={setDateTo}
                    onFiltersOpenChange={setFiltersOpen}
                    onSearchChange={setSearch}
                    onStatusFilterChange={setStatusFilter}
                    onTriggerFilterChange={setTriggerFilter}
                />
                {!isLiveAdmin ? (
                    <header className="ra-table-title">
                        <h2>Automation Workflows</h2>
                    </header>
                ) : null}
                <AutomationWorkflowTable
                    automations={visibleAutomations}
                    isAdmin={isLiveAdmin}
                    openMenuKey={openMenuKey}
                    savingKeys={savingKeys}
                    templates={templates}
                    onAnalytics={openAnalytics}
                    onDelete={deleteWorkflow}
                    onDuplicate={duplicateWorkflow}
                    onEditTemplate={editSelectedTemplate}
                    onMenuToggle={setOpenMenuKey}
                    onTemplateChange={updateTemplate}
                    onToggle={toggleWorkflow}
                />
                <PaginationControls
                    page={safePage}
                    perPage={perPage}
                    total={filteredAutomations.length}
                    onPageChange={setPage}
                />
            </section>

            <RecentActivityPanel activity={data.recentActivity} routes={data.routes} isAdmin={isLiveAdmin} />

            {!isLiveAdmin ? (
                <>
                    <LegacyAutomationSaveForm csrfToken={data.csrfToken} routes={data.routes} workflows={automations} />
                    <div className="ra-savebar">
                        <div>
                            <Save size={17} aria-hidden="true" />
                            <span>{automations.filter((workflow) => workflow.enabled).length} active</span>
                        </div>
                        <button type="submit" form="reach-automations-save-form">
                            <Save size={16} aria-hidden="true" />
                            <span>{data.labels?.saveAction || 'Save Changes'}</span>
                        </button>
                    </div>
                </>
            ) : null}

            <AutomationAnalyticsDrawer
                analytics={analyticsState.data}
                loading={analyticsState.loading}
                error={analyticsState.error}
                onClose={() => setAnalyticsState({ data: null, loading: false, error: '' })}
            />
            <ToastNotice message={notice.message} tone={notice.tone} onDismiss={() => setNotice({ message: '', tone: 'neutral' })} />
        </div>
    );
}

export const mountReachAutomations = (mountNode = document.getElementById('reach-automations-root')) => {
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<ReachAutomationsPage payload={readPayload()} />);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => mountReachAutomations());
} else {
    mountReachAutomations();
}
