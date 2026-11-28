import { useCallback, useEffect, useMemo, useRef, useState, useTransition } from 'react';
import {
    downloadAwaitingOnboardingExport,
    fetchAwaitingOnboarding,
    resolveAwaitingOnboardingApi,
    sendAwaitingOnboardingAction,
    syncAwaitingOnboardingUrl,
} from '../services/awaitingOnboardingApi.js';

const asArray = (value) => (Array.isArray(value) ? value : []);
const toNumber = (value, fallback = 0) => {
    const number = Number(value);
    return Number.isFinite(number) ? number : fallback;
};

const emptyStats = {
    pending_count: 0,
    not_started_count: 0,
    in_progress_count: 0,
    billing_missing_count: 0,
    ready_to_finish_count: 0,
    completed_this_week_count: 0,
    avg_completion_rate: 0,
};

const emptyPayload = {
    meta: {
        title: 'Awaiting Onboarding',
        subtitle: 'Track gyms that still need setup, billing, domain verification, staff invitations, or go-live approval.',
        badge: 'All clear',
    },
    routes: {},
    api: resolveAwaitingOnboardingApi(),
    filters: {},
    filterOptions: {},
    metrics: [],
    tabs: [],
    table: { rows: [], total: 0, from: 0, to: 0 },
    pagination: { shouldRender: false, currentPage: 1, lastPage: 1, perPage: 8, total: 0, pages: [] },
    checklistHealth: { totalSteps: 0, completionPercent: 0, items: [], helperText: 'No onboarding steps are currently pending.' },
    nextUp: [],
    attentionItems: [],
    quickActions: [],
    recentActivity: { items: [], emptyMessage: 'No recent onboarding activity.', showLink: false },
    funnel: [],
    commonBlockers: [],
};

const normalizeFilters = (filters = {}) => ({
    search: filters.search ?? '',
    status: filters.status || 'all',
    billing_status: filters.billing_status ?? filters.billingStatus ?? '',
    domain_status: filters.domain_status ?? filters.domainStatus ?? '',
    plan: filters.plan ?? '',
    activity: filters.activity ?? '',
    sort: filters.sort || 'newest',
    date_from: filters.date_from ?? filters.dateFrom ?? '',
    date_to: filters.date_to ?? filters.dateTo ?? '',
    page: toNumber(filters.page, 1),
    per_page: toNumber(filters.per_page ?? filters.perPage, 8),
});

const numberMetric = (id, label, value, caption, tone, icon, extra = {}) => ({
    id,
    label,
    value: id === 'completion_rate' ? `${value}%` : Number(value || 0).toLocaleString(),
    caption,
    trend: null,
    tone,
    icon,
    sparkline: value > 0 ? extra.sparkline : [],
    ...extra,
});

const buildMetrics = (stats = emptyStats) => ([
    numberMetric('pending', 'Pending Gyms', stats.pending_count, stats.pending_count > 0 ? 'Needs setup' : 'No gyms waiting', 'blue', 'building'),
    numberMetric('completed', 'Completed This Week', stats.completed_this_week_count, stats.completed_this_week_count > 0 ? 'Completed from queue' : 'No completions this week', 'green', 'check'),
    numberMetric('billing_missing', 'Billing Setup Missing', stats.billing_missing_count, stats.billing_missing_count > 0 ? 'Needs review' : 'No billing blockers', 'orange', 'card'),
    numberMetric('completion_rate', 'Avg. Completion Rate', stats.avg_completion_rate, stats.pending_count > 0 ? 'All pending' : 'No active onboarding', 'purple', 'timer', {
        percent: toNumber(stats.avg_completion_rate),
    }),
]);

const statusTabs = (stats = emptyStats, filters = {}, baseUrl = '/admin/gyms/awaiting-onboarding') => ([
    ['all', 'All', stats.pending_count],
    ['not_started', 'Not Started', stats.not_started_count],
    ['in_progress', 'In Progress', stats.in_progress_count],
    ['billing_missing', 'Billing Missing', stats.billing_missing_count],
    ['ready_to_finish', 'Ready to Finish', stats.ready_to_finish_count],
]).map(([value, label, count]) => ({
    value,
    label,
    count: toNumber(count),
    active: (filters.status || 'all') === value,
    url: value === 'all' ? baseUrl : `${baseUrl}?status=${value}`,
}));

const toneForBilling = (status) => ({
    complete: 'green',
    incomplete: 'orange',
    not_started: 'muted',
    failed: 'red',
}[status] || 'muted');

const toneForDomain = (status) => ({
    verified: 'green',
    missing: 'muted',
    warning: 'orange',
    failed: 'red',
}[status] || 'muted');

const relativeLabel = (value) => {
    if (!value) {
        return 'No activity';
    }

    const date = new Date(value);
    if (Number.isNaN(date.getTime())) {
        return 'No activity';
    }

    const seconds = Math.max(0, Math.round((Date.now() - date.getTime()) / 1000));
    if (seconds < 60) return 'just now';
    const minutes = Math.round(seconds / 60);
    if (minutes < 60) return `${minutes}m ago`;
    const hours = Math.round(minutes / 60);
    if (hours < 48) return `${hours}h ago`;
    const days = Math.round(hours / 24);
    if (days < 14) return `${days}d ago`;
    return date.toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' });
};

const dateLabel = (value) => {
    if (!value) {
        return 'No activity';
    }

    const date = new Date(value);
    if (Number.isNaN(date.getTime())) {
        return 'No activity';
    }

    return date.toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' });
};

const primaryLabel = (gym = {}) => {
    if (gym.available_actions?.includes('go_live')) return 'Go Live';
    if (gym.available_actions?.includes('review_billing')) return 'Review Billing';
    if (gym.available_actions?.includes('fix_domain')) return 'Fix Domain';
    if (gym.onboarding?.status === 'not_started') return 'Start Onboarding';
    return 'Resume';
};

const normalizeGymRow = (gym = {}) => {
    const owner = gym.owner ?? {};
    const onboarding = gym.onboarding ?? {};
    const plan = gym.plan ?? {};
    const billing = gym.billing_setup ?? {};
    const domain = gym.domain ?? {};

    return {
        id: gym.id,
        name: gym.name || 'Unnamed Gym',
        email: gym.email || 'No gym email',
        initials: gym.initials || 'G',
        owner: {
            id: owner.id,
            name: owner.name || 'No owner',
            email: owner.email || 'No owner email',
            initials: owner.initials || 'O',
            avatarTone: owner.avatar_tone || owner.avatarTone || 'blue',
            avatarUrl: owner.avatar_url || null,
        },
        location: {
            label: gym.location?.label || [gym.location?.city, gym.location?.country, gym.location?.postcode].filter(Boolean).join(', '),
            city: gym.location?.city || '',
            postcode: gym.location?.postcode || '',
        },
        plan: {
            label: plan.name || 'Not Selected',
            tone: plan.tone || (String(plan.slug || '').includes('pro') ? 'blue' : 'muted'),
        },
        progress: {
            completedSteps: toNumber(onboarding.completed_steps),
            totalSteps: toNumber(onboarding.total_steps, 6),
            percent: toNumber(onboarding.completion_percentage),
            steps: asArray(onboarding.steps).map((step) => ({
                id: step.key || step.id,
                label: step.label,
                status: step.status || 'not_started',
            })),
        },
        queueStatus: onboarding.status || 'not_started',
        billingSetup: {
            label: billing.label || 'Not Started',
            tone: toneForBilling(billing.status),
            status: billing.status || 'not_started',
        },
        domain: {
            label: domain.domain || 'Not Added',
            tone: toneForDomain(domain.status),
            verified: domain.status === 'verified',
            status: domain.status || 'missing',
        },
        users: toNumber(gym.users_count),
        created: {
            date: gym.created_label || dateLabel(gym.created_at),
            relative: gym.created_relative || relativeLabel(gym.created_at),
        },
        lastActivity: {
            date: gym.last_activity_label || dateLabel(gym.last_activity_at),
            relative: gym.last_activity_relative || relativeLabel(gym.last_activity_at),
        },
        availableActions: asArray(gym.available_actions),
        actions: {
            ...(gym.actions ?? {}),
            primaryLabel: gym.actions?.primary_label || primaryLabel(gym),
            onboarding: gym.actions?.resume_onboarding || gym.actions?.start_onboarding || gym.actions?.open_checklist,
            checklist: gym.actions?.open_checklist,
            magicSso: gym.actions?.magic_sso,
            reviewed: gym.actions?.mark_reviewed,
        },
    };
};

const normalizePagination = (meta = {}, filters = {}) => {
    const currentPage = toNumber(meta.current_page ?? meta.currentPage, 1);
    const lastPage = toNumber(meta.last_page ?? meta.lastPage, 1);
    const total = toNumber(meta.total, 0);
    const pages = total > 0
        ? Array.from({ length: Math.min(5, lastPage) }, (_, index) => {
            const start = Math.max(1, Math.min(currentPage - 2, lastPage - 4));
            const page = start + index;
            return page <= lastPage ? { page, url: '#', current: page === currentPage } : null;
        }).filter(Boolean)
        : [];

    return {
        shouldRender: total > 0 && lastPage > 1,
        currentPage,
        lastPage,
        perPage: toNumber(meta.per_page ?? meta.perPage ?? filters.per_page, 8),
        total,
        from: toNumber(meta.from, total > 0 ? ((currentPage - 1) * toNumber(meta.per_page ?? filters.per_page, 8)) + 1 : 0),
        to: toNumber(meta.to, 0),
        prevUrl: currentPage > 1 ? '#' : null,
        nextUrl: currentPage < lastPage ? '#' : null,
        pages,
    };
};

const normalizeChecklistHealth = (health = {}) => {
    const total = toNumber(health.total_steps ?? health.totalSteps);
    const completed = toNumber(health.completed);
    const inProgress = toNumber(health.in_progress ?? health.inProgress);
    const missing = toNumber(health.missing);
    const notStarted = toNumber(health.not_started ?? health.notStarted);
    const percent = (value) => (total > 0 ? Math.round((value / total) * 100) : 0);

    return {
        totalSteps: total,
        completionPercent: percent(completed),
        helperText: total > 0 ? `${total} steps in total across all pending gyms` : 'No onboarding steps are currently pending.',
        items: [
            { label: 'Completed', value: completed, percent: percent(completed), tone: 'green' },
            { label: 'In Progress', value: inProgress, percent: percent(inProgress), tone: 'blue' },
            { label: 'Missing', value: missing, percent: percent(missing), tone: 'orange' },
            { label: 'Not Started', value: notStarted, percent: percent(notStarted), tone: 'slate' },
        ],
    };
};

const normalizeAttention = (attention = {}) => ([
    { label: 'Billing setup missing', value: toNumber(attention.billing_setup_missing), tone: 'red', icon: 'card', filter: { status: 'billing_missing', billing_status: 'incomplete' } },
    { label: 'Domain not added', value: toNumber(attention.domain_not_added), tone: 'orange', icon: 'warning', filter: { domain_status: 'missing' } },
    { label: 'No activity in 48h+', value: toNumber(attention.no_activity_48h), tone: 'red', icon: 'alert', filter: { activity: 'no_activity_48h' } },
]);

const normalizeQuickActions = (stats = emptyStats, attention = {}, selectedCount = 0, actionLoading = {}) => {
    const billingMissing = toNumber(stats.billing_missing_count);

    // Neither email exists yet. These buttons used to report "sent" while
    // nothing went out, so they stay switched off and say so.
    const noEmailReason = 'Not available yet. Contact the owner yourself.';

    return [
        {
            id: 'send_reminder',
            label: 'Send Onboarding Reminder',
            description: noEmailReason,
            icon: 'send',
            disabled: true,
            disabledReason: noEmailReason,
            loading: false,
        },
        {
            id: 'domain_instructions',
            label: 'Resend Domain Instructions',
            description: noEmailReason,
            icon: 'mail',
            disabled: true,
            disabledReason: noEmailReason,
            loading: false,
        },
        {
            id: 'review_billing',
            label: 'Review Billing Setup',
            description: billingMissing > 0 ? `${billingMissing} incomplete ${billingMissing === 1 ? 'setup' : 'setups'}` : 'No pending gyms available.',
            icon: 'card',
            disabled: billingMissing === 0 || Boolean(actionLoading.review_billing),
            disabledReason: billingMissing === 0 ? 'No pending gyms available.' : null,
            loading: Boolean(actionLoading.review_billing),
        },
    ];
};

const normalizeActivity = (activity = []) => {
    const items = asArray(activity).map((item) => ({
        id: item.id,
        label: item.message || `${item.gym_name} updated onboarding`,
        description: item.created_at ? `${dateLabel(item.created_at)} · ${relativeLabel(item.created_at)}` : '',
        tone: item.type === 'billing_missing' ? 'orange' : 'green',
        icon: item.type === 'billing_missing' ? 'warning' : 'check',
    }));

    return {
        items,
        emptyMessage: 'No recent onboarding activity.',
        url: '/super-admin/activity',
        showLink: items.length > 0,
    };
};

const normalizeFunnel = (funnel = {}) => ([
    ['profile_setup', 'Profile Setup'],
    ['package_selected', 'Package Selected'],
    ['billing_setup', 'Billing Setup'],
    ['domain_added', 'Domain Added'],
    ['go_live', 'Go Live'],
]).map(([id, label]) => ({
    id,
    label,
    value: toNumber(funnel[id]?.count),
    percent: toNumber(funnel[id]?.percentage),
}));

const normalizeBlockers = (blockers = {}) => ([
    { id: 'billing_information_incomplete', label: 'Billing information incomplete', value: toNumber(blockers.billing_information_incomplete), tone: 'orange', icon: 'warning', filter: { status: 'billing_missing', billing_status: 'incomplete' } },
    { id: 'domain_not_added_or_verified', label: 'Domain not added or verified', value: toNumber(blockers.domain_not_added_or_verified), tone: 'orange', icon: 'warning', filter: { domain_status: 'missing' } },
    { id: 'no_staff_invited_yet', label: 'No staff invited yet', value: toNumber(blockers.no_staff_invited_yet), tone: 'purple', icon: 'users', filter: { status: 'not_started' } },
]);

const normalizeFilterOptions = (payload = {}) => {
    const options = payload.filter_options ?? payload.filterOptions ?? {};

    return {
        statuses: options.statuses ?? [],
        billingStatuses: options.billing_statuses ?? [],
        domainStatuses: options.domain_statuses ?? [],
        plans: options.plans ?? [],
        activity: options.activity ?? [],
        sorts: options.sorts ?? payload.filterOptions?.sorts ?? [
            { value: 'newest', label: 'Newest First' },
            { value: 'oldest', label: 'Oldest First' },
            { value: 'last_activity', label: 'Last Activity' },
            { value: 'completion_progress', label: 'Completion Progress' },
            { value: 'billing_missing', label: 'Billing Missing' },
            { value: 'domain_missing', label: 'Domain Missing' },
        ],
        perPage: options.per_page ?? payload.filterOptions?.perPage ?? [8, 10, 20, 50],
    };
};

const normalizePayload = (payload = {}, selectedCount = 0, actionLoading = {}) => {
    if (!payload.data && payload.table) {
        const legacyStats = payload.derivedStats ? {
            pending_count: toNumber(payload.derivedStats.pendingCount),
            not_started_count: toNumber(payload.derivedStats.notStartedCount),
            in_progress_count: toNumber(payload.derivedStats.inProgressCount),
            billing_missing_count: toNumber(payload.derivedStats.billingMissingCount),
            ready_to_finish_count: toNumber(payload.derivedStats.readyToFinishCount),
            completed_this_week_count: toNumber(payload.derivedStats.completedThisWeekCount),
            avg_completion_rate: toNumber(payload.derivedStats.avgCompletionRate),
        } : { ...emptyStats, ...(payload.stats ?? {}) };
        const filters = normalizeFilters(payload.filters);
        const routes = {
            index: '/admin/gyms/awaiting-onboarding',
            allGyms: '/admin/gyms',
            create: '/admin/gyms/create',
            ...(payload.routes ?? {}),
        };

        return {
            ...emptyPayload,
            ...payload,
            routes,
            api: resolveAwaitingOnboardingApi(payload.api),
            filters,
            filterOptions: normalizeFilterOptions(payload),
            stats: legacyStats,
            metrics: payload.metrics?.length ? payload.metrics : buildMetrics(legacyStats),
            tabs: statusTabs(legacyStats, filters, routes.index),
            gyms: asArray(payload.table.rows),
            quickActions: normalizeQuickActions(legacyStats, {}, selectedCount, actionLoading),
        };
    }

    const stats = { ...emptyStats, ...(payload.stats ?? {}) };
    const filters = normalizeFilters(payload.filters);
    const rows = asArray(payload.data).map(normalizeGymRow);
    const meta = {
        title: 'Awaiting Onboarding',
        subtitle: 'Track gyms that still need setup, billing, domain verification, staff invitations, or go-live approval.',
        badge: stats.pending_count > 0 ? `${stats.pending_count} pending` : 'All clear',
        ...(payload.page_meta ?? payload.pageMeta ?? {}),
    };
    const routes = {
        index: '/admin/gyms/awaiting-onboarding',
        allGyms: '/admin/gyms',
        create: '/admin/gyms/create',
        ...(payload.routes ?? {}),
    };
    const attentionItems = normalizeAttention(payload.needs_attention);

    return {
        ...emptyPayload,
        meta,
        routes,
        api: resolveAwaitingOnboardingApi(payload.api),
        filters,
        filterOptions: normalizeFilterOptions(payload),
        stats,
        gyms: rows,
        metrics: buildMetrics(stats),
        tabs: statusTabs(stats, filters, routes.index),
        table: {
            rows,
            total: toNumber(payload.meta?.total),
            from: toNumber(payload.meta?.from),
            to: toNumber(payload.meta?.to),
            emptyState: {
                title: 'All gyms are active',
                description: 'There are no gyms waiting to complete onboarding right now.',
                primaryAction: { label: 'Invite Gym', url: routes.create },
                secondaryAction: { label: 'View All Gyms', url: routes.allGyms },
            },
        },
        pagination: normalizePagination(payload.meta, filters),
        checklistHealth: normalizeChecklistHealth(payload.checklist_health),
        nextUp: asArray(payload.next_up).map((item) => ({
            id: item.gym_id,
            name: item.gym_name,
            initials: item.initials,
            completedSteps: item.completed_steps,
            totalSteps: item.total_steps,
            percent: item.completion_percentage,
            url: item.url || `/admin/gyms/${item.gym_id}/onboarding`,
        })),
        attentionItems,
        quickActions: normalizeQuickActions(stats, payload.needs_attention, selectedCount, actionLoading),
        recentActivity: normalizeActivity(payload.recent_activity),
        funnel: normalizeFunnel(payload.funnel),
        commonBlockers: normalizeBlockers(payload.common_blockers),
    };
};

export const showAwaitingOnboardingToast = (message, tone = 'success') => {
    const container = document.getElementById('toast-container') || document.body;
    const toast = document.createElement('div');
    toast.className = `aob-toast is-${tone}`;
    toast.setAttribute('role', tone === 'error' ? 'alert' : 'status');
    toast.textContent = message;
    container.appendChild(toast);
    window.setTimeout(() => toast.classList.add('is-visible'), 10);
    window.setTimeout(() => toast.remove(), 4200);
};

export function useAwaitingOnboarding(initialPayload = {}) {
    const initial = useMemo(() => normalizePayload(initialPayload), [initialPayload]);
    const [data, setData] = useState(initial);
    const [filters, setFilters] = useState(initial.filters);
    const [selectedIds, setSelectedIds] = useState(() => new Set());
    const [error, setError] = useState(null);
    const [isLoading, setIsLoading] = useState(false);
    const [actionLoading, setActionLoading] = useState({});
    const [isPending, startTransition] = useTransition();
    const abortRef = useRef(null);
    const searchTimerRef = useRef(null);
    const api = useMemo(() => resolveAwaitingOnboardingApi(data.api), [data.api]);

    const refresh = useCallback(async (nextFilters = filters, { keepSelection = false } = {}) => {
        abortRef.current?.abort();
        const controller = new AbortController();
        abortRef.current = controller;
        setError(null);
        setIsLoading(true);

        try {
            const payload = await fetchAwaitingOnboarding(api, nextFilters, controller.signal);
            const normalized = normalizePayload({
                ...payload,
                routes: data.routes,
                api,
                filters: nextFilters,
            }, selectedIds.size, actionLoading);
            startTransition(() => {
                setData(normalized);
                setFilters(normalized.filters);
                if (!keepSelection) {
                    setSelectedIds(new Set());
                }
            });
            syncAwaitingOnboardingUrl(data.routes.index ?? window.location.pathname, normalized.filters);
        } catch (requestError) {
            if (!['AbortError', 'CanceledError'].includes(requestError?.name)) {
                setError(requestError);
                showAwaitingOnboardingToast(requestError?.message || 'Failed to load onboarding gyms.', 'error');
            }
        } finally {
            setIsLoading(false);
        }
    }, [actionLoading, api, data.routes, filters, selectedIds.size]);

    const updateFilters = useCallback((patch, options = {}) => {
        const nextFilters = normalizeFilters({
            ...filters,
            ...patch,
            page: patch.page ?? 1,
        });

        setFilters(nextFilters);
        setSelectedIds(new Set());

        if (options.debounce || Object.prototype.hasOwnProperty.call(patch, 'search')) {
            window.clearTimeout(searchTimerRef.current);
            searchTimerRef.current = window.setTimeout(() => refresh(nextFilters), 300);
            return;
        }

        void refresh(nextFilters);
    }, [filters, refresh]);

    const withActionLoading = useCallback(async (key, task) => {
        setActionLoading((current) => ({ ...current, [key]: true }));
        try {
            return await task();
        } finally {
            setActionLoading((current) => {
                const next = { ...current };
                delete next[key];
                return next;
            });
        }
    }, []);

    const runAction = useCallback(async (action, options = {}) => (
        withActionLoading(options.loadingKey || action, async () => {
            try {
                if (action === 'export') {
                    await downloadAwaitingOnboardingExport(api, filters);
                    showAwaitingOnboardingToast('Export downloaded.');
                    return null;
                }

                const bulkUrl = {
                    send_reminder: api.send_reminder,
                    domain_instructions: api.domain_instructions,
                    review_billing: api.review_billing,
                }[action];
                const url = options.url || bulkUrl;
                if (!url) {
                    throw new Error('This onboarding action is not available yet.');
                }

                const ids = options.ids ?? [...selectedIds];
                const payload = bulkUrl && !options.url
                    ? { gym_ids: ids, filters: options.filters ?? filters }
                    : {};

                const result = await sendAwaitingOnboardingAction(url, payload);
                showAwaitingOnboardingToast(result?.message || 'Action completed.');
                await refresh(filters);
                return result;
            } catch (actionError) {
                showAwaitingOnboardingToast(actionError?.message || 'Unable to complete action. Please try again.', 'error');
                throw actionError;
            }
        })
    ), [api, filters, refresh, selectedIds, withActionLoading]);

    const toggleGym = useCallback((gymId) => {
        setSelectedIds((current) => {
            const next = new Set(current);
            if (next.has(gymId)) {
                next.delete(gymId);
            } else {
                next.add(gymId);
            }
            return next;
        });
    }, []);

    const toggleAllGyms = useCallback((checked) => {
        setSelectedIds(checked ? new Set(data.gyms.map((gym) => gym.id)) : new Set());
    }, [data.gyms]);

    useEffect(() => {
        void refresh(filters, { keepSelection: true });

        return () => {
            abortRef.current?.abort();
            window.clearTimeout(searchTimerRef.current);
        };
    // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    const payload = useMemo(() => normalizePayload({
        ...data,
        filters,
    }, selectedIds.size, actionLoading), [actionLoading, data, filters, selectedIds.size]);

    return {
        payload,
        gyms: payload.gyms,
        stats: payload.stats,
        checklistHealth: payload.checklistHealth,
        needsAttention: payload.attentionItems,
        nextUp: payload.nextUp,
        recentActivity: payload.recentActivity,
        funnel: payload.funnel,
        commonBlockers: payload.commonBlockers,
        pagination: payload.pagination,
        filters,
        selectedIds,
        selectedCount: selectedIds.size,
        isLoading: isLoading || isPending,
        isError: Boolean(error),
        error,
        actionLoading,
        refetch: () => refresh(filters, { keepSelection: true }),
        setSearch: (search) => updateFilters({ search }, { debounce: true }),
        setStatus: (status) => updateFilters({ status }),
        setSort: (sort) => updateFilters({ sort }),
        setDateRange: ({ date_from = '', date_to = '' } = {}) => updateFilters({ date_from, date_to }),
        setFilter: (patch) => updateFilters(patch),
        setPage: (page) => updateFilters({ page }),
        setPerPage: (perPage) => updateFilters({ per_page: perPage, page: 1 }),
        runAction,
        toggleGym,
        toggleAllGyms,
        clearSelection: () => setSelectedIds(new Set()),
    };
}
