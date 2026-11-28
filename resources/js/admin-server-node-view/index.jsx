import React from 'react';
import { createRoot } from 'react-dom/client';
import '../../css/admin-server-node-view.css';
import ServerNodeViewApp from './ServerNodeViewApp';

const readPayload = () => {
    const payloadNode = document.getElementById('admin-server-node-view-props');
    if (!payloadNode?.textContent) {
        return null;
    }

    try {
        return JSON.parse(payloadNode.textContent);
    } catch (error) {
        console.error('Unable to parse server node payload.', error);
        return null;
    }
};

export const mountAdminServerNodeView = (mountNode = document.getElementById('admin-server-node-view-root')) => {
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<ServerNodeViewApp initialPayload={readPayload()} />);
};
