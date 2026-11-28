import React from 'react';
import { createRoot } from 'react-dom/client';
import '../../css/memberships-create.css';
import MembershipCreateApp from './MembershipCreateApp';

const readPayload = () => {
    const payloadNode = document.getElementById('membership-create-props');
    if (!payloadNode?.textContent) {
        return null;
    }

    try {
        return JSON.parse(payloadNode.textContent);
    } catch (error) {
        console.error('Unable to parse the create-membership payload.', error);
        return null;
    }
};

const mount = () => {
    const mountNode = document.getElementById('membership-create-root');
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<MembershipCreateApp payload={readPayload()} />);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}
