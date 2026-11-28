import React from 'react';
import { createRoot } from 'react-dom/client';
import AddonsIndexPage from './pages/AddonsIndexPage';
import '../../../css/admin-addons.css';

const readPayload = () => {
    const payloadNode = document.getElementById('admin-addons-props');
    if (!payloadNode?.textContent) {
        return {};
    }

    try {
        return JSON.parse(payloadNode.textContent);
    } catch (error) {
        console.error('Unable to parse admin add-ons payload.', error);
        return {};
    }
};

export const mountAdminAddons = (mountNode = document.getElementById('admin-addons-root')) => {
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<AddonsIndexPage payload={readPayload()} />);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => mountAdminAddons());
} else {
    mountAdminAddons();
}
