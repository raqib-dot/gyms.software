import React from 'react';
import { createRoot } from 'react-dom/client';
import '../../css/reports-overview.css';
import '../../css/membership-report.css';
import '../../css/attendance-report.css';
import AttendanceReportApp from './AttendanceReportApp';

const readPayload = () => {
    const payloadNode = document.getElementById('attendance-report-props');
    if (!payloadNode?.textContent) {
        return null;
    }

    try {
        return JSON.parse(payloadNode.textContent);
    } catch (error) {
        console.error('Unable to parse the attendance report payload.', error);
        return null;
    }
};

const mount = () => {
    const mountNode = document.getElementById('attendance-report-root');
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<AttendanceReportApp initialPayload={readPayload()} />);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}
