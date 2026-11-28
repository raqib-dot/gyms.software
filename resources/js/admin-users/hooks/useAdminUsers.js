import { useCallback, useEffect, useMemo, useRef, useState, useTransition } from 'react';
import {
    bulkAdminUserAction,
    createAdminUser,
    deleteAdminUser,
    downloadAdminUsersExport,
    fetchAdminUser,
    fetchAdminUsers,
    resolveAdminUsersApi,
    restoreAdminUser,
    syncAdminUsersUrl,
    updateAdminUser,
} from '../services/adminUsersApi';

const emptyPayload = {
    meta: { title: 'All Users', subtitle: 'Manage control-plane users, gym owners, staff accounts, and soft-deleted records.' },
    routes: {},
    api: {},
    filters: {},
    filterOptions: {},
    users: [],
    metrics: { total_users: 0, active_users: 0, gym_owners: 0, soft_deleted_users: 0 },
    roleDistribution: [],
    recentActivity: [],
    pagination: { current_page: 1, per_page: 10, total: 0, last_page: 1, from: 0, to: 0 },
};

const toNumber = (value, fallback = 0) => {
    const number = Number(value);
    return Number.isFinite(number) ? number : fallback;
};

const asArray = (value) => (Array.isArray(value) ? value : []);

const metricArrayToObject = (metrics = []) => {
    const byId = Object.fromEntries(asArray(metrics).map((metric) => [
        metric.id,
        toNumber(String(metric.value ?? 0).replaceAll(',', '')),
    ]));

    return {
        total_users: byId.totalUsers ?? 0,
        active_users: byId.activeUsers ?? 0,
        gym_owners: byId.gymOwners ?? 0,
        soft_deleted_users: byId.softDeletedUsers ?? 0,
    };
};

const normalizeFilters = (filters = {}) => ({
    search: filters.search ?? '',
    role: filters.role ?? '',
    gym_id: filters.gym_id ?? '',
    status: filters.status === 'deleted' ? 'soft_deleted' : (filters.status ?? ''),
    sort: filters.sort ?? 'recently_active',
    direction: filters.direction ?? 'desc',
    page: toNumber(filters.page, 1),
    per_page: toNumber(filters.per_page ?? filters.perPage, 10),
    include_trashed: filters.include_trashed ?? 1,
});

const normalizeUser = (user = {}) => {
    const role = typeof user.role === 'object' ? user.role : { key: user.role, label: user.role_label, tone: user.role };
    const status = typeof user.status === 'object' ? user.status : { key: user.status, label: user.status_label, tone: user.status };

    return {
        id: user.id,
        name: user.name || user.email || 'Unnamed User',
        email: user.email || '',
        role: role.key ?? user.role,
        role_label: role.label ?? user.role_label ?? 'Member',
        role_tone: role.tone ?? user.role_tone,
        gym: user.gym,
        gym_id: user.gym_id ?? user.gym?.id ?? '',
        status: status.key ?? user.status ?? 'inactive',
        status_label: status.label ?? user.status_label ?? 'Inactive',
        last_active_at: user.last_active_at ?? user.lastActive?.iso ?? null,
        last_active_label: user.last_active_label ?? user.lastActive?.label ?? 'Never',
        created_at: user.created_at ?? null,
        created_label: user.created_label ?? user.joined ?? '',
        deleted_at: user.deleted_at ?? null,
        avatar_url: user.avatar_url ?? null,
        initials: user.initials ?? 'U',
        can_view: user.can_view ?? Boolean(user.actions?.view),
        can_edit: user.can_edit ?? Boolean(user.actions?.edit),
        can_soft_delete: user.can_soft_delete ?? (!user.deleted && Boolean(user.actions?.edit)),
        can_restore: user.can_restore ?? Boolean(user.deleted),
        can_impersonate: user.can_impersonate ?? false,
        is_self: user.is_self ?? false,
        actions: user.actions ?? {},
    };
};

const normalizeFilterOptions = (payload = {}) => {
    const options = payload.filter_options ?? payload.filterOptions ?? payload.filters ?? {};

    return {
        roles: options.roles ?? payload.filterOptions?.roles ?? [],
        gyms: asArray(options.gyms ?? payload.filterOptions?.gyms).map((gym) => ({
            value: String(gym.value ?? gym.id ?? ''),
            label: gym.label ?? gym.name ?? '',
            id: gym.id ?? gym.value,
            name: gym.name ?? gym.label,
        })),
        statuses: options.statuses ?? payload.filterOptions?.statuses ?? [],
        sorts: options.sorts ?? payload.filterOptions?.sorts ?? [],
        rowsPerPage: options.rows_per_page ?? options.rowsPerPage ?? [10, 25, 50, 100],
    };
};

const normalizeRoleDistribution = (payload = {}) => (
    asArray(payload.role_distribution ?? payload.roleDistribution).map((item) => ({
        role: item.role ?? item.id,
        label: item.label,
        count: toNumber(item.count ?? item.value),
        percentage: toNumber(item.percentage ?? item.percent),
        percentLabel: item.percentLabel ?? `${toNumber(item.percentage ?? item.percent).toFixed(1)}%`,
        tone: item.tone ?? item.role,
    }))
);

const normalizePagination = (payload = {}) => {
    const pagination = payload.meta?.current_page ? payload.meta : (payload.pagination ?? {});

    return {
        current_page: toNumber(pagination.current_page ?? pagination.currentPage, 1),
        per_page: toNumber(pagination.per_page ?? pagination.perPage, 10),
        total: toNumber(pagination.total ?? payload.table?.total, 0),
        last_page: toNumber(pagination.last_page ?? pagination.lastPage, 1),
        from: toNumber(pagination.from ?? payload.table?.from, 0),
        to: toNumber(pagination.to ?? payload.table?.to, 0),
    };
};

const normalizePayload = (payload = {}) => {
    const metrics = Array.isArray(payload.metrics) ? metricArrayToObject(payload.metrics) : {
        ...emptyPayload.metrics,
        ...(payload.metrics ?? {}),
    };

    return {
        ...emptyPayload,
        meta: { ...emptyPayload.meta, ...(payload.meta ?? {}) },
        routes: { ...(payload.routes ?? {}) },
        api: resolveAdminUsersApi(payload.api),
        filters: normalizeFilters(payload.filters),
        filterOptions: normalizeFilterOptions(payload),
        users: asArray(payload.data ?? payload.table?.rows).map(normalizeUser),
        metrics,
        roleDistribution: normalizeRoleDistribution(payload),
        recentActivity: asArray(payload.recent_activity ?? payload.recentActivity),
        pagination: normalizePagination(payload),
    };
};

export const showAdminUsersToast = (message, tone = 'success') => {
    const container = document.getElementById('toast-container') || document.body;
    const toast = document.createElement('div');
    toast.className = `aus-toast is-${tone}`;
    toast.setAttribute('role', tone === 'error' ? 'alert' : 'status');
    toast.textContent = message;
    container.appendChild(toast);
    window.setTimeout(() => toast.classList.add('is-visible'), 10);
    window.setTimeout(() => toast.remove(), 4200);
};

export function useAdminUsers(initialPayload) {
    const initial = useMemo(() => normalizePayload(initialPayload), [initialPayload]);
    const [data, setData] = useState(initial);
    const [filters, setFilters] = useState(initial.filters);
    const [selectedIds, setSelectedIds] = useState(() => new Set());
    const [error, setError] = useState(null);
    const [isLoading, setIsLoading] = useState(false);
    const [actionLoading, setActionLoading] = useState({});
    const [activeUser, setActiveUser] = useState(null);
    const [isUserLoading, setIsUserLoading] = useState(false);
    const [userError, setUserError] = useState(null);
    const [isPending, startTransition] = useTransition();
    const abortRef = useRef(null);
    const searchTimerRef = useRef(null);
    const userRequestRef = useRef(0);
    const api = useMemo(() => resolveAdminUsersApi(data.api), [data.api]);

    const refresh = useCallback(async (nextFilters = filters, { keepSelection = false } = {}) => {
        abortRef.current?.abort();
        const controller = new AbortController();
        abortRef.current = controller;
        setError(null);
        setIsLoading(true);

        try {
            const payload = await fetchAdminUsers(api, nextFilters, controller.signal);
            const normalized = normalizePayload({
                ...payload,
                routes: data.routes,
                api,
                filters: nextFilters,
            });
            startTransition(() => {
                setData((current) => ({ ...current, ...normalized, routes: current.routes, api }));
                setFilters(normalized.filters);
                if (!keepSelection) {
                    setSelectedIds(new Set());
                }
            });
            syncAdminUsersUrl(data.routes.index ?? window.location.pathname, normalized.filters);
        } catch (requestError) {
            if (!['AbortError', 'CanceledError'].includes(requestError?.name)) {
                setError(requestError);
            }
        } finally {
            setIsLoading(false);
        }
    }, [api, data.routes, filters]);

    const updateFilters = useCallback((patch, options = {}) => {
        const nextFilters = normalizeFilters({
            ...filters,
            ...patch,
            page: patch.page ?? 1,
        });

        setFilters(nextFilters);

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

    const toggleUser = useCallback((userId) => {
        setSelectedIds((current) => {
            const next = new Set(current);
            if (next.has(userId)) {
                next.delete(userId);
            } else {
                next.add(userId);
            }
            return next;
        });
    }, []);

    const toggleAllUsers = useCallback((checked) => {
        setSelectedIds(checked ? new Set(data.users.map((user) => user.id)) : new Set());
    }, [data.users]);

    const loadUser = useCallback(async (user, mode = 'view') => {
        const requestId = userRequestRef.current + 1;
        userRequestRef.current = requestId;
        setActiveUser({ mode, user });
        setUserError(null);
        setIsUserLoading(true);

        try {
            const detail = await fetchAdminUser(api, user.id);
            if (userRequestRef.current === requestId) {
                setActiveUser({ mode, user: normalizeUser(detail.user ?? detail) });
            }
        } catch (requestError) {
            if (userRequestRef.current === requestId) {
                setUserError(requestError);
            }
        } finally {
            if (userRequestRef.current === requestId) {
                setIsUserLoading(false);
            }
        }
    }, [api]);

    const closeUser = useCallback(() => {
        userRequestRef.current += 1;
        setActiveUser(null);
        setUserError(null);
        setIsUserLoading(false);
    }, []);

    const createUser = useCallback(async (payload) => (
        withActionLoading('create', async () => {
            const result = await createAdminUser(api, payload);
            // The server says whether the set-password email went out.
            showAdminUsersToast(
                result?.message || 'User created.',
                payload?.send_invite && result?.invite_sent === false ? 'error' : 'success',
            );
            closeUser();
            await refresh({ ...filters, page: 1 });
        })
    ), [api, closeUser, filters, refresh, withActionLoading]);

    const updateUser = useCallback(async (userId, payload) => (
        withActionLoading(`${userId}:update`, async () => {
            await updateAdminUser(api, userId, payload);
            showAdminUsersToast('User updated.');
            closeUser();
            await refresh(filters);
        })
    ), [api, closeUser, filters, refresh, withActionLoading]);

    const softDeleteUser = useCallback(async (user) => (
        withActionLoading(`${user.id}:delete`, async () => {
            await deleteAdminUser(api, user.id);
            showAdminUsersToast('User soft deleted.');
            await refresh(filters);
        })
    ), [api, filters, refresh, withActionLoading]);

    const restoreUser = useCallback(async (user) => (
        withActionLoading(`${user.id}:restore`, async () => {
            const result = await restoreAdminUser(api, user.id);
            showAdminUsersToast(result?.message || 'User restored.');
            await refresh(filters);
        })
    ), [api, filters, refresh, withActionLoading]);

    const bulkAction = useCallback(async (payload) => {
        const ids = payload.ids ?? [...selectedIds];
        if (ids.length === 0) {
            showAdminUsersToast('Select users first.', 'error');
            return;
        }

        await withActionLoading(`bulk:${payload.action}`, async () => {
            const result = await bulkAdminUserAction(api, { ...payload, ids });
            // The server skips users it must not touch and says why in the
            // message. A green toast for those read as if every one was done.
            const someNotDone = result.updated_count === 0 || result.skipped_count > 0;
            showAdminUsersToast(result.message || 'Bulk action completed.', someNotDone ? 'error' : 'success');
            await refresh(filters);
        });
    }, [api, filters, refresh, selectedIds, withActionLoading]);

    const exportUsers = useCallback(async (override = {}) => (
        withActionLoading('export', async () => {
            await downloadAdminUsersExport(api, { ...filters, ...override });
            showAdminUsersToast('Export downloaded.');
        })
    ), [api, filters, withActionLoading]);

    useEffect(() => {
        void refresh(filters, { keepSelection: true });

        return () => {
            abortRef.current?.abort();
            window.clearTimeout(searchTimerRef.current);
        };
    // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    return {
        data,
        filters,
        selectedIds,
        error,
        isLoading: isLoading || isPending,
        isRefetching: isLoading && data.users.length > 0,
        actionLoading,
        activeUser,
        isUserLoading,
        userError,
        updateFilters,
        refresh: () => refresh(filters),
        goToPage: (page) => updateFilters({ page }),
        setRowsPerPage: (perPage) => updateFilters({ per_page: perPage, page: 1 }),
        toggleUser,
        toggleAllUsers,
        clearSelection: () => setSelectedIds(new Set()),
        loadUser,
        closeUser,
        setActiveUser,
        createUser,
        updateUser,
        softDeleteUser,
        restoreUser,
        bulkAction,
        exportUsers,
    };
}
