import React from 'react';
import { createRoot } from 'react-dom/client';
import '../../css/admin-gocardless.css';
import GoCardlessApp from './GoCardlessApp';

const readPayload = () => {
    const payloadNode = document.getElementById('admin-gocardless-props');
    if (!payloadNode?.textContent) {
        return null;
    }

    try {
        return JSON.parse(payloadNode.textContent);
    } catch (error) {
        console.error('Unable to parse GoCardless partner overview payload.', error);
        return null;
    }
};

export const mountAdminGoCardless = (mountNode = document.getElementById('admin-gocardless-root')) => {
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<GoCardlessApp initialPayload={readPayload()} />);
};
