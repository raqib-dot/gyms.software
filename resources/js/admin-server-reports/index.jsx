import React from 'react';
import { createRoot } from 'react-dom/client';
import '../../css/admin-server-reports.css';
import ServerReportsApp from './ServerReportsApp';

const readPayload = () => {
    const payloadNode = document.getElementById('admin-server-reports-props');
    if (!payloadNode?.textContent) {
        return null;
    }

    try {
        return JSON.parse(payloadNode.textContent);
    } catch (error) {
        console.error('Unable to parse server reports payload.', error);
        return null;
    }
};

const mount = () => {
    const mountNode = document.getElementById('admin-server-reports-root');
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<ServerReportsApp initialPayload={readPayload()} />);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}
