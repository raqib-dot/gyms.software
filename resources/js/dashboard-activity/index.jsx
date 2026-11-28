import React from 'react';
import { createRoot } from 'react-dom/client';
import '../../css/dashboard-activity.css';
import ActivityApp from './ActivityApp';

const readPayload = () => {
    const payloadNode = document.getElementById('dashboard-activity-props');
    if (!payloadNode?.textContent) {
        return null;
    }

    try {
        return JSON.parse(payloadNode.textContent);
    } catch (error) {
        console.error('Unable to parse check-in history payload.', error);
        return null;
    }
};

const mount = () => {
    const mountNode = document.getElementById('dashboard-activity-root');
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<ActivityApp initialPayload={readPayload()} />);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}
