import React from 'react';
import { createRoot } from 'react-dom/client';
import '../../css/gocardless-members.css';
import GoCardlessMembersApp from './GoCardlessMembersApp';

const readPayload = () => {
    const payloadNode = document.getElementById('gocardless-members-props');
    if (!payloadNode?.textContent) {
        return null;
    }

    try {
        return JSON.parse(payloadNode.textContent);
    } catch (error) {
        console.error('Unable to parse the GoCardless members payload.', error);
        return null;
    }
};

const mount = () => {
    const mountNode = document.getElementById('gocardless-members-root');
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<GoCardlessMembersApp payload={readPayload()} />);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}
