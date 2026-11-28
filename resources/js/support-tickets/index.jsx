import React from 'react';
import { createRoot } from 'react-dom/client';
import '../../css/reports-overview.css';
import '../../css/support-tickets.css';
import SupportTicketsApp from './SupportTicketsApp';

const readPayload = () => {
    const payloadNode = document.getElementById('support-tickets-props');
    if (!payloadNode?.textContent) {
        return null;
    }

    try {
        return JSON.parse(payloadNode.textContent);
    } catch (error) {
        console.error('Unable to parse the support tickets payload.', error);
        return null;
    }
};

const mount = () => {
    const mountNode = document.getElementById('support-tickets-root');
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<SupportTicketsApp initialPayload={readPayload()} />);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}
