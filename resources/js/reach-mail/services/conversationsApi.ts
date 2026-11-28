import type {
    ReachMailAssignee,
    ReachMailConversationSummary,
    ReachMailCustomer,
    ReachMailEvent,
    ReachMailFolder,
    ReachMailPaginationMeta,
    ReachMailRouteMap,
} from '../types';
import { cleanEmailPreviewText, firstNonEmpty, formatMailTime, initialsFor, plainTextFromHtml } from '../utils';

export interface ConversationQueryParams {
    folder?: string;
    status?: string;
    unread?: boolean;
    search?: string;
    customer_id?: number | string | null;
    priority?: string;
    assigned_to?: number | string | null;
    page?: number;
    per_page?: number;
    sort?: string;
}

export interface ConversationsResponse {
    conversations: ReachMailConversationSummary[];
    meta: ReachMailPaginationMeta;
}

export interface ConversationFoldersResponse {
    folders: ReachMailFolder[];
    folderCounts: Record<string, number>;
}

interface ApiResponse<T> {
    data: T;
    meta?: {
        current_page?: number;
        last_page?: number;
        per_page?: number;
        total?: number;
        folder_counts?: Record<string, unknown>;
    };
    message?: string;
}

const DEFAULT_API_ROUTES = {
    conversations: '/api/admin/conversations',
    folders: '/api/admin/conversation-folders',
    send: '/api/admin/conversations/send',
    drafts: '/api/admin/conversations/drafts',
};

export const conversationApiRoutes = (routes: ReachMailRouteMap = {}): Required<Pick<ReachMailRouteMap, 'conversations' | 'folders' | 'send' | 'drafts'>> => ({
    conversations: routes.conversations || DEFAULT_API_ROUTES.conversations,
    folders: routes.folders || DEFAULT_API_ROUTES.folders,
    send: routes.send || DEFAULT_API_ROUTES.send,
    drafts: routes.drafts || DEFAULT_API_ROUTES.drafts,
});

const csrfToken = (): string => (
    document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content
    || document.querySelector<HTMLInputElement>('input[name="_token"]')?.value
    || ''
);

const buildUrl = (url: string, params: Record<string, unknown> = {}): string => {
    const target = new URL(url, window.location.origin);
    Object.entries(params).forEach(([key, value]) => {
        if (value === undefined || value === null || value === '' || value === false) {
            return;
        }

        target.searchParams.set(key, String(value));
    });

    return target.toString();
};

const requestJson = async <T>(
    url: string,
    options: {
        method?: string;
        body?: unknown;
        signal?: AbortSignal;
    } = {},
): Promise<T> => {
    const method = options.method || 'GET';
    const headers: Record<string, string> = {
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
    };
    const token = csrfToken();
    if (token) {
        headers['X-CSRF-TOKEN'] = token;
    }

    const axios = (window as unknown as { axios?: { request: (config: unknown) => Promise<{ data: T }> } }).axios;
    if (axios?.request) {
        try {
            const response = await axios.request({
                url,
                method,
                data: options.body,
                signal: options.signal,
                headers,
            });

            return response.data;
        } catch (error) {
            throw normalizeRequestError(error);
        }
    }

    if (!(options.body instanceof FormData)) {
        headers['Content-Type'] = 'application/json';
    }

    const response = await window.fetch(url, {
        method,
        signal: options.signal,
        credentials: 'same-origin',
        headers,
        body: method === 'GET'
            ? undefined
            : options.body instanceof FormData
                ? options.body
                : JSON.stringify(options.body || {}),
    });

    const payload = await response.json().catch(() => ({}));
    if (!response.ok) {
        throw new Error(String(payload?.message || `Request failed (${response.status}).`));
    }

    return payload as T;
};

const normalizeRequestError = (error: unknown): Error => {
    const maybe = error as {
        response?: { data?: { message?: string } };
        message?: string;
    };

    return new Error(String(maybe.response?.data?.message || maybe.message || 'Request failed.'));
};

export const fetchConversations = async (
    routes: ReachMailRouteMap,
    params: ConversationQueryParams,
    signal?: AbortSignal,
): Promise<ConversationsResponse> => {
    const api = conversationApiRoutes(routes);
    const payload = await requestJson<ApiResponse<unknown[]>>(buildUrl(api.conversations, {
        folder: params.folder || 'inbox',
        status: params.status || 'all',
        unread: params.unread ? '1' : undefined,
        search: params.search || undefined,
        customer_id: params.customer_id || undefined,
        priority: params.priority || undefined,
        assigned_to: params.assigned_to || undefined,
        page: params.page || 1,
        per_page: params.per_page || 25,
        sort: params.sort || 'newest',
    }), { signal });

    return {
        conversations: (payload.data || []).map(mapApiConversationSummary),
        meta: {
            currentPage: Number(payload.meta?.current_page || 1),
            lastPage: Number(payload.meta?.last_page || 1),
            perPage: Number(payload.meta?.per_page || params.per_page || 25),
            total: Number(payload.meta?.total || 0),
        },
    };
};

export const fetchConversation = async (
    routes: ReachMailRouteMap,
    id: string | number,
    signal?: AbortSignal,
): Promise<ReachMailConversationSummary> => {
    const api = conversationApiRoutes(routes);
    const payload = await requestJson<ApiResponse<unknown>>(buildUrl(`${api.conversations}/${id}`), { signal });

    return mapApiConversationDetail(payload.data);
};

export const fetchConversationFolders = async (
    routes: ReachMailRouteMap,
    signal?: AbortSignal,
): Promise<ConversationFoldersResponse> => {
    const api = conversationApiRoutes(routes);
    const payload = await requestJson<ApiResponse<unknown[]>>(api.folders, { signal });

    return {
        folders: (payload.data || []).map(mapApiFolder),
        folderCounts: normalizeFolderCounts(payload.meta?.folder_counts),
    };
};

export const sendReply = async (
    routes: ReachMailRouteMap,
    id: string | number,
    payload: {
        body: string;
        body_html?: string;
        internal_note?: boolean;
        attachments?: File[];
    },
): Promise<ReachMailConversationSummary> => {
    const api = conversationApiRoutes(routes);
    const response = await requestJson<ApiResponse<unknown>>(`${api.conversations}/${id}/reply`, {
        method: 'POST',
        body: payload,
    });

    return mapApiConversationDetail(response.data);
};

export const sendEmail = async (
    routes: ReachMailRouteMap,
    payload: Record<string, unknown>,
): Promise<ReachMailConversationSummary> => {
    const api = conversationApiRoutes(routes);
    const response = await requestJson<ApiResponse<unknown>>(api.send, {
        method: 'POST',
        body: payload,
    });

    return mapApiConversationDetail(response.data);
};

export const saveDraft = async (
    routes: ReachMailRouteMap,
    payload: Record<string, unknown>,
): Promise<ReachMailConversationSummary> => {
    const api = conversationApiRoutes(routes);
    const response = await requestJson<ApiResponse<unknown>>(api.drafts, {
        method: 'POST',
        body: payload,
    });

    return mapApiConversationDetail(response.data);
};

export const updateConversation = async (
    routes: ReachMailRouteMap,
    id: string | number,
    payload: Record<string, unknown>,
): Promise<ReachMailConversationSummary> => {
    const api = conversationApiRoutes(routes);
    const response = await requestJson<ApiResponse<unknown>>(`${api.conversations}/${id}`, {
        method: 'PATCH',
        body: payload,
    });

    return mapApiConversationDetail(response.data);
};

export const moveConversation = async (
    routes: ReachMailRouteMap,
    id: string | number,
    folder: string,
): Promise<ReachMailConversationSummary> => {
    const api = conversationApiRoutes(routes);
    const response = await requestJson<ApiResponse<unknown>>(`${api.conversations}/${id}/move`, {
        method: 'POST',
        body: { folder },
    });

    return mapApiConversationDetail(response.data);
};

export const markConversationRead = async (
    routes: ReachMailRouteMap,
    id: string | number,
    isRead = true,
): Promise<ReachMailConversationSummary> => {
    const api = conversationApiRoutes(routes);
    const response = await requestJson<ApiResponse<unknown>>(`${api.conversations}/${id}/read`, {
        method: 'POST',
        body: { is_read: isRead },
    });

    return mapApiConversationSummary(response.data);
};

export const starConversation = async (
    routes: ReachMailRouteMap,
    id: string | number,
    isStarred: boolean,
): Promise<ReachMailConversationSummary> => updateConversation(routes, id, { is_starred: isStarred });

export const deleteConversation = async (
    routes: ReachMailRouteMap,
    id: string | number,
): Promise<void> => {
    const api = conversationApiRoutes(routes);
    await requestJson<ApiResponse<unknown>>(`${api.conversations}/${id}`, { method: 'DELETE' });
};

export const restoreConversation = async (
    routes: ReachMailRouteMap,
    id: string | number,
): Promise<ReachMailConversationSummary> => {
    const api = conversationApiRoutes(routes);
    const response = await requestJson<ApiResponse<unknown>>(`${api.conversations}/${id}/restore`, {
        method: 'POST',
    });

    return mapApiConversationDetail(response.data);
};

export const forceDeleteConversation = async (
    routes: ReachMailRouteMap,
    id: string | number,
): Promise<void> => {
    const api = conversationApiRoutes(routes);
    await requestJson<ApiResponse<unknown>>(`${api.conversations}/${id}/force`, { method: 'DELETE' });
};

export const createFolder = async (
    routes: ReachMailRouteMap,
    payload: Record<string, unknown>,
): Promise<ReachMailFolder> => {
    const api = conversationApiRoutes(routes);
    const response = await requestJson<ApiResponse<unknown>>(api.folders, {
        method: 'POST',
        body: payload,
    });

    return mapApiFolder(response.data);
};

export const updateFolder = async (
    routes: ReachMailRouteMap,
    id: string | number,
    payload: Record<string, unknown>,
): Promise<ReachMailFolder> => {
    const api = conversationApiRoutes(routes);
    const response = await requestJson<ApiResponse<unknown>>(`${api.folders}/${id}`, {
        method: 'PATCH',
        body: payload,
    });

    return mapApiFolder(response.data);
};

export const deleteFolder = async (
    routes: ReachMailRouteMap,
    id: string | number,
): Promise<void> => {
    const api = conversationApiRoutes(routes);
    await requestJson<ApiResponse<unknown>>(`${api.folders}/${id}`, { method: 'DELETE' });
};

const mapApiFolder = (folder: unknown): ReachMailFolder => {
    const value = folder as Record<string, unknown>;

    return {
        id: Number(value.id),
        name: String(value.name || ''),
        type: String(value.type || 'custom'),
        color: value.color ? String(value.color) : null,
        count: Number(value.count || 0),
        description: value.description ? String(value.description) : null,
        rule: (value.rule || null) as Record<string, unknown> | null,
    };
};

const DEFAULT_FOLDER_COUNTS: Record<string, number> = {
    inbox: 0,
    starred: 0,
    sent: 0,
    drafts: 0,
    junk: 0,
    archive: 0,
    snoozed: 0,
    deleted: 0,
};

const normalizeFolderCounts = (counts: unknown): Record<string, number> => {
    if (!counts || typeof counts !== 'object') {
        return { ...DEFAULT_FOLDER_COUNTS };
    }

    return Object.entries(counts as Record<string, unknown>).reduce(
        (normalized, [key, value]) => ({
            ...normalized,
            [key]: Number(value || 0),
        }),
        { ...DEFAULT_FOLDER_COUNTS },
    );
};

const mapApiConversationSummary = (conversation: unknown): ReachMailConversationSummary => {
    const value = conversation as Record<string, unknown>;
    const customerName = stringValue(value.customer_name);
    const fromName = stringValue(value.from_name);
    const fromEmail = stringValue(value.from_email);
    const name = firstNonEmpty(customerName, fromName, fromEmail, stringValue(value.to_email), 'Unknown sender');
    const unread = value.is_read === false;
    const id = String(value.id || '');

    return {
        id,
        modelId: Number(value.id || 0),
        conversationId: stringValue(value.conversation_id),
        customer: customerName || name,
        customerId: value.customer_id === null || value.customer_id === undefined ? null : Number(value.customer_id),
        initials: stringValue(value.initials) || initialsFor(name),
        name,
        email: fromEmail,
        recipientEmail: stringValue(value.to_email),
        subject: stringValue(value.subject),
        preview: cleanEmailPreviewText(stringValue(value.preview)),
        time: formatMailTime(stringValue(value.last_message_at)),
        tag: stringValue(value.category),
        folder: stringValue(value.folder) || 'inbox',
        unread,
        unreadCount: unread ? 1 : 0,
        selected: false,
        starred: Boolean(value.is_starred),
        priority: stringValue(value.priority) || 'medium',
        status: stringValue(value.status) || 'open',
        timestamp: stringValue(value.last_message_at),
        lastMessageAt: stringValue(value.last_message_at),
        createdAt: stringValue(value.created_at),
        deletedAt: stringValue(value.deleted_at) || null,
        deletedFromFolder: stringValue(value.deleted_from_folder) || null,
        isDeleted: Boolean(value.deleted_at) || stringValue(value.folder) === 'deleted',
        messageCount: Number(value.message_count || 0),
        hasAttachments: Boolean(value.has_attachments),
        displayRoute: id ? `/api/admin/conversations/${id}` : null,
        assignee: mapAssignee(value.assigned_to),
        category: stringValue(value.category) || null,
    };
};

const mapApiConversationDetail = (conversation: unknown): ReachMailConversationSummary => {
    const value = conversation as Record<string, unknown>;
    const summary = mapApiConversationSummary(conversation);
    const customer = mapCustomer(value.customer);

    return {
        ...summary,
        customerSnapshot: customer,
        customer: customer?.name || summary.customer,
        slaDueAt: stringValue(value.sla_due_at),
        messages: Array.isArray(value.messages)
            ? value.messages.map((message) => {
                const item = message as Record<string, unknown>;
                return {
                    id: Number(item.id || 0),
                    direction: stringValue(item.direction),
                    senderName: stringValue(item.from_name) || stringValue(item.from_email),
                    senderEmail: stringValue(item.from_email),
                    toEmail: stringValue(item.to_email),
                    subject: stringValue(item.subject),
                    body: stringValue(item.body_text) || plainTextFromHtml(stringValue(item.body_html)),
                    htmlBody: stringValue(item.body_html),
                    timestamp: stringValue(item.sent_at || item.received_at),
                    attachments: Array.isArray(item.attachments)
                        ? item.attachments.map((attachment) => {
                            const file = attachment as Record<string, unknown>;
                            return {
                                id: Number(file.id || 0),
                                filename: stringValue(file.file_name),
                                mimeType: stringValue(file.mime_type),
                                size: Number(file.size || 0),
                                downloadUrl: stringValue(file.download_url),
                            };
                        })
                        : [],
                };
            })
            : [],
        events: Array.isArray(value.events)
            ? value.events.map((event) => {
                const item = event as Record<string, unknown>;
                return {
                    id: Number(item.id || 0),
                    type: stringValue(item.type),
                    label: stringValue(item.label),
                    description: stringValue(item.description),
                    createdAt: stringValue(item.created_at),
                };
            })
            : [],
    };
};

const mapAssignee = (assignee: unknown): ReachMailAssignee | null => {
    if (!assignee || typeof assignee !== 'object') {
        return null;
    }

    const value = assignee as Record<string, unknown>;
    return {
        id: Number(value.id || 0),
        name: stringValue(value.name),
        initials: stringValue(value.initials),
    };
};

const mapCustomer = (customer: unknown): ReachMailCustomer | null => {
    if (!customer || typeof customer !== 'object') {
        return null;
    }

    const value = customer as Record<string, unknown>;
    return {
        id: Number(value.id || 0),
        name: stringValue(value.name),
        status: stringValue(value.status),
        plan: stringValue(value.plan),
        membersCount: Number(value.members_count || 0),
        createdAt: stringValue(value.created_at),
    };
};

const stringValue = (value: unknown): string => (
    value === null || value === undefined ? '' : String(value)
);
