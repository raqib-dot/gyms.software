import React from 'react';
import { createRoot } from 'react-dom/client';
import '../../css/admin-node-launches.css';
import NodeLaunchesApp from './NodeLaunchesApp';

const readPayload = () => {
    const payloadNode = document.getElementById('admin-node-launches-props');
    if (!payloadNode?.textContent) {
        return null;
    }

    try {
        return JSON.parse(payloadNode.textContent);
    } catch (error) {
        console.error('Unable to parse node launches payload.', error);
        return null;
    }
};

export const mountAdminNodeLaunches = (mountNode = document.getElementById('admin-node-launches-root')) => {
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<NodeLaunchesApp initialPayload={readPayload()} />);
};
