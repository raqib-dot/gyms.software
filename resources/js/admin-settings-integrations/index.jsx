import React from 'react';
import { createRoot } from 'react-dom/client';
import '../../css/admin-settings-integrations.css';
import AdminIntegrationsApp from './AdminIntegrationsApp';

const readPayload = () => {
    const payloadNode = document.getElementById('admin-settings-integrations-props');
    if (!payloadNode?.textContent) {
        return null;
    }

    try {
        return JSON.parse(payloadNode.textContent);
    } catch (error) {
        console.error('Unable to parse admin integrations payload.', error);
        return null;
    }
};

export const mountAdminSettingsIntegrations = (mountNode = document.getElementById('admin-settings-integrations-root')) => {
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<AdminIntegrationsApp payload={readPayload()} />);
};
