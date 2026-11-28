import React, { useEffect, useMemo, useRef, useState } from 'react';
import { createRoot } from 'react-dom/client';
import {
    ArrowDownRight,
    ArrowUpRight,
    BarChart3,
    Bell,
    CalendarDays,
    ChevronDown,
    ChevronLeft,
    ChevronRight,
    LayoutTemplate,
    Mail,
    MailCheck,
    MailOpen,
    Megaphone,
    MoreVertical,
    Pencil,
    Plus,
    Search,
    Send,
    Settings,
    ShieldCheck,
    Tag,
    Trash2,
    Users,
    Workflow,
    X,
} from 'lucide-react';
import '../../css/admin-reach-campaigns.css';

const readPayload = () => {
    try {
        const node = document.getElementById('admin-reach-campaigns-props');
        return node ? JSON.parse(node.textContent || '{}') : {};
    } catch {
        return {};
    }
};

const fmtInt = (value) => (typeof value === 'number' ? value.toLocaleString() : '—');

const fmtPct = (value) => (typeof value === 'number' ? `${value.toLocaleString()}%` : '—');

const fmtDate = (iso) => {
    if (!iso) {
        return null;
    }
    const date = new Date(iso);
    if (Number.isNaN(date.getTime())) {
        return null;
    }
    return date.toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' });
};

const fmtTime = (iso) => {
    if (!iso) {
        return null;
    }
    const date = new Date(iso);
    if (Number.isNaN(date.getTime())) {
        return null;
    }
    return date.toLocaleTimeString(undefined, { hour: 'numeric', minute: '2-digit' });
};

const TYPE_META = {
    announcement: { label: 'Announcement', tone: 'blue', icon: Bell },
    promotional: { label: 'Promotional', tone: 'green', icon: Megaphone },
};

const STATUS_META = {
    draft: { label: 'Draft', tone: 'slate' },
    queued: { label: 'Queued', tone: 'amber' },
    sent: { label: 'Sent', tone: 'green' },
};

function Trend({ trend, goodDirection = 'up' }) {
    if (!trend || typeof trend.value !== 'number') {
        return <span className="ecx-trend is-flat">{trend?.label || 'No comparison data'}</span>;
    }
    if (trend.direction === 'flat' || trend.value === 0) {
        return <span className="ecx-trend is-flat">No change vs previous period</span>;
    }
    const isGood = trend.direction === goodDirection;
    const Icon = trend.direction === 'up' ? ArrowUpRight : ArrowDownRight;
    return (
        <span className={`ecx-trend ${isGood ? 'is-good' : 'is-bad'}`} title={trend.label}>
            <Icon size={13} aria-hidden="true" />
            {Math.abs(trend.value).toLocaleString()}{trend.label && trend.label.includes('pts') ? ' pts' : '%'}
        </span>
    );
}

function StatCards({ stats }) {
    const cards = [
        {
            key: 'total',
            icon: Send,
            tone: 'blue',
            label: 'Total Campaigns',
            value: fmtInt(stats?.totalCampaigns),
            foot: <span className="ecx-stat-foot">All time</span>,
        },
        {
            key: 'sent',
            icon: MailCheck,
            tone: 'green',
            label: 'Emails Sent',
            value: fmtInt(stats?.emailsSent),
            foot: <span className="ecx-stat-foot">All time</span>,
        },
        {
            key: 'open',
            icon: MailOpen,
            tone: 'purple',
            label: 'Open Rate',
            value: stats?.hasOpenTracking ? fmtPct(stats?.openRate) : '—',
            foot: stats?.hasOpenTracking
                ? <Trend trend={stats?.openRateTrend} />
                : <span className="ecx-stat-foot">Not tracked yet</span>,
        },
        {
            key: 'delivery',
            icon: BarChart3,
            tone: 'amber',
            label: 'Delivery Rate',
            value: fmtPct(stats?.deliveryRate),
            foot: typeof stats?.deliveryRate === 'number'
                ? <Trend trend={stats?.deliveryRateTrend} />
                : <span className="ecx-stat-foot">No sends yet</span>,
        },
    ];

    return (
        <div className="ecx-stat-grid">
            {cards.map(({ key, icon: Icon, tone, label, value, foot }) => (
                <article className="ecx-stat" key={key}>
                    <span className={`ecx-stat-icon is-${tone}`}>
                        <Icon size={18} aria-hidden="true" />
                    </span>
                    <div className="ecx-stat-body">
                        <p className="ecx-stat-label">{label}</p>
                        <p className="ecx-stat-value">{value}</p>
                        {foot}
                    </div>
                </article>
            ))}
        </div>
    );
}

function CampaignIcon({ type }) {
    const meta = TYPE_META[type] || TYPE_META.announcement;
    const Icon = meta.icon;
    return (
        <span className={`ecx-row-icon is-${meta.tone}`}>
            <Icon size={15} aria-hidden="true" />
        </span>
    );
}

function StatusCell({ campaign }) {
    const meta = STATUS_META[campaign.status] || { label: campaign.status, tone: 'slate' };
    const date = fmtDate(campaign.statusDate);
    const time = fmtTime(campaign.statusDate);
    return (
        <div className="ecx-status-cell">
            <span className={`ecx-badge is-${meta.tone}`}>{meta.label}</span>
            <span className="ecx-cell-sub">
                {campaign.status === 'draft' ? 'Not sent' : (date ? `${date} ${time || ''}`.trim() : '—')}
            </span>
        </div>
    );
}

function RowMenu({ campaign, onDelete, openId, setOpenId }) {
    const isOpen = openId === campaign.uuid;
    return (
        <div className="ecx-row-menu-wrap">
            <button
                type="button"
                className="ecx-icon-btn"
                aria-label={`Actions for ${campaign.name}`}
                aria-expanded={isOpen}
                onClick={(event) => {
                    event.stopPropagation();
                    setOpenId(isOpen ? null : campaign.uuid);
                }}
            >
                <MoreVertical size={15} aria-hidden="true" />
            </button>
            {isOpen && (
                <div className="ecx-row-menu" role="menu">
                    <a role="menuitem" href={campaign.routes?.edit}>
                        <Pencil size={13} aria-hidden="true" />
                        {campaign.status === 'draft' ? 'Edit campaign' : 'View campaign'}
                    </a>
                    {campaign.status === 'draft' && (
                        <button
                            type="button"
                            role="menuitem"
                            className="is-danger"
                            onClick={(event) => {
                                event.stopPropagation();
                                setOpenId(null);
                                onDelete(campaign);
                            }}
                        >
                            <Trash2 size={13} aria-hidden="true" />
                            Delete draft
                        </button>
                    )}
                </div>
            )}
        </div>
    );
}

function CampaignTable({ campaigns, onDelete, openMenuId, setOpenMenuId }) {
    return (
        <div className="ecx-table-wrap">
            <table className="ecx-table">
                <thead>
                    <tr>
                        <th scope="col">Campaign</th>
                        <th scope="col">Audience</th>
                        <th scope="col">Type</th>
                        <th scope="col">Status</th>
                        <th scope="col">Sent / Recipients</th>
                        <th scope="col">Performance</th>
                        <th scope="col">Last Updated</th>
                        <th scope="col" className="ecx-th-action">Action</th>
                    </tr>
                </thead>
                <tbody>
                    {campaigns.length === 0 ? (
                        <tr>
                            <td colSpan={8} className="ecx-empty">
                                No campaigns match these filters.
                            </td>
                        </tr>
                    ) : campaigns.map((campaign) => {
                        const typeMeta = TYPE_META[campaign.type] || TYPE_META.announcement;
                        const hasRecipients = campaign.recipientsTotal > 0;
                        return (
                            <tr key={campaign.uuid}>
                                <td>
                                    <a className="ecx-name-cell" href={campaign.routes?.edit}>
                                        <CampaignIcon type={campaign.type} />
                                        <span className="ecx-name-text">
                                            <span className="ecx-name">{campaign.name}</span>
                                            <span className="ecx-cell-sub">{campaign.subject || 'No subject set'}</span>
                                        </span>
                                    </a>
                                </td>
                                <td>
                                    <div className="ecx-stack">
                                        <span>{campaign.audienceLabel}</span>
                                        <span className="ecx-cell-sub">
                                            {hasRecipients
                                                ? `${fmtInt(campaign.recipientsTotal)} recipients`
                                                : (typeof campaign.estimatedAudience === 'number' && campaign.estimatedAudience > 0
                                                    ? `~${fmtInt(campaign.estimatedAudience)} recipients now`
                                                    : 'No matching owners yet')}
                                        </span>
                                    </div>
                                </td>
                                <td>
                                    <span className={`ecx-badge is-${typeMeta.tone}`}>{typeMeta.label}</span>
                                </td>
                                <td><StatusCell campaign={campaign} /></td>
                                <td>
                                    {hasRecipients ? (
                                        <div className="ecx-stack">
                                            <span>{fmtInt(campaign.sentCount)} / {fmtInt(campaign.recipientsTotal)}</span>
                                            <span className="ecx-cell-sub">{fmtPct(campaign.deliveredPct)} delivered</span>
                                            {campaign.skippedCount > 0 ? (
                                                <span className="ecx-cell-sub">{fmtInt(campaign.skippedCount)} not sent, marketing emails off</span>
                                            ) : null}
                                        </div>
                                    ) : <span className="ecx-cell-muted">—</span>}
                                </td>
                                <td>
                                    {hasRecipients ? (
                                        <div className="ecx-perf">
                                            <span className="ecx-perf-item">
                                                <span className="ecx-perf-value is-good">{fmtPct(campaign.deliveredPct)}</span>
                                                <span className="ecx-cell-sub">Delivered</span>
                                            </span>
                                            <span className="ecx-perf-item">
                                                <span className={`ecx-perf-value${campaign.failedCount > 0 ? ' is-bad' : ''}`}>
                                                    {fmtPct(campaign.failedPct)}
                                                </span>
                                                <span className="ecx-cell-sub">Failed</span>
                                            </span>
                                        </div>
                                    ) : <span className="ecx-cell-muted">—</span>}
                                </td>
                                <td>
                                    <div className="ecx-stack">
                                        <span>{fmtDate(campaign.updatedAt) || '—'}</span>
                                        <span className="ecx-cell-sub">{fmtTime(campaign.updatedAt) || ''}</span>
                                    </div>
                                </td>
                                <td className="ecx-td-action">
                                    <RowMenu
                                        campaign={campaign}
                                        onDelete={onDelete}
                                        openId={openMenuId}
                                        setOpenId={setOpenMenuId}
                                    />
                                </td>
                            </tr>
                        );
                    })}
                </tbody>
            </table>
        </div>
    );
}

function Pagination({ pagination, onPage }) {
    const { page, lastPage, from, to, total } = pagination;
    if (!total) {
        return null;
    }

    const pages = [];
    for (let i = 1; i <= lastPage; i += 1) {
        if (i === 1 || i === lastPage || Math.abs(i - page) <= 1) {
            pages.push(i);
        } else if (pages[pages.length - 1] !== '…') {
            pages.push('…');
        }
    }

    return (
        <div className="ecx-pagination">
            <p className="ecx-count">Showing {fmtInt(from)} to {fmtInt(to)} of {fmtInt(total)} campaigns</p>
            <div className="ecx-pager" role="navigation" aria-label="Campaign pages">
                <button type="button" disabled={page <= 1} onClick={() => onPage(page - 1)} aria-label="Previous page">
                    <ChevronLeft size={14} aria-hidden="true" />
                </button>
                {pages.map((item, index) => (item === '…'
                    ? <span key={`gap-${index}`} className="ecx-pager-gap">…</span>
                    : (
                        <button
                            key={item}
                            type="button"
                            className={item === page ? 'is-active' : ''}
                            aria-current={item === page ? 'page' : undefined}
                            onClick={() => onPage(item)}
                        >
                            {item}
                        </button>
                    )))}
                <button type="button" disabled={page >= lastPage} onClick={() => onPage(page + 1)} aria-label="Next page">
                    <ChevronRight size={14} aria-hidden="true" />
                </button>
            </div>
            <span className="ecx-per-page">25 / page</span>
        </div>
    );
}

function QuickActions({ routes }) {
    const actions = [
        { key: 'new', icon: Send, tone: 'blue', label: 'New Campaign', sub: 'Create a new email campaign', href: routes.create },
        { key: 'templates', icon: LayoutTemplate, tone: 'purple', label: 'Email Templates', sub: 'Manage email templates', href: routes.templates },
        { key: 'automations', icon: Workflow, tone: 'sky', label: 'Email Automations', sub: 'Manage automated emails', href: routes.automations },
        { key: 'settings', icon: Settings, tone: 'slate', label: 'Email Settings', sub: 'Configure email sending', href: routes.emailSettings },
    ];

    return (
        <section className="ecx-panel" aria-label="Quick actions">
            <h2 className="ecx-panel-title">Quick Actions</h2>
            <div className="ecx-quick-list">
                {actions.map(({ key, icon: Icon, tone, label, sub, href }) => (
                    <a className="ecx-quick-item" key={key} href={href}>
                        <span className={`ecx-quick-icon is-${tone}`}>
                            <Icon size={16} aria-hidden="true" />
                        </span>
                        <span className="ecx-quick-text">
                            <span className="ecx-quick-label">{label}</span>
                            <span className="ecx-cell-sub">{sub}</span>
                        </span>
                        <ChevronRight size={15} aria-hidden="true" className="ecx-quick-chev" />
                    </a>
                ))}
            </div>
        </section>
    );
}

function Insights({ insights, range, onRange, analyticsUrl }) {
    const rows = [
        {
            key: 'sent',
            icon: MailCheck,
            tone: 'blue',
            label: 'Emails Sent',
            value: fmtInt(insights?.emailsSent),
            trend: insights?.emailsSentTrend,
            goodDirection: 'up',
        },
        {
            key: 'open',
            icon: MailOpen,
            tone: 'green',
            label: 'Open Rate',
            value: typeof insights?.openRate === 'number' && insights.openRate > 0 ? fmtPct(insights.openRate) : '—',
            trend: typeof insights?.openRate === 'number' && insights.openRate > 0 ? insights.openRateTrend : null,
            goodDirection: 'up',
            fallback: 'Not tracked',
        },
        {
            key: 'delivery',
            icon: BarChart3,
            tone: 'purple',
            label: 'Delivery Rate',
            value: fmtPct(insights?.deliveryRate),
            trend: typeof insights?.deliveryRate === 'number' ? insights.deliveryRateTrend : null,
            goodDirection: 'up',
        },
        {
            key: 'failed',
            icon: Mail,
            tone: 'amber',
            label: 'Failed Rate',
            value: fmtPct(insights?.failedRate),
            trend: typeof insights?.failedRate === 'number' ? insights.failedRateTrend : null,
            goodDirection: 'down',
        },
    ];

    return (
        <section className="ecx-panel" aria-label="Campaign insights">
            <div className="ecx-panel-head">
                <h2 className="ecx-panel-title">Campaign Insights</h2>
                <select
                    className="ecx-select is-small"
                    value={range}
                    onChange={(event) => onRange(Number(event.target.value))}
                    aria-label="Insights date range"
                >
                    <option value={7}>Last 7 Days</option>
                    <option value={30}>Last 30 Days</option>
                    <option value={90}>Last 90 Days</option>
                </select>
            </div>
            <div className="ecx-insight-list">
                {rows.map(({ key, icon: Icon, tone, label, value, trend, goodDirection, fallback }) => (
                    <div className="ecx-insight-row" key={key}>
                        <span className={`ecx-quick-icon is-${tone}`}>
                            <Icon size={15} aria-hidden="true" />
                        </span>
                        <span className="ecx-insight-text">
                            <span className="ecx-cell-sub">{label}</span>
                            <span className="ecx-insight-value">{value}</span>
                        </span>
                        {trend
                            ? <Trend trend={trend} goodDirection={goodDirection} />
                            : <span className="ecx-trend is-flat">{value === '—' ? (fallback || 'No data') : ''}</span>}
                    </div>
                ))}
            </div>
            <a className="ecx-panel-btn" href={analyticsUrl}>View Mail History</a>
        </section>
    );
}

function PopularTemplates({ templates, templatesUrl }) {
    return (
        <section className="ecx-panel" aria-label="Popular templates">
            <h2 className="ecx-panel-title">Popular Templates</h2>
            {(!templates || templates.length === 0) ? (
                <p className="ecx-panel-hint">No platform templates yet.</p>
            ) : (
                <div className="ecx-quick-list">
                    {templates.map((template) => (
                        <a className="ecx-quick-item" key={template.uuid} href={template.editUrl}>
                            <span className="ecx-quick-icon is-blue">
                                <LayoutTemplate size={15} aria-hidden="true" />
                            </span>
                            <span className="ecx-quick-text">
                                <span className="ecx-quick-label">{template.name}</span>
                                <span className="ecx-cell-sub">
                                    {template.automationCount > 0
                                        ? `Used in ${template.automationCount} ${template.automationCount === 1 ? 'automation' : 'automations'}`
                                        : 'Not used in automations'}
                                </span>
                            </span>
                        </a>
                    ))}
                </div>
            )}
            <a className="ecx-panel-btn" href={templatesUrl}>View All Templates</a>
        </section>
    );
}

function FeatureStrip() {
    const features = [
        {
            key: 'segments',
            icon: Users,
            tone: 'blue',
            title: 'Audience Segments',
            body: 'Send to ready-made gym owner segments like trials, new sign-ups or owners who stopped logging in.',
        },
        {
            key: 'personalization',
            icon: Tag,
            tone: 'purple',
            title: 'Personalization',
            body: 'Merge tags fill in the owner\'s name, gym and other details per email.',
        },
        {
            key: 'tracking',
            icon: BarChart3,
            tone: 'green',
            title: 'Send Tracking',
            body: 'Every campaign shows how many emails were delivered and how many failed.',
        },
        {
            key: 'unsubscribe',
            icon: ShieldCheck,
            tone: 'amber',
            title: 'Unsubscribe Built In',
            body: 'Each campaign email carries a personal unsubscribe link.',
        },
    ];

    return (
        <div className="ecx-feature-strip">
            {features.map(({ key, icon: Icon, tone, title, body }) => (
                <article className="ecx-feature" key={key}>
                    <span className={`ecx-quick-icon is-${tone}`}>
                        <Icon size={16} aria-hidden="true" />
                    </span>
                    <div>
                        <p className="ecx-feature-title">{title}</p>
                        <p className="ecx-cell-sub">{body}</p>
                    </div>
                </article>
            ))}
        </div>
    );
}

function NewCampaignButton({ routes }) {
    const [open, setOpen] = useState(false);
    const wrapRef = useRef(null);

    useEffect(() => {
        if (!open) {
            return undefined;
        }
        const close = (event) => {
            if (wrapRef.current && !wrapRef.current.contains(event.target)) {
                setOpen(false);
            }
        };
        document.addEventListener('mousedown', close);
        return () => document.removeEventListener('mousedown', close);
    }, [open]);

    return (
        <div className="ecx-split-btn" ref={wrapRef}>
            <a className="ecx-btn-primary" href={routes.create}>
                <Plus size={14} aria-hidden="true" />
                New Campaign
            </a>
            <button
                type="button"
                className="ecx-btn-primary is-caret"
                aria-label="More ways to create a campaign"
                aria-expanded={open}
                onClick={() => setOpen((current) => !current)}
            >
                <ChevronDown size={14} aria-hidden="true" />
            </button>
            {open && (
                <div className="ecx-row-menu is-right" role="menu">
                    <a role="menuitem" href={routes.create}>Blank campaign</a>
                    <a role="menuitem" href={routes.templates}>Start from a template</a>
                </div>
            )}
        </div>
    );
}

const DEFAULT_FILTERS = {
    search: '',
    status: 'all',
    audience: 'all',
    type: 'all',
    dateFrom: '',
    dateTo: '',
};

function CampaignsPage({ payload }) {
    const [data, setData] = useState(payload);
    const [filters, setFilters] = useState({
        search: payload.filters?.search || '',
        status: payload.filters?.status || 'all',
        audience: payload.filters?.audience || 'all',
        type: payload.filters?.type || 'all',
        dateFrom: payload.filters?.dateFrom || '',
        dateTo: payload.filters?.dateTo || '',
    });
    const [page, setPage] = useState(payload.pagination?.page || 1);
    const [insightsRange, setInsightsRange] = useState(payload.filters?.insightsRange || 30);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState(null);
    const [flash, setFlash] = useState(payload.flash || null);
    const [openMenuId, setOpenMenuId] = useState(null);

    const routes = data.routes || payload.routes || {};
    const csrfToken = data.csrfToken || payload.csrfToken || '';
    const firstLoad = useRef(true);
    const abortRef = useRef(null);

    const queryString = useMemo(() => {
        const params = new URLSearchParams();
        if (filters.search) params.set('search', filters.search);
        if (filters.status !== 'all') params.set('status', filters.status);
        if (filters.audience !== 'all') params.set('audience', filters.audience);
        if (filters.type !== 'all') params.set('type', filters.type);
        if (filters.dateFrom) params.set('date_from', filters.dateFrom);
        if (filters.dateTo) params.set('date_to', filters.dateTo);
        if (page > 1) params.set('page', String(page));
        if (insightsRange !== 30) params.set('insights_range', String(insightsRange));
        return params.toString();
    }, [filters, page, insightsRange]);

    useEffect(() => {
        if (firstLoad.current) {
            firstLoad.current = false;
            return undefined;
        }

        const timer = setTimeout(async () => {
            if (abortRef.current) {
                abortRef.current.abort();
            }
            const controller = new AbortController();
            abortRef.current = controller;
            setLoading(true);
            setError(null);
            try {
                const url = `${routes.data}${queryString ? `?${queryString}` : ''}`;
                const response = await fetch(url, {
                    headers: { Accept: 'application/json' },
                    signal: controller.signal,
                });
                if (!response.ok) {
                    throw new Error(`Request failed (${response.status})`);
                }
                setData(await response.json());
                window.history.replaceState(null, '', `${routes.index}${queryString ? `?${queryString}` : ''}`);
            } catch (fetchError) {
                if (fetchError.name !== 'AbortError') {
                    setError('Could not load campaigns. Check your connection and try again.');
                }
            } finally {
                setLoading(false);
            }
        }, 250);

        return () => clearTimeout(timer);
    }, [queryString, routes.data, routes.index]);

    useEffect(() => {
        if (!openMenuId) {
            return undefined;
        }
        const close = () => setOpenMenuId(null);
        document.addEventListener('click', close);
        return () => document.removeEventListener('click', close);
    }, [openMenuId]);

    const updateFilter = (key, value) => {
        setPage(1);
        setFilters((current) => ({ ...current, [key]: value }));
    };

    const hasActiveFilters = Object.entries(DEFAULT_FILTERS)
        .some(([key, defaultValue]) => filters[key] !== defaultValue);

    const deleteCampaign = async (campaign) => {
        // eslint-disable-next-line no-alert
        if (!window.confirm(`Delete the draft "${campaign.name}"? This cannot be undone from this page.`)) {
            return;
        }
        try {
            const response = await fetch(campaign.routes.destroy, {
                method: 'DELETE',
                headers: {
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                },
            });
            const body = await response.json().catch(() => ({}));
            if (!response.ok) {
                throw new Error(body.message || 'Delete failed.');
            }
            setFlash({ success: body.message || 'Campaign deleted.', errors: [] });
            // Refetch by nudging state; simplest is re-running the current query.
            setData((current) => ({
                ...current,
                campaigns: (current.campaigns || []).filter((row) => row.uuid !== campaign.uuid),
                pagination: current.pagination
                    ? { ...current.pagination, total: Math.max(0, current.pagination.total - 1) }
                    : current.pagination,
                stats: current.stats
                    ? { ...current.stats, totalCampaigns: Math.max(0, (current.stats.totalCampaigns || 1) - 1) }
                    : current.stats,
            }));
        } catch (deleteError) {
            setFlash({ success: null, errors: [deleteError.message] });
        }
    };

    const filterOptions = data.filters || payload.filters || {};

    return (
        <div className="admin-reach-campaigns-react">
            <header className="ecx-page-head">
                <div>
                    <h1 className="ecx-page-title">{data.title || 'Platform Email Campaigns'}</h1>
                    <p className="ecx-page-sub">{data.subtitle || ''}</p>
                </div>
                <div className="ecx-head-actions">
                    <a className="ecx-btn-secondary" href={routes.templates}>
                        <LayoutTemplate size={14} aria-hidden="true" />
                        Templates
                    </a>
                    <NewCampaignButton routes={routes} />
                </div>
            </header>

            {flash?.success && (
                <div className="ecx-flash is-success" role="status">
                    {flash.success}
                    <button type="button" onClick={() => setFlash(null)} aria-label="Dismiss message">
                        <X size={14} aria-hidden="true" />
                    </button>
                </div>
            )}
            {flash?.errors?.length > 0 && (
                <div className="ecx-flash is-error" role="alert">
                    {flash.errors.join(' ')}
                    <button type="button" onClick={() => setFlash(null)} aria-label="Dismiss message">
                        <X size={14} aria-hidden="true" />
                    </button>
                </div>
            )}

            <StatCards stats={data.stats} />

            <div className="ecx-layout">
                <section className="ecx-main" aria-label="Campaign list">
                    <div className="ecx-list-card">
                        <div className="ecx-toolbar">
                            <label className="ecx-search">
                                <Search size={14} aria-hidden="true" />
                                <input
                                    type="search"
                                    value={filters.search}
                                    placeholder="Search campaigns..."
                                    onChange={(event) => updateFilter('search', event.target.value)}
                                    aria-label="Search campaigns"
                                />
                            </label>
                            <select
                                className="ecx-select"
                                value={filters.status}
                                onChange={(event) => updateFilter('status', event.target.value)}
                                aria-label="Filter by status"
                            >
                                {(filterOptions.statusOptions || []).map((option) => (
                                    <option key={option.id} value={option.id}>{option.label}</option>
                                ))}
                            </select>
                            <select
                                className="ecx-select"
                                value={filters.audience}
                                onChange={(event) => updateFilter('audience', event.target.value)}
                                aria-label="Filter by audience"
                            >
                                <option value="all">All Audiences</option>
                                {(filterOptions.audienceOptions || []).map((option) => (
                                    <option key={option.id} value={option.id}>{option.label}</option>
                                ))}
                            </select>
                            <select
                                className="ecx-select"
                                value={filters.type}
                                onChange={(event) => updateFilter('type', event.target.value)}
                                aria-label="Filter by type"
                            >
                                {(filterOptions.typeOptions || []).map((option) => (
                                    <option key={option.id} value={option.id}>{option.label}</option>
                                ))}
                            </select>
                            <label className="ecx-date" title="Created on or after">
                                <CalendarDays size={14} aria-hidden="true" />
                                <input
                                    type="date"
                                    value={filters.dateFrom}
                                    onChange={(event) => updateFilter('dateFrom', event.target.value)}
                                    aria-label="Created from date"
                                />
                            </label>
                            <label className="ecx-date" title="Created on or before">
                                <input
                                    type="date"
                                    value={filters.dateTo}
                                    onChange={(event) => updateFilter('dateTo', event.target.value)}
                                    aria-label="Created to date"
                                />
                            </label>
                            {hasActiveFilters && (
                                <button
                                    type="button"
                                    className="ecx-clear"
                                    onClick={() => {
                                        setPage(1);
                                        setFilters({ ...DEFAULT_FILTERS });
                                    }}
                                >
                                    Clear
                                </button>
                            )}
                        </div>

                        {error && <div className="ecx-flash is-error" role="alert">{error}</div>}

                        <div className={loading ? 'ecx-loading' : undefined}>
                            <CampaignTable
                                campaigns={data.campaigns || []}
                                onDelete={deleteCampaign}
                                openMenuId={openMenuId}
                                setOpenMenuId={setOpenMenuId}
                            />
                        </div>

                        <Pagination
                            pagination={data.pagination || { page: 1, lastPage: 1, total: 0, from: 0, to: 0 }}
                            onPage={(next) => setPage(next)}
                        />
                    </div>

                    <FeatureStrip />
                </section>

                <aside className="ecx-rail">
                    <QuickActions routes={routes} />
                    <Insights
                        insights={data.insights}
                        range={insightsRange}
                        onRange={setInsightsRange}
                        analyticsUrl={routes.analytics}
                    />
                    <PopularTemplates templates={data.popularTemplates} templatesUrl={routes.templates} />
                </aside>
            </div>
        </div>
    );
}

export const mountAdminReachCampaigns = (mountNode = document.getElementById('admin-reach-campaigns-root')) => {
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }
    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<CampaignsPage payload={readPayload()} />);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => mountAdminReachCampaigns());
} else {
    mountAdminReachCampaigns();
}
