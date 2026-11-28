import React from 'react';
import { createRoot } from 'react-dom/client';
import '../../css/reports-overview.css';
import '../../css/membership-report.css';
import '../../css/classes-report.css';
import ClassesReportApp from './ClassesReportApp';

const readPayload = () => {
    const payloadNode = document.getElementById('classes-report-props');
    if (!payloadNode?.textContent) {
        return null;
    }

    try {
        return JSON.parse(payloadNode.textContent);
    } catch (error) {
        console.error('Unable to parse the classes report payload.', error);
        return null;
    }
};

const mount = () => {
    const mountNode = document.getElementById('classes-report-root');
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<ClassesReportApp initialPayload={readPayload()} />);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}
