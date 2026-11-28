import React from 'react';
import { createRoot } from 'react-dom/client';
import '../../css/admin-gocardless-webhooks.css';
import WebhooksApp from './WebhooksApp';

const readPayload = () => {
    const payloadNode = document.getElementById('admin-gocardless-webhooks-props');
    if (!payloadNode?.textContent) {
        return null;
    }

    try {
        return JSON.parse(payloadNode.textContent);
    } catch (error) {
        console.error('Unable to parse GoCardless webhook diagnostics payload.', error);
        return null;
    }
};

export const mountAdminGoCardlessWebhooks = (mountNode = document.getElementById('admin-gocardless-webhooks-root')) => {
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<WebhooksApp initialPayload={readPayload()} />);
};
