import React from 'react';
import { createRoot } from 'react-dom/client';
import '../../css/reports-overview.css';
import ReportsOverviewApp from './ReportsOverviewApp';

const readPayload = () => {
    const payloadNode = document.getElementById('reports-overview-props');
    if (!payloadNode?.textContent) {
        return null;
    }

    try {
        return JSON.parse(payloadNode.textContent);
    } catch (error) {
        console.error('Unable to parse the reports payload.', error);
        return null;
    }
};

const mount = () => {
    const mountNode = document.getElementById('reports-overview-root');
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<ReportsOverviewApp initialPayload={readPayload()} />);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}
