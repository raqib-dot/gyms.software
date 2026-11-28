import { useCallback, useEffect, useMemo, useRef, useState, useTransition } from 'react';
import {
    approveApproval,
    bulkApprovalAction,
    downloadApprovalExport,
    exportSelectedApprovals,
    fetchApprovalDetail,
    fetchApprovalQueue,
    resolveApprovalApi,
    rejectApproval,
    syncApprovalUrl,
} from '../services/adminApprovalsApi';

const emptyPayload = {
    meta: { title: 'Awaiting Approval', subtitle: 'New signups are waiting for a system admin to review and approve.' },
    routes: {},
    api: {},
    filters: {},
    filterOptions: {},
    approvals: [],
    summary: { total_pending: 0, manual_review: 0, ready_to_approve: 0, avg_wait_time: '0m' },
    insights: { todays_pending: 0, approved_today: 0, rejected_today: 0 },
    pagination: { current_page: 1, per_page: 5, total: 0, last_page: 1, from: 0, to: 0 },
};

const toNumber = (value, fallback = 0) => {
    const number = Number(value);
    return Number.isFinite(number) ? number : fallback;
};

const normalizeFilters = (filters = {}) => ({
    q: filters.q ?? filters.search ?? '',
    role: filters.role ?? '',
    gym_id: filters.gym_id ?? '',
    status: filters.status ?? '',
    risk: filters.risk ?? '',
    sort: filters.sort ?? 'newest',
    page: toNumber(filters.page, 1),
    per_page: toNumber(filters.per_page ?? filters.perPage, 5),
});

const metricValue = (metrics, id, fallback = 0) => {
    const metric = metrics.find((item) => item.id === id);
    return toNumber(String(metric?.value ?? fallback).replaceAll(',', ''), fallback);
};

const normalizeSummary = (payload = {}) => {
    if (payload.summary) {
        return {
            total_pending: toNumber(payload.summary.total_pending),
            manual_review: toNumber(payload.summary.manual_review),
            ready_to_approve: toNumber(payload.summary.ready_to_approve),
            avg_wait_time: payload.summary.avg_wait_time ?? '0m',
        };
    }

    const metrics = Array.isArray(payload.metrics) ? payload.metrics : [];

    return {
        total_pending: metricValue(metrics, 'totalPending'),
        manual_review: metricValue(metrics, 'manualReview'),
        ready_to_approve: metricValue(metrics, 'readyToApprove'),
        avg_wait_time: metrics.find((item) => item.id === 'avgWaitTime')?.value ?? '0m',
    };
};

const normalizeInsights = (payload = {}) => {
    if (payload.insights && !Array.isArray(payload.insights)) {
        return payload.insights;
    }

    const byLabel = Object.fromEntries((payload.insights ?? []).map((item) => [item.label, item.value]));

    return {
        todays_pending: toNumber(byLabel["Today's Pending"]),
        approved_today: toNumber(byLabel['Approved Today']),
        rejected_today: toNumber(byLabel['Rejected Today']),
    };
};

const normalizePagination = (payload = {}) => {
    const pagination = payload.meta?.current_page ? payload.meta : (payload.pagination ?? {});

    return {
        current_page: toNumber(pagination.current_page ?? pagination.currentPage, 1),
        per_page: toNumber(pagination.per_page ?? pagination.perPage, 5),
        total: toNumber(pagination.total, payload.table?.total ?? 0),
        last_page: toNumber(pagination.last_page ?? pagination.lastPage, 1),
        from: toNumber(pagination.from ?? payload.table?.from, 0),
        to: toNumber(pagination.to ?? payload.table?.to, 0),
    };
};

const normalizeApproval = (approval = {}) => {
    if (approval.user) {
        return approval;
    }

    const manual = Boolean(approval.actions?.primary?.manualApproval);

    return {
        id: approval.id,
        user: {
            id: approval.id,
            name: approval.name,
            email: approval.email,
            phone: approval.phone ?? null,
            initials: approval.initials,
            avatar_tone: approval.avatarTone,
        },
        role: approval.role?.key,
        role_label: approval.role?.label,
        role_tone: approval.role?.tone,
        gym: approval.gym ? {
            id: approval.gym.id,
            name: approval.gym.name,
            url: approval.gym.url,
            plan_name: approval.gym.plan,
            package_selected: !manual,
        } : null,
        submitted_at: approval.submitted?.iso,
        submitted_label: approval.submitted?.date,
        submitted_relative: approval.submitted?.relative,
        status: manual ? 'manual_review' : 'ready_to_approve',
        status_label: manual ? 'Manual Review' : 'Ready to Approve',
        status_tone: manual ? 'manual' : 'ready',
        risk_level: manual ? 'medium' : 'low',
        risk_label: approval.risk?.label,
        risk_tone: approval.risk?.tone,
        flags: approval.flags ?? (approval.risk?.detail ? [approval.risk.detail] : []),
        email_verified: true,
        billing_method_selected: !manual,
        actions: approval.actions,
    };
};

const normalizeFilterOptions = (payload = {}) => {
    const options = payload.filter_options ?? payload.filterOptions ?? {};

    return {
        roles: options.roles ?? [],
        gyms: (options.gyms ?? []).map((gym) => ({
            value: String(gym.value ?? gym.id ?? ''),
            label: gym.label ?? gym.name ?? '',
            id: gym.id ?? gym.value,
            name: gym.name ?? gym.label,
        })),
        statuses: options.statuses ?? [],
        risks: options.risks ?? [],
        sorts: options.sorts ?? [],
        rowsPerPage: options.rowsPerPage ?? options.rows_per_page ?? [5, 10, 25, 50],
    };
};

const normalizePayload = (payload = {}) => ({
    ...emptyPayload,
    meta: {
        ...emptyPayload.meta,
        ...(payload.meta ?? {}),
        badge: payload.meta?.badge ?? `${normalizeSummary(payload).total_pending} pending`,
    },
    routes: { ...(payload.routes ?? {}) },
    api: resolveApprovalApi(payload.api),
    filters: normalizeFilters(payload.filters),
    filterOptions: normalizeFilterOptions(payload),
    approvals: (payload.data ?? payload.table?.rows ?? []).map(normalizeApproval),
    summary: normalizeSummary(payload),
    insights: normalizeInsights(payload),
    pagination: normalizePagination(payload),
    table: payload.table ?? {},
});

export const showApprovalToast = (message, tone = 'success') => {
    const container = document.getElementById('toast-container') || document.body;
    const toast = document.createElement('div');
    toast.className = `aap-toast is-${tone}`;
    toast.setAttribute('role', tone === 'error' ? 'alert' : 'status');
    toast.textContent = message;
    container.appendChild(toast);
    window.setTimeout(() => toast.classList.add('is-visible'), 10);
    window.setTimeout(() => toast.remove(), 4200);
};

export function useApprovalQueue(initialPayload) {
    const initial = useMemo(() => normalizePayload(initialPayload), [initialPayload]);
    const [data, setData] = useState(initial);
    const [filters, setFilters] = useState(initial.filters);
    const [selectedIds, setSelectedIds] = useState(() => new Set());
    const [error, setError] = useState(null);
    const [isLoading, setIsLoading] = useState(false);
    const [actionLoading, setActionLoading] = useState({});
    const [activeDetail, setActiveDetail] = useState(null);
    const [detailLoading, setDetailLoading] = useState(false);
    const [detailError, setDetailError] = useState(null);
    const [isPending, startTransition] = useTransition();
    const abortRef = useRef(null);
    const detailRequestRef = useRef(0);
    const api = useMemo(() => resolveApprovalApi(data.api), [data.api]);

    const applyPayload = useCallback((payload) => {
        const normalized = normalizePayload(payload);
        startTransition(() => {
            setData(normalized);
            setFilters(normalized.filters);
            setSelectedIds(new Set());
        });
        syncApprovalUrl(normalized.routes.index ?? window.location.pathname, normalized.filters);
    }, []);

    const refresh = useCallback(async (nextFilters = filters) => {
        abortRef.current?.abort();
        const controller = new AbortController();
        abortRef.current = controller;
        setError(null);
        setIsLoading(true);

        try {
            const payload = await fetchApprovalQueue(api, nextFilters, controller.signal);
            applyPayload(payload);
        } catch (requestError) {
            if (!['AbortError', 'CanceledError'].includes(requestError?.name)) {
                setError(requestError);
            }
        } finally {
            setIsLoading(false);
        }
    }, [api, applyPayload, filters]);

    const updateFilters = useCallback((nextFilters) => {
        const normalized = normalizeFilters({ ...filters, ...nextFilters, page: nextFilters.page ?? 1 });
        setFilters(normalized);
        void refresh(normalized);
    }, [filters, refresh]);

    const toggleApproval = useCallback((approvalId) => {
        setSelectedIds((current) => {
            const next = new Set(current);
            if (next.has(approvalId)) {
                next.delete(approvalId);
            } else {
                next.add(approvalId);
            }
            return next;
        });
    }, []);

    const toggleAllApprovals = useCallback((checked) => {
        setSelectedIds(checked ? new Set(data.approvals.map((approval) => approval.id)) : new Set());
    }, [data.approvals]);

    const clearSelection = useCallback(() => setSelectedIds(new Set()), []);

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

    const openApproval = useCallback(async (approval, mode = 'detail') => {
        const requestId = detailRequestRef.current + 1;
        detailRequestRef.current = requestId;
        setActiveDetail({ approval, mode });
        setDetailError(null);
        setDetailLoading(true);

        try {
            const detail = await fetchApprovalDetail(api, approval);
            if (detailRequestRef.current === requestId) {
                setActiveDetail({ approval: detail.approval ?? detail, mode });
            }
        } catch (requestError) {
            if (detailRequestRef.current === requestId) {
                setDetailError(requestError);
            }
        } finally {
            if (detailRequestRef.current === requestId) {
                setDetailLoading(false);
            }
        }
    }, [api]);

    const closeApproval = useCallback(() => {
        detailRequestRef.current += 1;
        setActiveDetail(null);
        setDetailError(null);
        setDetailLoading(false);
    }, []);

    const approve = useCallback(async (approval, mode = 'standard', notes = '') => (
        withActionLoading(`${approval.id}:approve`, async () => {
            const result = await approveApproval(api, approval, { mode, notes });
            // The gym's hosting node only queued the approval: the signup is
            // still waiting, so say that instead of reporting a success.
            if (result?.queued) {
                showApprovalToast(result.message || 'Not approved yet. The approval is queued and will be sent again automatically.', 'error');
            } else {
                showApprovalToast(mode === 'manual' ? 'Manual approval successful.' : 'Approval successful.');
            }
            closeApproval();
            await refresh(filters);
        })
    ), [api, closeApproval, filters, refresh, withActionLoading]);

    const reject = useCallback(async (approval, reason, notes = '') => (
        withActionLoading(`${approval.id}:reject`, async () => {
            await rejectApproval(api, approval, { reason, notes });
            showApprovalToast('User rejected.');
            closeApproval();
            await refresh(filters);
        })
    ), [api, closeApproval, filters, refresh, withActionLoading]);

    const approveAllReady = useCallback(async (overrideIds = null) => {
        const ids = overrideIds ?? data.approvals
            .filter((approval) => approval.status === 'ready_to_approve' && approval.risk_level === 'low')
            .map((approval) => approval.id);

        if (ids.length === 0) {
            showApprovalToast('No ready low-risk approvals selected.', 'error');
            return;
        }

        // Both buttons call this without waiting for it, so a failed request
        // has to be reported here or the page would show nothing at all.
        try {
            await withActionLoading('bulk:approve_ready', async () => {
                const result = await bulkApprovalAction(api, { action: 'approve_ready', ids });
                const someNotApproved = result.queued_count > 0 || (result.skipped?.length ?? 0) > 0;
                showApprovalToast(result.message || 'Bulk action completed.', someNotApproved ? 'error' : 'success');
                await refresh(filters);
            });
        } catch (requestError) {
            showApprovalToast(requestError.message || 'Could not approve the signups. Try again.', 'error');
        }
    }, [api, data.approvals, filters, refresh, withActionLoading]);

    const markSelectedManual = useCallback(async () => {
        if (selectedIds.size === 0) {
            return;
        }

        await withActionLoading('bulk:manual_review', async () => {
            try {
                const result = await bulkApprovalAction(api, { action: 'manual_review', ids: [...selectedIds] });
                showApprovalToast(result.message || 'Bulk action completed.');
            } catch (requestError) {
                showApprovalToast(requestError.message || 'Bulk action failed.', 'error');
                return;
            }
            await refresh(filters);
        });
    }, [api, filters, refresh, selectedIds, withActionLoading]);

    const exportPending = useCallback(async () => {
        await withActionLoading('export:pending', async () => {
            await downloadApprovalExport(api, filters);
            showApprovalToast('Export downloaded.');
        });
    }, [api, filters, withActionLoading]);

    const exportSelected = useCallback(() => {
        const selected = data.approvals.filter((approval) => selectedIds.has(approval.id));
        if (selected.length === 0) {
            showApprovalToast('Select approvals to export.', 'error');
            return;
        }

        exportSelectedApprovals(selected);
        showApprovalToast('Selected approvals exported.');
    }, [data.approvals, selectedIds]);

    const setManualReviewFilter = useCallback(() => {
        updateFilters({ status: 'manual_review', sort: 'highest_risk', page: 1 });
        window.requestAnimationFrame(() => {
            document.getElementById('approval-queue-table')?.focus({ preventScroll: true });
            document.getElementById('approval-queue-table')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
        });
    }, [updateFilters]);

    useEffect(() => () => abortRef.current?.abort(), []);

    return {
        data,
        filters,
        selectedIds,
        error,
        isLoading: isLoading || isPending,
        isRefetching: isLoading && data.approvals.length > 0,
        activeDetail,
        detailLoading,
        detailError,
        actionLoading,
        updateFilters,
        refresh: () => refresh(filters),
        goToPage: (page) => updateFilters({ page }),
        setRowsPerPage: (perPage) => updateFilters({ per_page: perPage, page: 1 }),
        toggleApproval,
        toggleAllApprovals,
        clearSelection,
        openApproval,
        closeApproval,
        approve,
        reject,
        approveAllReady,
        markSelectedManual,
        exportPending,
        exportSelected,
        setManualReviewFilter,
    };
}
