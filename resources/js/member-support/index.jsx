import React from 'react';
import { createRoot } from 'react-dom/client';
import '../../css/reports-overview.css';
import '../../css/support-tickets.css';
import '../../css/member-support.css';
import MemberSupportApp from './MemberSupportApp';

const readPayload = () => {
    const payloadNode = document.getElementById('member-support-props');
    if (!payloadNode?.textContent) {
        return null;
    }

    try {
        return JSON.parse(payloadNode.textContent);
    } catch (error) {
        console.error('Unable to parse the member support payload.', error);
        return null;
    }
};

const mount = () => {
    const mountNode = document.getElementById('member-support-root');
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<MemberSupportApp initialPayload={readPayload()} />);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}
