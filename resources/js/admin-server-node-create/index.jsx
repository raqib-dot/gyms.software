import React from 'react';
import { createRoot } from 'react-dom/client';
import '../../css/admin-server-node-edit.css';
import ServerNodeCreateApp from './ServerNodeCreateApp';

const readPayload = () => {
    const payloadNode = document.getElementById('admin-server-node-create-props');
    if (!payloadNode?.textContent) {
        return null;
    }
    try {
        return JSON.parse(payloadNode.textContent);
    } catch (error) {
        console.error('Unable to parse server node create payload.', error);
        return null;
    }
};

export const mountAdminServerNodeCreate = (mountNode = document.getElementById('admin-server-node-create-root')) => {
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }
    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<ServerNodeCreateApp initialPayload={readPayload()} />);
};
