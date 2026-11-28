import React from 'react';
import { createRoot } from 'react-dom/client';
import '../../css/admin-dashboard.css';
import AdminDashboard from './AdminDashboard';

const readPayload = () => {
    const payloadNode = document.getElementById('admin-dashboard-props');
    if (!payloadNode?.textContent) {
        return {};
    }

    try {
        return JSON.parse(payloadNode.textContent);
    } catch (error) {
        console.error('Unable to parse admin dashboard payload.', error);
        return {};
    }
};

export const mountAdminDashboard = () => {
    const mountNode = document.getElementById('admin-dashboard-root');
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<AdminDashboard payload={readPayload()} />);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mountAdminDashboard);
} else {
    mountAdminDashboard();
}
