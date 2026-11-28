import { useCallback, useEffect, useMemo, useRef, useState, useTransition } from 'react';
import {
    bulkUpdateSupportTickets,
    createSupportTicket,
    fetchSupportCentre,
    fetchTicketDetail,
    resolveSupportApi,
    syncSupportUrl,
} from '../services/supportCentreApi';

const emptyPayload = {
    meta: {},
    routes: {},
    api: {},
    filters: {},
    filterOptions: {},
    kpis: [],
    tickets: [],
    pagination: {},
    needsAttention: [],
    performance: {},
    recentActivity: [],
    knowledgeBaseTools: [],
    aiAssist: {},
    permissions: {},
};

const normalizeFilters = (filters = {}) => ({
    search: filters.search ?? '',
    status: filters.status ?? '',
    priority: filters.priority ?? '',
    assignee: filters.assignee ?? '',
    productArea: filters.productArea ?? filters.product_area ?? '',
    from: filters.from ?? '',
    to: filters.to ?? '',
    page: Number(filters.page ?? 1),
    perPage: Number(filters.perPage ?? filters.per_page ?? 10),
});

const normalizePayload = (payload = {}) => ({
    ...emptyPayload,
    ...payload,
    meta: { ...emptyPayload.meta, ...(payload.meta ?? {}) },
    routes: { ...emptyPayload.routes, ...(payload.routes ?? {}) },
    api: resolveSupportApi(payload.api),
    filters: normalizeFilters(payload.filters),
    filterOptions: {
        statuses: [],
        priorities: [],
        assignees: [],
        productAreas: payload.filterOptions?.productAreas ?? payload.filterOptions?.product_areas ?? [],
        gyms: [],
        rowsPerPage: [5, 10, 25, 50],
        ...(payload.filterOptions ?? payload.options ?? {}),
    },
    kpis: Array.isArray(payload.kpis) ? payload.kpis : (payload.metrics ?? []),
    tickets: Array.isArray(payload.tickets) ? payload.tickets : [],
    pagination: {
        from: 0,
        to: 0,
        total: 0,
        currentPage: payload.pagination?.currentPage ?? payload.pagination?.current_page ?? 1,
        lastPage: payload.pagination?.lastPage ?? payload.pagination?.last_page ?? 1,
        perPage: payload.pagination?.perPage ?? payload.pagination?.per_page ?? 10,
        ...(payload.pagination ?? {}),
    },
    needsAttention: payload.needsAttention ?? payload.needs_attention ?? [],
    performance: payload.performance ?? {},
    recentActivity: payload.recentActivity ?? payload.latest_replies ?? [],
    knowledgeBaseTools: payload.knowledgeBaseTools ?? payload.tools ?? [],
    aiAssist: payload.aiAssist ?? {},
    permissions: payload.permissions ?? {},
});

export function useSupportCentre(initialPayload) {
    const initial = useMemo(() => normalizePayload(initialPayload), [initialPayload]);
    const [data, setData] = useState(initial);
    const [filters, setFilters] = useState(initial.filters);
    const [selectedIds, setSelectedIds] = useState(() => new Set());
    const [error, setError] = useState(null);
    const [isLoading, setIsLoading] = useState(false);
    const [isTicketLoading, setIsTicketLoading] = useState(false);
    const [ticketError, setTicketError] = useState(null);
    const [activeTicketDetail, setActiveTicketDetail] = useState(null);
    const [isPending, startTransition] = useTransition();
    const api = useMemo(() => resolveSupportApi(data.api), [data.api]);
    const abortRef = useRef(null);
    const ticketRequestRef = useRef(0);

    const applyPayload = useCallback((payload) => {
        const normalized = normalizePayload(payload);
        startTransition(() => {
            setData(normalized);
            setFilters(normalized.filters);
            setSelectedIds(new Set());
        });
        syncSupportUrl(normalized.routes.index ?? window.location.pathname, normalized.filters);
    }, []);

    const refresh = useCallback(async (nextFilters = filters) => {
        abortRef.current?.abort();
        const controller = new AbortController();
        abortRef.current = controller;

        setError(null);
        setIsLoading(true);

        try {
            const payload = await fetchSupportCentre(api, {
                ...nextFilters,
                product_area: nextFilters.productArea,
                per_page: nextFilters.perPage,
            }, controller.signal);
            applyPayload(payload);
        } catch (requestError) {
            if (requestError?.name !== 'AbortError' && requestError?.name !== 'CanceledError') {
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

    const goToPage = useCallback((page) => {
        updateFilters({ page });
    }, [updateFilters]);

    const setRowsPerPage = useCallback((perPage) => {
        updateFilters({ perPage, page: 1 });
    }, [updateFilters]);

    const toggleTicket = useCallback((ticketId) => {
        setSelectedIds((current) => {
            const next = new Set(current);
            if (next.has(ticketId)) {
                next.delete(ticketId);
            } else {
                next.add(ticketId);
            }
            return next;
        });
    }, []);

    const toggleAllTickets = useCallback((checked) => {
        setSelectedIds(checked ? new Set(data.tickets.map((ticket) => ticket.id)) : new Set());
    }, [data.tickets]);

    const openTicket = useCallback(async (ticket) => {
        const requestId = ticketRequestRef.current + 1;
        ticketRequestRef.current = requestId;
        setActiveTicketDetail({ ticket, messages: [] });
        setTicketError(null);
        setIsTicketLoading(true);

        try {
            const detail = await fetchTicketDetail(ticket);
            if (ticketRequestRef.current === requestId) {
                setActiveTicketDetail(detail);
            }
        } catch (requestError) {
            if (ticketRequestRef.current === requestId) {
                setTicketError(requestError);
            }
        } finally {
            if (ticketRequestRef.current === requestId) {
                setIsTicketLoading(false);
            }
        }
    }, []);

    const closeTicket = useCallback(() => {
        ticketRequestRef.current += 1;
        setActiveTicketDetail(null);
        setTicketError(null);
        setIsTicketLoading(false);
    }, []);

    const createTicket = useCallback(async (payload) => {
        await createSupportTicket(api, payload);
        await refresh({ ...filters, page: 1 });
    }, [api, filters, refresh]);

    const bulkUpdate = useCallback(async (payload, overrideIds = null) => {
        const ticketIds = overrideIds ?? [...selectedIds];
        if (ticketIds.length === 0) {
            return;
        }

        await bulkUpdateSupportTickets(api, {
            ticket_ids: ticketIds,
            ...payload,
        });
        await refresh(filters);
    }, [api, filters, refresh, selectedIds]);

    useEffect(() => () => abortRef.current?.abort(), []);

    return {
        data,
        filters,
        selectedIds,
        error,
        isLoading: isLoading || isPending,
        isRefetching: isLoading && data.tickets.length > 0,
        activeTicketDetail,
        isTicketLoading,
        ticketError,
        updateFilters,
        goToPage,
        setRowsPerPage,
        refresh: () => refresh(filters),
        toggleTicket,
        toggleAllTickets,
        clearSelection: () => setSelectedIds(new Set()),
        openTicket,
        closeTicket,
        createTicket,
        bulkUpdate,
    };
}
