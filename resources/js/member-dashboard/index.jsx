import React from 'react';
import { createRoot } from 'react-dom/client';
import '../../css/member-dashboard.css';
import MemberDashboardApp from './MemberDashboardApp';

const readPayload = () => {
    const payloadNode = document.getElementById('member-dashboard-props');
    if (!payloadNode?.textContent) {
        return null;
    }

    try {
        return JSON.parse(payloadNode.textContent);
    } catch (error) {
        console.error('Unable to parse the member dashboard payload.', error);
        return null;
    }
};

const mount = () => {
    const mountNode = document.getElementById('member-dashboard-root');
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<MemberDashboardApp payload={readPayload()} />);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}
