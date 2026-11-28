export type ReachMailMode = 'inbox' | 'sent' | 'junk' | 'compose';

export interface ReachMailRouteMap {
    [key: string]: string | null | undefined;
}

export interface ReachMailConversationSummary {
    id: string;
    modelId?: number;
    conversationId?: string;
    customer?: string;
    customerId?: number | null;
    initials?: string;
    name?: string;
    email?: string;
    recipientEmail?: string;
    subject?: string;
    preview?: string;
    time?: string;
    tag?: string;
    folder?: string;
    unread?: boolean;
    selected?: boolean;
    starred?: boolean;
    priority?: string;
    status?: string;
    sample?: boolean;
    unreadCount?: number;
    timestamp?: string | null;
    lastMessageAt?: string | null;
    createdAt?: string | null;
    deletedAt?: string | null;
    deletedFromFolder?: string | null;
    isDeleted?: boolean;
    messageCount?: number;
    hasAttachments?: boolean;
    displayRoute?: string | null;
    messages?: ReachMailMessage[];
    events?: ReachMailEvent[];
    assignee?: ReachMailAssignee | null;
    category?: string | null;
    slaDueAt?: string | null;
    customerSnapshot?: ReachMailCustomer | null;
}

export interface ReachMailMessage {
    id: string | number;
    direction?: string;
    senderName?: string;
    senderEmail?: string | null;
    toEmail?: string | null;
    subject?: string;
    body?: string;
    htmlBody?: string | null;
    timestamp?: string | null;
    attachments?: ReachMailAttachment[];
}

export interface ReachMailAttachment {
    id: string | number;
    filename: string;
    size?: number | null;
    mimeType?: string | null;
    downloadUrl?: string | null;
}

export interface ReachMailAssignee {
    id: number;
    name: string;
    initials?: string;
}

export interface ReachMailCustomer {
    id: number;
    name: string;
    status?: string;
    plan?: string;
    membersCount?: number;
    createdAt?: string | null;
}

export interface ReachMailEvent {
    id: string | number;
    type: string;
    label: string;
    description?: string | null;
    createdAt?: string | null;
}

export interface ReachMailFolder {
    id: number;
    name: string;
    type: string;
    color?: string | null;
    count: number;
    description?: string | null;
    rule?: Record<string, unknown> | null;
}

export interface ReachMailPaginationMeta {
    currentPage: number;
    lastPage: number;
    perPage: number;
    total: number;
}

export interface ReachMailTemplate {
    id: string;
    name: string;
    subject: string;
    body: string;
}

export interface ReachMailRecipient {
    id: number;
    name: string;
    email: string;
    role?: string;
}

export interface ReachMailComposePayload {
    routes: ReachMailRouteMap;
    templates: ReachMailTemplate[];
    old: {
        subject: string;
        body: string;
        recipientIds: number[];
    };
    settings: ReachMailRouteMap;
}

export interface ReachMailWorkspacePayload {
    mode: ReachMailMode;
    scope: string;
    routes: ReachMailRouteMap;
    api?: ReachMailRouteMap;
    conversation: {
        folder?: string;
        search?: string;
        routes: ReachMailRouteMap;
        conversations: ReachMailConversationSummary[];
        selectedConversation?: ReachMailConversationSummary | null;
        selectedConversationId?: string | null;
        replySubject?: string | null;
        replyFromEmail?: string | null;
    };
    compose: ReachMailComposePayload;
    csrfToken?: string;
}
