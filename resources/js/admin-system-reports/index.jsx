import React from 'react';
import { createRoot } from 'react-dom/client';
import '../../css/admin-system-reports.css';
import SystemReportsApp from './SystemReportsApp';

const readPayload = () => {
    const payloadNode = document.getElementById('admin-system-reports-props');
    if (!payloadNode?.textContent) {
        return null;
    }

    try {
        return JSON.parse(payloadNode.textContent);
    } catch (error) {
        console.error('Unable to parse system reports payload.', error);
        return null;
    }
};

const mount = () => {
    const mountNode = document.getElementById('admin-system-reports-root');
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<SystemReportsApp initialPayload={readPayload()} />);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}
