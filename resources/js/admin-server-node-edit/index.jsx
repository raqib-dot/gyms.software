import React from 'react';
import { createRoot } from 'react-dom/client';
import '../../css/admin-server-node-edit.css';
import ServerNodeEditApp from './ServerNodeEditApp';

const readPayload = () => {
    const payloadNode = document.getElementById('admin-server-node-edit-props');
    if (!payloadNode?.textContent) {
        return null;
    }
    try {
        return JSON.parse(payloadNode.textContent);
    } catch (error) {
        console.error('Unable to parse server node edit payload.', error);
        return null;
    }
};

export const mountAdminServerNodeEdit = (mountNode = document.getElementById('admin-server-node-edit-root')) => {
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }
    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<ServerNodeEditApp initialPayload={readPayload()} />);
};
