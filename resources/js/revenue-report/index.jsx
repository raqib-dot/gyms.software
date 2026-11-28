import React from 'react';
import { createRoot } from 'react-dom/client';
import '../../css/reports-overview.css';
import '../../css/revenue-report.css';
import RevenueReportApp from './RevenueReportApp';

const readPayload = () => {
    const payloadNode = document.getElementById('revenue-report-props');
    if (!payloadNode?.textContent) {
        return null;
    }

    try {
        return JSON.parse(payloadNode.textContent);
    } catch (error) {
        console.error('Unable to parse the revenue report payload.', error);
        return null;
    }
};

const mount = () => {
    const mountNode = document.getElementById('revenue-report-root');
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<RevenueReportApp initialPayload={readPayload()} />);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}
