import React from 'react';
import { createRoot } from 'react-dom/client';
import '../../css/admin-user-reports.css';
import UserReportsApp from './UserReportsApp';

const readPayload = () => {
    const payloadNode = document.getElementById('admin-user-reports-props');
    if (!payloadNode?.textContent) {
        return null;
    }

    try {
        return JSON.parse(payloadNode.textContent);
    } catch (error) {
        console.error('Unable to parse user reports payload.', error);
        return null;
    }
};

const mount = () => {
    const mountNode = document.getElementById('admin-user-reports-root');
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<UserReportsApp initialPayload={readPayload()} />);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}
