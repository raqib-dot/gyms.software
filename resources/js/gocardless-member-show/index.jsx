import React from 'react';
import { createRoot } from 'react-dom/client';
import '../../css/gocardless-members.css';
import '../../css/gocardless-member-show.css';
import GoCardlessMemberShowApp from './GoCardlessMemberShowApp';

const readPayload = () => {
    const payloadNode = document.getElementById('gocardless-member-show-props');
    if (!payloadNode?.textContent) {
        return null;
    }

    try {
        return JSON.parse(payloadNode.textContent);
    } catch (error) {
        console.error('Unable to parse the GoCardless member payload.', error);
        return null;
    }
};

const mount = () => {
    const mountNode = document.getElementById('gocardless-member-show-root');
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<GoCardlessMemberShowApp payload={readPayload()} />);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}
