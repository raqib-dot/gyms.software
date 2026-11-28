import React from 'react';
import { createRoot } from 'react-dom/client';
import '../../css/admin-revenue-reports.css';
import RevenueReportsApp from './RevenueReportsApp';

const readPayload = () => {
    const payloadNode = document.getElementById('admin-revenue-reports-props');
    if (!payloadNode?.textContent) {
        return null;
    }

    try {
        return JSON.parse(payloadNode.textContent);
    } catch (error) {
        console.error('Unable to parse revenue reports payload.', error);
        return null;
    }
};

const mount = () => {
    const mountNode = document.getElementById('admin-revenue-reports-root');
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<RevenueReportsApp initialPayload={readPayload()} />);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}
