import React from 'react';
import { createRoot } from 'react-dom/client';
import '../../css/support-ticket-show.css';
import SupportTicketShowApp from './SupportTicketShowApp';

const readPayload = () => {
    const payloadNode = document.getElementById('support-ticket-show-props');
    if (!payloadNode?.textContent) {
        return null;
    }

    try {
        return JSON.parse(payloadNode.textContent);
    } catch (error) {
        console.error('Unable to parse the support ticket payload.', error);
        return null;
    }
};

const mount = () => {
    const mountNode = document.getElementById('support-ticket-show-root');
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<SupportTicketShowApp initialPayload={readPayload()} />);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}
