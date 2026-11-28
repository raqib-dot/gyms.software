import React from 'react';
import { createRoot } from 'react-dom/client';
import '../../css/admin-node-launch.css';
import NodeLaunchApp from './NodeLaunchApp';

const readPayload = () => {
    const payloadNode = document.getElementById('admin-node-launch-props');
    if (!payloadNode?.textContent) {
        return null;
    }

    try {
        return JSON.parse(payloadNode.textContent);
    } catch (error) {
        console.error('Unable to parse node launch payload.', error);
        return null;
    }
};

export const mountAdminNodeLaunch = (mountNode = document.getElementById('admin-node-launch-root')) => {
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<NodeLaunchApp initialPayload={readPayload()} />);
};
