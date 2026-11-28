import React from 'react';
import { createRoot } from 'react-dom/client';
import '../../css/members-create.css';
import MemberCreateApp from './MemberCreateApp';

const readPayload = () => {
    const payloadNode = document.getElementById('member-create-props');
    if (!payloadNode?.textContent) {
        return null;
    }

    try {
        return JSON.parse(payloadNode.textContent);
    } catch (error) {
        console.error('Unable to parse the add-member payload.', error);
        return null;
    }
};

const mount = () => {
    const mountNode = document.getElementById('member-create-root');
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<MemberCreateApp payload={readPayload()} />);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}
