import type {
    ConversationAddress,
    ConversationFolder,
    ConversationMessage,
    ConversationSummary,
    WorkspacePayload,
} from './types';

const longDateFormatter = new Intl.DateTimeFormat('en-GB', {
    dateStyle: 'medium',
    timeStyle: 'short',
});

const compactDateFormatter = new Intl.DateTimeFormat('en-GB', {
    month: 'short',
    day: 'numeric',
});

const relativeFormatter = new Intl.RelativeTimeFormat('en', {
    numeric: 'auto',
});

export const cn = (...classes: Array<string | false | null | undefined>): string => (
    classes.filter(Boolean).join(' ')
);

export const normalizeFolder = (value: unknown): ConversationFolder => (
    value === 'events' ? 'events' : 'inbox'
);

export const normalizeMessages = (messages: unknown): ConversationMessage[] => {
    if (!Array.isArray(messages)) {
        return [];
    }

    return messages.map((message, index) => ({
        id: String(message?.id ?? `message-${index}`),
        modelId: message?.modelId ?? null,
        direction: String(message?.direction ?? ''),
        kind: String(message?.kind ?? 'message'),
        eventType: message?.eventType ?? null,
        senderName: String(message?.senderName ?? 'Unknown sender'),
        senderEmail: message?.senderEmail ?? null,
        toAddresses: Array.isArray(message?.toAddresses) ? message.toAddresses
            .map((address) => normalizeAddress(address))
            .filter(Boolean) as ConversationAddress[] : [],
        replyToAddresses: Array.isArray(message?.replyToAddresses) ? message.replyToAddresses
            .map((address) => normalizeAddress(address))
            .filter(Boolean) as ConversationAddress[] : [],
        subject: message?.subject ?? null,
        body: String(message?.body ?? ''),
        htmlBody: message?.htmlBody ?? null,
        timestamp: message?.timestamp ?? null,
        attachments: Array.isArray(message?.attachments) ? message.attachments.map((attachment, attachmentIndex) => ({
            id: String(attachment?.id ?? `attachment-${attachmentIndex}`),
            modelId: attachment?.modelId ?? null,
            filename: String(attachment?.filename ?? 'Attachment'),
            mimeType: attachment?.mimeType ?? null,
            size: Number.isFinite(Number(attachment?.size)) ? Number(attachment.size) : null,
            disk: attachment?.disk ?? null,
            path: attachment?.path ?? null,
            isInline: Boolean(attachment?.isInline),
            downloadUrl: attachment?.downloadUrl ?? null,
        })) : [],
    }));
};

const normalizeAddress = (address: unknown): ConversationAddress | null => {
    if (typeof address !== 'object' || address === null) {
        return null;
    }

    const candidate = address as Record<string, unknown>;
    const email = String(candidate.email ?? '').trim();
    if (email === '') {
        return null;
    }

    const name = String(candidate.name ?? '').trim();

    return {
        email,
        name: name === '' ? null : name,
    };
};

export const normalizeConversation = (conversation: unknown, index = 0): ConversationSummary => ({
    id: String(conversation?.id ?? `conversation-${index}`),
    modelId: conversation?.modelId ?? null,
    scope: conversation?.scope ?? '',
    name: String(conversation?.name ?? 'Unknown sender'),
    email: conversation?.email ?? null,
    recipientEmail: conversation?.recipientEmail ?? null,
    subject: String(conversation?.subject ?? ''),
    preview: String(conversation?.preview ?? ''),
    unreadCount: Number(conversation?.unreadCount ?? 0),
    hasEvents: Boolean(conversation?.hasEvents),
    isOpen: Boolean(conversation?.isOpen),
    timestamp: conversation?.timestamp ?? null,
    lastMessageAt: conversation?.lastMessageAt ?? null,
    lastEventAt: conversation?.lastEventAt ?? null,
    lastInboundAt: conversation?.lastInboundAt ?? null,
    displayRoute: conversation?.displayRoute ?? null,
    messages: normalizeMessages(conversation?.messages),
});

export const parseWorkspacePayload = (rawPayload: unknown): WorkspacePayload => {
    const payload = typeof rawPayload === 'object' && rawPayload !== null ? rawPayload as Record<string, unknown> : {};
    const routes = typeof payload.routes === 'object' && payload.routes !== null
        ? payload.routes as Record<string, unknown>
        : {};

    return {
        scope: payload.scope === 'admin' ? 'admin' : 'gym',
        folder: normalizeFolder(payload.folder),
        search: String(payload.search ?? ''),
        selectedConversationId: payload.selectedConversationId ? String(payload.selectedConversationId) : null,
        replySubject: payload.replySubject ? String(payload.replySubject) : null,
        showAdminColumns: Boolean(payload.showAdminColumns),
        routes: {
            index: routes.index ? String(routes.index) : null,
            show: routes.show ? String(routes.show) : null,
            reply: routes.reply ? String(routes.reply) : null,
            attachment: routes.attachment ? String(routes.attachment) : null,
        },
        conversations: Array.isArray(payload.conversations)
            ? payload.conversations.map((conversation, index) => normalizeConversation(conversation, index))
            : [],
        selectedConversation: payload.selectedConversation
            ? normalizeConversation(payload.selectedConversation, -1)
            : null,
    };
};

export const extractWorkspacePayloadFromHtml = (html: string): WorkspacePayload | null => {
    if (typeof window === 'undefined' || html.trim() === '') {
        return null;
    }

    const documentFragment = new DOMParser().parseFromString(html, 'text/html');
    const payloadNode = documentFragment.getElementById('reach-conversations-payload');
    if (!payloadNode?.textContent) {
        return null;
    }

    try {
        return parseWorkspacePayload(JSON.parse(payloadNode.textContent));
    } catch (error) {
        return null;
    }
};

export const filterConversations = (
    conversations: ConversationSummary[],
    query: string,
): ConversationSummary[] => {
    const normalizedQuery = query.trim().toLowerCase();
    if (normalizedQuery === '') {
        return conversations;
    }

    return conversations.filter((conversation) => (
        conversation.name.toLowerCase().includes(normalizedQuery)
        || conversation.email?.toLowerCase().includes(normalizedQuery)
        || conversation.subject.toLowerCase().includes(normalizedQuery)
        || conversation.preview.toLowerCase().includes(normalizedQuery)
        || conversation.recipientEmail?.toLowerCase().includes(normalizedQuery)
    ));
};

export const getConversationSnippet = (conversation: ConversationSummary): string => {
    const preview = conversation.preview.trim();
    if (preview !== '') {
        return preview;
    }

    if (conversation.messages && conversation.messages.length > 0) {
        return conversation.messages[conversation.messages.length - 1]?.body ?? '';
    }

    return 'No message preview available yet.';
};

export const formatRelativeTimestamp = (value?: string | null): string => {
    if (!value) {
        return '';
    }

    const date = new Date(value);
    if (Number.isNaN(date.getTime())) {
        return '';
    }

    const diffMs = date.getTime() - Date.now();
    const diffMinutes = Math.round(diffMs / 60000);
    const absMinutes = Math.abs(diffMinutes);

    if (absMinutes < 60) {
        return relativeFormatter.format(diffMinutes, 'minute');
    }

    const diffHours = Math.round(diffMinutes / 60);
    if (Math.abs(diffHours) < 24) {
        return relativeFormatter.format(diffHours, 'hour');
    }

    const diffDays = Math.round(diffHours / 24);
    if (Math.abs(diffDays) < 7) {
        return relativeFormatter.format(diffDays, 'day');
    }

    return compactDateFormatter.format(date);
};

export const formatLongTimestamp = (value?: string | null): string => {
    if (!value) {
        return '';
    }

    const date = new Date(value);
    if (Number.isNaN(date.getTime())) {
        return '';
    }

    return longDateFormatter.format(date);
};

export const getInitials = (label: string): string => (
    label
        .split(/\s+/)
        .filter(Boolean)
        .slice(0, 2)
        .map((part) => part.charAt(0).toUpperCase())
        .join('') || 'NA'
);

export const formatFileSize = (bytes?: number | null): string => {
    const normalizedBytes = Number(bytes);
    if (!Number.isFinite(normalizedBytes) || normalizedBytes <= 0) {
        return 'Attachment';
    }

    const units = ['B', 'KB', 'MB', 'GB'];
    let unitIndex = 0;
    let value = normalizedBytes;

    while (value >= 1024 && unitIndex < units.length - 1) {
        value /= 1024;
        unitIndex += 1;
    }

    return `${value.toFixed(unitIndex === 0 ? 0 : 1)} ${units[unitIndex]}`;
};

export const formatAddress = (address?: ConversationAddress | null): string => {
    if (!address) {
        return 'Not available';
    }

    if (address.name && address.name.trim() !== '') {
        return `${address.name} <${address.email}>`;
    }

    return address.email;
};

export const formatAddressList = (addresses: ConversationAddress[] = []): string => {
    if (addresses.length === 0) {
        return 'Not available';
    }

    return addresses.map((address) => formatAddress(address)).join(', ');
};

export const buildWorkspaceUrl = (
    baseUrl?: string | null,
    query: Record<string, string | null | undefined> = {},
): string | null => {
    if (!baseUrl) {
        return null;
    }

    const target = new URL(baseUrl, window.location.origin);
    Object.entries(query).forEach(([key, value]) => {
        if (value === undefined || value === null || value === '') {
            target.searchParams.delete(key);
            return;
        }

        target.searchParams.set(key, value);
    });

    return target.toString();
};
