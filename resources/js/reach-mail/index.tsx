import React from 'react';
import { createRoot } from 'react-dom/client';
import { ReachMailWorkspace } from './ReachMailWorkspace';
import type { ReachMailWorkspacePayload } from './types';

const fallbackPayload: ReachMailWorkspacePayload = {
    mode: 'inbox',
    scope: 'admin',
    routes: {},
    api: {
        conversations: '/api/admin/conversations',
        folders: '/api/admin/conversation-folders',
        send: '/api/admin/conversations/send',
        drafts: '/api/admin/conversations/drafts',
    },
    conversation: {
        conversations: [],
        routes: {},
    },
    compose: {
        routes: {},
        templates: [],
        old: {
            subject: '',
            body: '',
            recipientIds: [],
        },
        settings: {},
    },
};

const readPayload = (): ReachMailWorkspacePayload => {
    const payloadNode = document.getElementById('reach-mail-payload');
    if (!payloadNode) {
        return fallbackPayload;
    }

    try {
        return {
            ...fallbackPayload,
            ...JSON.parse(payloadNode.textContent || '{}'),
        };
    } catch (error) {
        console.error('Unable to parse reach mail payload', error);
        return fallbackPayload;
    }
};

export const mountReachMailWorkspace = (mountNode: HTMLElement): void => {
    createRoot(mountNode).render(
        <React.StrictMode>
            <ReachMailWorkspace initialPayload={readPayload()} />
        </React.StrictMode>,
    );
};
