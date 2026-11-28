import React from 'react';
import { createRoot } from 'react-dom/client';
import '../../css/member-dashboard.css';
import '../../css/member-visits.css';
import MemberVisitsApp from './MemberVisitsApp';

const readPayload = () => {
    const payloadNode = document.getElementById('member-visits-props');
    if (!payloadNode?.textContent) {
        return null;
    }

    try {
        return JSON.parse(payloadNode.textContent);
    } catch (error) {
        console.error('Unable to parse the member visits payload.', error);
        return null;
    }
};

const mount = () => {
    const mountNode = document.getElementById('member-visits-root');
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<MemberVisitsApp payload={readPayload()} />);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}
