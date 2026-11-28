import React from 'react';
import { createRoot } from 'react-dom/client';
import '../../css/support-ticket-show.css';
import '../../css/member-support-show.css';
import MemberSupportShowApp from './MemberSupportShowApp';

const readPayload = () => {
    const payloadNode = document.getElementById('member-support-show-props');
    if (!payloadNode?.textContent) {
        return null;
    }

    try {
        return JSON.parse(payloadNode.textContent);
    } catch (error) {
        console.error('Unable to parse the member support case payload.', error);
        return null;
    }
};

const mount = () => {
    const mountNode = document.getElementById('member-support-show-root');
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<MemberSupportShowApp initialPayload={readPayload()} />);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}
