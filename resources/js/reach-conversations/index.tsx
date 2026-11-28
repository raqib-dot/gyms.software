import React from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { ConversationsWorkspace } from './workspace';
import { parseWorkspacePayload } from './utils';

type MountableNode = HTMLElement & {
    _reachConversationsRoot?: Root;
};

export const mountReachConversations = (mountNode: HTMLElement): void => {
    if (!mountNode) {
        return;
    }

    const payloadNode = document.getElementById('reach-conversations-payload');
    let payload = {};

    if (payloadNode?.textContent) {
        try {
            payload = JSON.parse(payloadNode.textContent);
        } catch (error) {
            payload = {};
        }
    }

    const normalizedPayload = parseWorkspacePayload(payload);
    const rootNode = mountNode as MountableNode;
    if (!rootNode._reachConversationsRoot) {
        rootNode._reachConversationsRoot = createRoot(mountNode);
    }

    rootNode._reachConversationsRoot.render(
        <ConversationsWorkspace initialPayload={normalizedPayload} />,
    );
};
