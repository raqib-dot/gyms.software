import React from 'react';
import { createRoot } from 'react-dom/client';
import '../../css/settings-integrations.css';
import IntegrationsApp from './IntegrationsApp';

const readPayload = () => {
    const payloadNode = document.getElementById('settings-integrations-props');
    if (!payloadNode?.textContent) {
        return null;
    }

    try {
        return JSON.parse(payloadNode.textContent);
    } catch (error) {
        console.error('Unable to parse integrations payload.', error);
        return null;
    }
};

export const mountSettingsIntegrations = (mountNode = document.getElementById('settings-integrations-root')) => {
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<IntegrationsApp payload={readPayload()} />);
};
