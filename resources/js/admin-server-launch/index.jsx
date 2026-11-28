import React from 'react';
import { createRoot } from 'react-dom/client';
import '../../css/admin-server-node-edit.css';
import '../../css/admin-server-launch.css';
import ServerLaunchApp from './ServerLaunchApp';

const readPayload = () => {
    const payloadNode = document.getElementById('admin-server-launch-props');
    if (!payloadNode?.textContent) {
        return {};
    }
    try {
        return JSON.parse(payloadNode.textContent);
    } catch (error) {
        console.error('Unable to parse launch payload.', error);
        return {};
    }
};

export const mountAdminServerLaunch = (mountNode = document.getElementById('admin-server-launch-root')) => {
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }
    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<ServerLaunchApp payload={readPayload()} />);
};
