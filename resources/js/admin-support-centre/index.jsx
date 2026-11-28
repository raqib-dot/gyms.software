import React from 'react';
import { createRoot } from 'react-dom/client';
import '../../css/admin-support-centre.css';
import AdminSupportCentre from './AdminSupportCentre';

const readPayload = () => {
    const payloadNode = document.getElementById('admin-support-centre-props');
    if (!payloadNode?.textContent) {
        return {};
    }

    try {
        return JSON.parse(payloadNode.textContent);
    } catch (error) {
        console.error('Unable to parse admin support centre payload.', error);
        return {};
    }
};

export const mountAdminSupportCentre = () => {
    const mountNode = document.getElementById('admin-support-centre-root');
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<AdminSupportCentre payload={readPayload()} />);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mountAdminSupportCentre);
} else {
    mountAdminSupportCentre();
}
