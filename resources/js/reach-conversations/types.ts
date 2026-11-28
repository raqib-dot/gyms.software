export type ConversationScope = 'admin' | 'gym';
export type ConversationFolder = 'inbox' | 'events';
export type MobileView = 'list' | 'thread';

export interface ConversationAddress {
    email: string;
    name?: string | null;
}

export interface ConversationAttachment {
    id: string;
    modelId?: number | string | null;
    filename: string;
    mimeType?: string | null;
    size?: number | null;
    disk?: string | null;
    path?: string | null;
    isInline?: boolean;
    downloadUrl?: string | null;
}

export interface ConversationMessage {
    id: string;
    modelId?: number | string | null;
    direction: string;
    kind: string;
    eventType?: string | null;
    senderName: string;
    senderEmail?: string | null;
    toAddresses: ConversationAddress[];
    replyToAddresses: ConversationAddress[];
    subject?: string | null;
    body: string;
    htmlBody?: string | null;
    timestamp?: string | null;
    attachments: ConversationAttachment[];
}

export interface ConversationSummary {
    id: string;
    modelId?: number | string | null;
    scope?: string;
    name: string;
    email?: string | null;
    recipientEmail?: string | null;
    subject: string;
    preview: string;
    unreadCount: number;
    hasEvents: boolean;
    isOpen: boolean;
    timestamp?: string | null;
    lastMessageAt?: string | null;
    lastEventAt?: string | null;
    lastInboundAt?: string | null;
    displayRoute?: string | null;
    messages?: ConversationMessage[];
}

export interface ConversationRoutes {
    index?: string | null;
    show?: string | null;
    reply?: string | null;
    attachment?: string | null;
}

export interface WorkspacePayload {
    scope: ConversationScope;
    folder: ConversationFolder;
    search: string;
    selectedConversationId?: string | null;
    replySubject?: string | null;
    replyFromEmail?: string | null;
    showAdminColumns: boolean;
    routes: ConversationRoutes;
    conversations: ConversationSummary[];
    selectedConversation?: ConversationSummary | null;
}
