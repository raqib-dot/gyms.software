import React from 'react';
import { createRoot } from 'react-dom/client';
import '../../css/admin-server-nodes.css';
import ServerNodesApp from './ServerNodesApp';

const readPayload = () => {
    const payloadNode = document.getElementById('admin-server-nodes-props');
    if (!payloadNode?.textContent) {
        return null;
    }

    try {
        return JSON.parse(payloadNode.textContent);
    } catch (error) {
        console.error('Unable to parse server nodes payload.', error);
        return null;
    }
};

export const mountAdminServerNodes = (mountNode = document.getElementById('admin-server-nodes-root')) => {
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<ServerNodesApp initialPayload={readPayload()} />);
};
